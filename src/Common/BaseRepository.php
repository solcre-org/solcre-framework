<?php

namespace Solcre\SolcreFramework2\Common;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator as OrmPaginator;
use DoctrineORMModule\Paginator\Adapter\DoctrinePaginator;
use ReflectionClass;
use ReflectionMethod;
use Solcre\SolcreFramework2\Exception\BaseException;
use Solcre\SolcreFramework2\Filter\FilterInterface;
use function array_key_exists;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;
use function strpos;
use function uniqid;

class BaseRepository extends EntityRepository
{
    private const   MINIMUM_WHERE_PARTS         = 2;
    private const   NOT_NULL_FILTER             = '!null';
    private const   NOT_IN_FIELD_NAME           = 'notIn';
    private const   ORDER_BY_RELATION_SEPARATOR = '.';
    protected const TEXT_SERCHEABLES_TYPE       = ['string', 'text'];
    /** Field names that hold a credential. Never filterable or sortable, at any level. */
    private const   SECRET_FIELD_PATTERN        = '/password|passwd|salt|token|secret|recovery|activation|hash|apikey|dbpass|invitationcode|updatekey|credential/i';
    protected $filters = [];

    public function addFilter(FilterInterface $filter): void
    {
        $this->filters[$filter->getName()] = $filter;
    }

    public function findBy(array $params, array $orderBy = null, $limit = null, $offset = null)
    {
        $filtersOptions = $this->preFindBy($params);

        $query  = $this->getFindByQuery($params, $orderBy, $filtersOptions, $limit);
        $result = $query->getResult();

        $this->postFindBy($filtersOptions);

        return $result;
    }

    protected function preFindBy(array &$params): array
    {
        $filtersOptions = [
            'fields' => $params['fields'] ?? false,
            'expand' => $params['expand'] ?? false,
            'search' => $params['query'] ?? false,
        ];
        unset($params['query'], $params['fields'], $params['expand'], $params['page']);
        return $filtersOptions;
    }

    protected function getFindByQuery(array $params, array $orderBy = null, array $filterOptions = [], ?int $limit = null): Query
    {
        //Table alias
        $tableAlias = 'a';

        //Create query
        $qb = $this->createQueryBuilder($tableAlias);

        //Set fields select
        $qb->select($this->getFieldsSelect($tableAlias, $filterOptions['fields']));

        //Add DQL Wheres
        $this->setWhereSql($tableAlias, $qb, $params);

        //Add order by to dql
        if (! empty($orderBy)) {
            $this->setOrderBy($orderBy, $qb, $tableAlias);
        }

        if ($limit !== null) {
            $qb->setMaxResults($limit);
        }

        $searchTerm = $filterOptions['search'] ?? false;
        if ($searchTerm) {
            $this->applySearch($tableAlias, $qb, $searchTerm);
        }

        return $qb->getQuery();
    }

    protected function getFieldsSelect($tableAlias, $fieldsFilterQuery)
    {
        //Select all fields by default
        $fieldsSelect = $tableAlias;

        //Check query fields
        if (! empty($fieldsFilterQuery)) {
            $fieldsFilter = is_string($fieldsFilterQuery) ? explode(',', $fieldsFilterQuery) : $fieldsFilterQuery;


            //parse selection str
            $selectedFields = ['id'];
            $fields         = $this->_em->getClassMetadata($this->_entityName)->fieldNames;

            //Foreach field
            foreach ($fields as $key => $fieldName) {
                //Selected field?
                if (in_array($fieldName, $fieldsFilter, true)) {
                    $selectedFields[] = $fieldName;
                }
            }

            $fieldsSelect = [sprintf('partial %s.{%s}', $tableAlias, implode(',', $selectedFields))];
        }

        return $fieldsSelect;
    }

    protected function setWhereSql($tableAlias, QueryBuilder $qb, $params): void
    {
        unset($params['sort'], $params['size']);
        if (is_array($params) && ! empty($params)) {
            $and = $qb->expr()->andX();
            foreach ($params as $fieldName => $fieldValue) {
                if ($fieldName === self::NOT_IN_FIELD_NAME && is_array($fieldValue)) {
                    foreach ($fieldValue as $key => $values) {
                        $this->assertFilterable($this->_entityName, $key);
                        $this->notInWhereClause($qb, $this->toLiteralList($values), $this->getAliasFromFieldInTable($tableAlias, $key), $and);
                    }
                    continue;
                }

                $this->assertFilterable($this->_entityName, $fieldName);

                $alias = $this->getAliasFromFieldInTable($tableAlias, $fieldName);
                if (is_array($fieldValue) && $this->entityHasAssociation($fieldName) && $this->hasStringKeys($fieldValue)) {
                    $subFields = $this->allowedSubFields($fieldName, $fieldValue);

                    if (! $this->aliasExists($qb, $fieldName)) {
                        $qb->join($alias, $fieldName);
                    }

                    foreach ($subFields as $key => $value) {
                        $this->setWhereClause($qb, $value, $this->getAliasFromFieldInTable($fieldName, $key), $and);
                    }
                } else {
                    $this->setWhereClause($qb, $fieldValue, $alias, $and);
                }
            }

            if ($and->count() > 0) {
                $qb->andWhere($and);
            }
        }
    }

