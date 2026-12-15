<?php

namespace Solcre\SolcreFramework2\Hydrator;

use Doctrine\Common\Collections\Collection;
use Doctrine\Laminas\Hydrator\DoctrineObject;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ClassMetadataInfo;
use ReflectionClass;
use ReflectionProperty;
use Traversable;
use function in_array;
use function str_replace;
use function ucwords;

class EntityHydrator extends DoctrineObject
{
    /** The entities being hydrated, outermost first: a nested array is written onto a row only for the last of them. */
    private $parents = [];

    /**
     * A nested array that names an existing row (DoctrineObject::toOne and toMany load it by its identifier) only links
     * it, unless the entity being hydrated owns that row: otherwise a body rewrote any row it named.
     */
    public function hydrate(array $data, object $object)
    {
        if ($this->parents !== [] && $this->isLoadedRow($object) && ! $this->isOwnedByParent($object)) {
            return $object;
        }

        $this->parents[] = $object;
        try {
            return parent::hydrate($this->withoutForeignOwnedIds($data, $object), $object);
        } finally {
            array_pop($this->parents);
        }
    }

    /**
     * In an owned association, an identifier (nested or bare) of a row the entity does not hold is dropped: Doctrine would
     * load that row and move it to this entity. A nested array keeps its other keys and becomes a new row, and its
     * parent field (the association's mappedBy) is this entity whatever the body names, since an add* method may not set it.
     */
    private function withoutForeignOwnedIds(array $data, object $object): array
    {
        if (! $this->objectManager instanceof EntityManagerInterface) {
            return $data;
        }
        $metadata = $this->objectManager->getClassMetadata(\get_class($object));
        foreach ($data as $key => $value) {
            $field = $this->computeHydrateFieldName($key);
            if ($value === null || ! $metadata->hasAssociation($field) || ! $this->isOwning($mapping = $metadata->getAssociationMapping($field))) {
                continue;
            }
            $target = $this->objectManager->getClassMetadata($metadata->getAssociationTargetClass($field));
            $held = $metadata->getFieldValue($object, $field);
            $heldIds = [];
            foreach ($held instanceof Collection ? $held : array_filter([$held]) as $row) {
                $heldIds[] = $this->identifierKey($target->getIdentifierValues($row), $target);
            }
            $rows = $metadata->isSingleValuedAssociation($field) ? [$value] : (\is_array($value) || $value instanceof Traversable ? $value : (array) $value);
            $kept = [];
            foreach ($rows as $row) {
                $row = $this->heldReference($row, $target, $heldIds);
                if (\is_array($row) && ! empty($mapping['mappedBy'])) {
                    $row = array_filter($row, function ($childKey) use ($mapping) {
                        return $this->computeHydrateFieldName($childKey) !== $mapping['mappedBy'];
                    }, ARRAY_FILTER_USE_KEY);
                    $row[$mapping['mappedBy']] = $object;
                }
                if ($row !== null) {
                    $kept[] = $row;
                }
            }
            if (! $metadata->isSingleValuedAssociation($field)) {
                $data[$key] = $kept;
            } elseif ($kept === []) {
                unset($data[$key]);
            } else {
                $data[$key] = $kept[0];
            }
        }

        return $data;
    }

    /**
     * The reference with its identifier normalized when it names a held row or no row, the nested array without its
     * identifier, or null.
     */
    private function heldReference($value, ClassMetadata $target, array $heldIds)
    {
        if (\is_object($value) || $value === '') {
            return $value;
        }
        $fields = $target->getIdentifierFieldNames();
        if (! \is_array($value)) {
            $id = $this->normalizedIdentifier([$fields[0] => $value], $target);

            return \in_array($this->identifierKey($id, $target), $heldIds, true) ? $id[$fields[0]] : null;
        }
        $id = array_filter(array_intersect_key($value, array_flip($fields)), static function ($part) {
            return $part !== null && $part !== '';
        });
        if ($id === []) {
            return $value;
        }
        $id = $this->normalizedIdentifier($id, $target);
        if (\in_array($this->identifierKey($id, $target), $heldIds, true)) {
            return array_replace($value, $id);
        }
        $value = array_diff_key($value, array_flip($fields));

        return $value === [] ? null : $value;
    }

    /** Integer identifiers as integers, so "05" names row 5 as the database would read it. */
    private function normalizedIdentifier(array $id, ClassMetadata $target): array
    {
        foreach ($id as $field => $part) {
            if (\is_string($part) && preg_match('/^\d+$/', $part) && \in_array($target->getTypeOfField($field), ['integer', 'smallint', 'bigint'], true)) {
                $id[$field] = (int) $part;
            }
        }

        return $id;
    }

    private function identifierKey(array $id, ClassMetadata $target): string
    {
        $id = $this->normalizedIdentifier($id, $target);
        ksort($id);

        // An association identifier (a derived id) is matched as that very object.
        return json_encode(array_map(static function ($part) {
            return \is_object($part) ? spl_object_hash($part) : (string) $part;
        }, $id));
    }

    /** One-to-one or one-to-many that persists or removes its rows with the entity: a user's profile, a section's custom fields. */
    private function isOwning(array $mapping): bool
    {
        return ($mapping['type'] & (ClassMetadataInfo::ONE_TO_ONE | ClassMetadataInfo::ONE_TO_MANY))
            && (! empty($mapping['isCascadePersist']) || ! empty($mapping['orphanRemoval']));
    }

    /** A row read from the database; `new $target()` for a nested array without an identifier is not. */
    private function isLoadedRow(object $object): bool
    {
        return $this->objectManager instanceof EntityManagerInterface && $this->objectManager->getUnitOfWork()->isInIdentityMap($object);
    }

    /**
     * Held through a one-to-one or one-to-many association that persists or removes its rows with the parent (a user's
     * profile, a section's custom fields). Many-to-one and many-to-many rows, and one-to-one links to a shared row (a
     * news item's category), belong to others.
     */
    private function isOwnedByParent(object $object): bool
    {
        $parent = end($this->parents);
        $metadata = $this->objectManager->getClassMetadata(\get_class($parent));
        foreach ($metadata->getAssociationMappings() as $association => $mapping) {
            if (! $this->isOwning($mapping) || ! $object instanceof $mapping['targetEntity']) {
                continue;
            }
            $held = $metadata->getFieldValue($parent, $association);
            if ($held === $object || ($held instanceof Collection && $held->contains($object))) {
                return true;
            }
        }

        return false;
    }

    protected function extractByValue($object): array
    {
        $data = parent::extractByValue($object);
        $entityFields = array_merge($this->metadata->getFieldNames(), $this->metadata->getAssociationNames());
        $fieldNames = $this->getIgnoredProperties($object, $entityFields);

        $methods = get_class_methods($object);
        foreach ($fieldNames as $fieldName) {
            $getter = 'get' . str_replace([' ', '_', '-'], '', ucwords($fieldName, ' _-'));
            $dataFieldName = $this->computeExtractFieldName($fieldName);

            if (in_array($getter, $methods, true)) {
                $data[$dataFieldName] = $this->extractValue($fieldName, $object->$getter(), $object);
            }
        }
        return $data;
    }

    private function getIgnoredProperties($object, $entityFields)
    {
        $reflect = new ReflectionClass($object);
        $properties = $reflect->getProperties(ReflectionProperty::IS_PUBLIC | ReflectionProperty::IS_PROTECTED);
        $propertiesArray = [];
        foreach ($properties as $property) {
            $propertiesArray[] = $property->name;
        }
        return array_diff($propertiesArray, $entityFields);
    }
}
