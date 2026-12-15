<?php
// test/Service/BaseServiceBodyIdTest.php
// Tests that a create through BaseService::add or prepareEntity always makes a new row, whatever `id` its body names,
// and that an update writes onto the entity the route named, never onto the row a body `id` names. Doctrine's
// hydrator loads the row an identifier in its input names and writes the rest of the input onto it, so in api2 a
// POST with `"id": 1` rewrote row 1 (a manager allowed to create users rewrote an admin's email and password), and a
// PUT of /x/5 with `"id": 1` rewrote row 1. Only generated identifiers are dropped: an entity whose id the caller
// assigns (strategy NONE, api2's OAuth clients) still takes it. Test mappings on SQLite in memory.
// RELEVANT FILES: src/Service/BaseService.php, src/Hydrator/EntityHydrator.php, test/TestAsset/Entity/NoteEntity.php,
// test/TestAsset/Entity/TagEntity.php, test/TestAsset/Service/NoteService.php

namespace SolcreFrameworkTest\Service;

use Doctrine\Common\Annotations\AnnotationRegistry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\Setup;
use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Service\BaseService;
use SolcreFrameworkTest\TestAsset\Entity\NoteEntity;
use SolcreFrameworkTest\TestAsset\Entity\TagEntity;
use SolcreFrameworkTest\TestAsset\Service\NoteService;

require_once __DIR__ . '/../TestAsset/User/UserEntity.php';

class BaseServiceBodyIdTest extends TestCase
{
    /** @var Connection */
    private $db;

    /** @var EntityManager */
    private $em;

    protected function setUp(): void
    {
        AnnotationRegistry::registerLoader('class_exists');
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = Setup::createAnnotationMetadataConfiguration([__DIR__ . '/../TestAsset/Entity', __DIR__ . '/../TestAsset/User'], true, null, null, false);
        $this->em = EntityManager::create($this->db, $config);
        (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(NoteEntity::class), $this->em->getClassMetadata(TagEntity::class)]);
        $this->db->insert('notes', ['id' => 1, 'title' => 'admin note', 'author' => 'admin']);
        $this->db->insert('notes', ['id' => 5, 'title' => 'own note', 'author' => 'eve']);
    }

    private function rows(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, title, author FROM notes ORDER BY id');
    }

    public function testACreateWithABodyIdMakesANewRow(): void
    {
        $note = (new NoteService($this->em))->add(['id' => 1, 'title' => 'taken', 'author' => 'eve']);

        self::assertNotSame(1, (int) $note->getId());
        self::assertSame([
            ['id' => '1', 'title' => 'admin note', 'author' => 'admin'],
            ['id' => '5', 'title' => 'own note', 'author' => 'eve'],
            ['id' => (string) $note->getId(), 'title' => 'taken', 'author' => 'eve'],
        ], array_map(static function (array $row): array {
            return array_map('strval', $row);
        }, $this->rows()));
    }

    public function testAnUpdateWritesOnlyTheRouteEntity(): void
    {
        $service = new NoteService($this->em);
        $own = $this->em->find(NoteEntity::class, 5);

        $written = $service->prepareEntity(['id' => 1, 'title' => 'edited'], $own);
        $this->em->flush();

        self::assertSame($own, $written);
        self::assertSame(['admin note', 'edited'], array_column($this->rows(), 'title'));
        self::assertSame([1, 5], array_map('intval', array_column($this->rows(), 'id')));
    }

    public function testAnAssignedIdIsStillTaken(): void
    {
        $tags = new class($this->em) extends BaseService {
            public function getEntityName(): ?string
            {
                return TagEntity::class;
            }
        };

        $tag = $tags->add(['id' => 'news', 'name' => 'News']);

        self::assertSame('news', $tag->getId());
        self::assertSame('News', $this->db->fetchOne("SELECT name FROM tags WHERE id = 'news'"));
    }
}