    /**
     * Scalar fields of an association's target entity that a filter may name besides `id`.
     * Example: `['users' => ['read', 'user']]`. Secret fields stay blocked even when listed.
     *
     * @return array<string, string[]>
     */
    protected function allowedAssociationSubFields(): array
    {
        return [];
    }

    private function allowedSubFields(string $association, array $filter): array
    {
        $target  = $this->_em->getClassMetadata($this->_entityName)->getAssociationTargetClass($association);
        $allowed = ['id', ...($this->allowedAssociationSubFields()[$association] ?? [])];

        $subFields = [];
        foreach ($filter as $key => $value) {
            if (! is_string($key) || ! in_array($key, $allowed, true)) {
                $this->refuseFilter($association . '[' . $key . ']');
            }

            $this->assertFilterable($target, $key, $association . '[' . $key . ']');
            $subFields[$key] = $value;
        }

        return $subFields;
    }

    /**
     * A filter key the entity does not map, or one naming a secret, is refused rather than dropped:
     * dropping a scope a service added (e.g. the caller's own id) would widen the result.
     */
    private function assertFilterable(string $class, $fieldName, ?string $label = null): void
    {
        $metadata = $this->_em->getClassMetadata($class);
        if (! is_string($fieldName)
            || $this->isSecretField($fieldName)
            || ! ($metadata->hasField($fieldName) || $metadata->hasAssociation($fieldName))) {
            $this->refuseFilter($label ?? (string) $fieldName);
        }
    }

    private function refuseFilter(string $label): void
    {
        throw new BaseException(sprintf('Filtro no permitido: %s', $label), 400);
    }

    private function isSecretField(string $fieldName): bool
    {
        return preg_match(self::SECRET_FIELD_PATTERN, $fieldName) === 1;
    }

    /** Expr::notIn quotes the items of an array only, so a string (or a comma list) becomes an array of scalars. */
    private function toLiteralList($values): array
    {
        $list = is_array($values) ? $values : explode(',', (string)$values);

        return array_values(array_filter($list, 'is_scalar'));
    }

    protected function getAliasFromFieldInTable(string $tableName, string $fieldName): string
    {
        return sprintf('%s.%s', $tableName, $fieldName);
    }

    private function notInWhereClause(QueryBuilder $qb, $fieldValue, $alias, Andx $and): void
    {
        $expression = $qb->expr()->notIn($alias, $fieldValue);
        $and->add($expression);
    }

    protected function entityHasAssociation($fieldName): bool
    {
        return $this->_em->getClassMetadata($this->_entityName)->hasAssociation($fieldName);
    }

    private function hasStringKeys(array $array): bool
    {
        return count(array_filter(array_keys($array), '\is_string')) > 0;
    }

    private function aliasExists(QueryBuilder $qb, string $alias): bool
    {
        return in_array($alias, $qb->getAllAliases(), true);
    }

    private function setWhereClause(QueryBuilder $qb, $fieldValue, $alias, Andx $and): void
    {
        $expression = null;
        if ($fieldValue === null || $fieldValue === 'null') {
            $this->isNullWhereClause($qb, $alias, $and, $expression);
        }

        if (is_array($fieldValue) && ! empty($fieldValue)) {
            $this->inWhereClause($qb, $fieldValue, $alias, $and, $expression);
        }

        if (is_string($fieldValue)) {
            $this->setWhereClauseWithStringValue($qb, $fieldValue, $alias, $and, $expression, $valueParts, $paramKey);
        }

        if ($fieldValue !== null && $expression === null) {
            $this->equalWhereClause($qb, $fieldValue, $alias, $and, $paramKey, $expression);
        }
    }

    private function isNullWhereClause(QueryBuilder $qb, $alias, Andx $and, &$expression): void
    {
        $expression = $qb->expr()->isNull($alias);
        $and->add($expression);
    }

    private function inWhereClause(QueryBuilder $qb, $fieldValue, $alias, Andx $and, &$expression): void
    {
        $expression = $qb->expr()->in($alias, $fieldValue);
        $and->add($expression);
    }

    private function setWhereClauseWithStringValue(QueryBuilder $qb, $fieldValue, $alias, Andx $and, &$expression, &$valueParts, &$paramKey): void
    {
        if ($fieldValue === self::NOT_NULL_FILTER) {
            $this->isNotNullWhereClause($qb, $alias, $and, $expression);
        }

        if (str_contains($fieldValue, '~')) {
            $this->isLikeWhereClause($qb, $fieldValue, $alias, $and, $valueParts, $paramKey, $expression);
        }

        if (str_contains($fieldValue, '|')) {
            $this->compareWhereClause($qb, $fieldValue, $alias, $and, $valueParts, $paramKey, $expression);
        }
    }

    private function isNotNullWhereClause(QueryBuilder $qb, $alias, Andx $and, &$expression): void
    {
        $expression = $qb->expr()->isNotNull($alias);
        $and->add($expression);
    }

    private function isLikeWhereClause(QueryBuilder $qb, $fieldValue, $alias, Andx $and, &$valueParts, &$paramKey, &$expression): void
    {
        $valueParts = explode('~', $fieldValue);
        if (is_array($valueParts) && count($valueParts) === self::MINIMUM_WHERE_PARTS) {
            $paramKey   = sprintf(':%s', $this->getUniqueKeyParam($qb));
            $expression = $qb->expr()->like($alias, $paramKey);
            $qb->setParameter($paramKey, '%' . $valueParts[1] . '%');
            $and->add($expression);
        }
    }

    protected function getUniqueKeyParam(QueryBuilder $qb): string
    {
        $paramName = 'value';
        $count     = 0;
        while ($qb->getParameter($paramName) instanceof Parameter) {
            $paramName .= $count;
            $count++;
        }
        return $paramName;
    }

    private function compareWhereClause(QueryBuilder $qb, $fieldValue, $alias, Andx $and, &$valueParts, &$paramKey, &$expression): void
    {
        $valueParts = explode('|', $fieldValue);
        if (is_array($valueParts) && count($valueParts) === self::MINIMUM_WHERE_PARTS) {
            if (! empty($valueParts[0])) {
                $paramKey   = sprintf(':%s', $this->getUniqueKeyParam($qb));
                $expression = $qb->expr()->gte($alias, $paramKey);
                $qb->setParameter($paramKey, $valueParts[0]);
                $and->add($expression);
            }

            if (! empty($valueParts[1])) {
                $paramKey   = sprintf(':%s', $this->getUniqueKeyParam($qb));
                $expression = $qb->expr()->lte($alias, $paramKey);
                $qb->setParameter($paramKey, $valueParts[1]);
                $and->add($expression);
            }
        }
    }

    private function equalWhereClause(QueryBuilder $qb, $fieldValue, $alias, Andx $and, &$paramKey, &$expression): void
    {
        $paramKey   = sprintf(':%s', $this->getUniqueKeyParam($qb));
        $expression = $qb->expr()->eq($alias, $paramKey);
        $qb->setParameter($paramKey, $fieldValue);
        $and->add($expression);
    }

    protected function setOrderBy(array $orderBy, QueryBuilder $qb, string $tableAlias): void
    {
        if (! empty($orderBy)) {
            foreach ($orderBy as $fieldName => $direction) {
                if (! is_string($fieldName) || $this->isSecretField($fieldName)) {
                    continue;
                }

                $direction = is_string($direction) && strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';
                if ($this->isAssociationSort($fieldName)) {
                    $this->processAssociationSort($tableAlias, $fieldName, $direction, $qb);
                } elseif ($this->entityHasField($this->_entityName, $fieldName)) {
                    $qb->addOrderBy($tableAlias . '.' . $fieldName, $direction);
                }
            }
        }
    }

    private function isAssociationSort($fieldName): bool
    {
        return (bool)strpos($fieldName, self::ORDER_BY_RELATION_SEPARATOR);
    }

    private function processAssociationSort($tableAlias, $fieldName, $direction, QueryBuilder $qb): void
    {
        $sortParts = explode(self::ORDER_BY_RELATION_SEPARATOR, $fieldName);
        [$sortAssociationFieldName, $sortAssociationFieldToSort] = $sortParts;
        if ($this->entityHasAssociation($sortAssociationFieldName) && $this->entityAssociationHasFieldName($sortAssociationFieldName, $sortAssociationFieldToSort)) {
            $associationKey = $this->getAliasFromJoin($tableAlias, $sortAssociationFieldName, $qb);
            if ($associationKey === null) {
                $associationKey = uniqid($sortAssociationFieldName, true);
                $qb->join($tableAlias . '.' . $sortAssociationFieldName, $associationKey);
            }

            $qb->addOrderBy($associationKey . '.' . $sortAssociationFieldToSort, $direction);
        }
    }

    protected function entityAssociationHasFieldName($fieldName, $fieldAssociationName): bool
    {
        $class = $this->_em->getClassMetadata($this->_entityName)->getAssociationTargetClass($fieldName);
        return $this->entityHasField($class, $fieldAssociationName);
    }

    protected function entityHasField($class, $fieldAssociationName): bool
    {
        return $this->_em->getClassMetadata($class)->hasField($fieldAssociationName);
    }

    private function getAliasFromJoin($tableAlias, $table, QueryBuilder $qb): ?string
    {
        $joins = $qb->getDQLPart('join');
        if (! empty($joins) && array_key_exists($tableAlias, $joins)) {
            $tableJoins = $joins[$tableAlias];
            foreach ($tableJoins as $tableJoin) {
                if ($tableJoin->getJoin() === $tableAlias . '.' . $table) {
                    return $tableJoin->getAlias();
                }
            }
        }
        return null;
    }

    protected function applySearch($tableAlias, QueryBuilder $qb, $searchTerm): void
    {
        $searchableFields = $this->getSearchableFields();

        if (is_array($searchableFields) && count($searchableFields)) {
            $or = $qb->expr()->orX();
            foreach ($searchableFields as $field) {
                if (in_array($field['type'], self::TEXT_SERCHEABLES_TYPE, true)) {
                    $or->add($qb->expr()->like($tableAlias . '.' . $field['name'], ':searchTerm'));
                    $qb->setParameter('searchTerm', '%' . $searchTerm . '%');
                }
            }
            $qb->andWhere($or);
        }
    }

    protected function getSearchableFields(): array
    {
        $searchableFields = [];
        $fieldMappings    = $this->getClassMetadata()->fieldMappings;
        if (is_array($fieldMappings) && count($fieldMappings)) {
            foreach ($fieldMappings as $key => $field) {
                //Check searchable options
                if (isset($field['options']['searchable'], $field['type'], $field['fieldName']) && $field['options']['searchable']) {
                    $searchableFields[] = [
                        'type' => $field['type'],
                        'name' => $field['fieldName'],
                    ];
                }
            }
        }
        return $searchableFields;
    }

    protected function postFindBy($filtersOptions, $keepSqlFilters = false): void
    {
        $this->filter($filtersOptions);

        //Disable filter if is enabled
        if (! $keepSqlFilters && $this->_em->getFilters()->isEnabled('search')) {
            //Disable filter
            $this->_em->getFilters()->disable('search');
        }
    }

    protected function filter(array $options): void
    {
        $entityName  = $this->getEntityName();
        $reflection  = new ReflectionClass($entityName);
        $params      = [];
        $constructor = $reflection->getConstructor();
        if ($constructor instanceof ReflectionMethod) {
            $params = $reflection->getConstructor()->getParameters();
        }
        if (count($this->filters) > 0 && count($params) === 0) {
            $entityName = $this->getEntityName();
            $entity     = new $entityName();

            foreach ($this->filters as $name => $filter) {
                if ($filter instanceof FilterInterface) {
                    if ($filter->canFilter($options)) {
                        $filter->prepareOptions($options);
                        $filter->filter($entity);
                        continue;
                    }

                    $filter->removeFilter($entity);
                }
            }
        }
    }

    public function findOneBy(array $params, array $orderBy = null)
    {
        //Prepare filter options
        $filtersOptions = [
            'fields' => $params['fields'] ?? [],
            'expand' => $params['expand'] ?? [],
        ];
        //Remove fields to prevent entity conflicts
        unset($params['fields'], $params['expand']);
        //Find one by
        $entity = parent::findOneBy($params, $orderBy);
        //Execute  filters
        $this->filter($filtersOptions);
        return $entity;
    }

    protected function isParamSet(array $params, $key): bool
    {
        return (isset($params[$key]) && ! empty($params[$key]));
    }

    public function findByPaginated(array $params, array $orderBy = null, $limit = null, $offset = null): DoctrinePaginator
    {
        //Pre find by
        $filtersOptions = $this->preFindBy($params);

        //Execute
        $query = $this->getFindByQuery($params, $orderBy, $filtersOptions);

        //Create doctrine paginator
        $doctrinePaginator = $this->getDoctrinePaginator($query);

        //Post find by
        $this->postFindBy($filtersOptions);

        return $doctrinePaginator;
    }

    protected function getDoctrinePaginator($query, $fetchJoinCollection = true): DoctrinePaginator
    {
        $ormPaginator = $this->createOrmPaginator($query, $fetchJoinCollection);
        return $this->createDoctrinePaginator($ormPaginator);
    }

    private function createOrmPaginator($query, $fetchJoinCollection): OrmPaginator
    {
        return new OrmPaginator($query, $fetchJoinCollection);
    }

    private function createDoctrinePaginator($ormPaginator): DoctrinePaginator
    {
        return new DoctrinePaginator($ormPaginator);
    }

    protected function getDoctrinePaginatorWithoutJoinCollection($query): DoctrinePaginator
    {
        $ormPaginator = $this->createOrmPaginator($query, false);
        return $this->createDoctrinePaginator($ormPaginator);
    }
}
