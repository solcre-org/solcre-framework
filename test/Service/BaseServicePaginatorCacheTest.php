<?php
// test/Service/BaseServicePaginatorCacheTest.php
// Tests that one list's page is never served as another's. With `solcre-framework.cache.enable`, paginateResults set
// a process-wide Laminas Paginator cache whose key is md5(adapter class . json_encode(adapter) . page size): a
// DoctrinePaginator encodes as {}, so every list of every entity and tenant with the same page and size shared one
// cache entry, and a guest could be served (unserialized) rows a manager's list had cached, other filters included.
// RELEVANT FILES: src/Service/BaseService.php

namespace SolcreFrameworkTest\Service;

use Doctrine\Common\Annotations\AnnotationRegistry;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\Setup;
use Laminas\Paginator\Paginator;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Solcre\SolcreFramework2\Service\BaseService;
use SolcreFrameworkTest\TestAsset\Entity\ItemEntity;

require_once __DIR__ . '/../TestAsset/User/UserEntity.php';

class BaseServicePaginatorCacheTest extends TestCase
{
    /** @var string */
    private $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/paginator-cache-' . bin2hex(random_bytes(4));
        mkdir($this->cacheDir);
    }

    protected function tearDown(): void
    {
        $cache = new ReflectionProperty(Paginator::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue(null);
        exec('rm -rf ' . escapeshellarg($this->cacheDir));
    }

    public function testTwoListsWithTheSamePageAndSizeGetTheirOwnRows(): void
    {
        AnnotationRegistry::registerLoader('class_exists');
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = Setup::createAnnotationMetadataConfiguration([dirname(__DIR__) . '/TestAsset/Entity', dirname(__DIR__) . '/TestAsset/User'], true, null, null, false);
        $em = EntityManager::create($db, $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(ItemEntity::class)]);
        foreach ([1, 2] as $id) {
            $db->insert('items', ['id' => $id, 'name' => 'n', 'description' => "d$id"]);
        }

        $service = new class ($em) extends BaseService {
            public function getEntityName(): ?string
            {
                return ItemEntity::class;
            }
        };
        $service->setConfiguration(['solcre-framework' => ['cache' => ['enable' => 1, 'adapter' => 'filesystem', 'dir' => $this->cacheDir, 'ttl' => 3600]]]);

        $ids = static function ($result): array {
            return array_map(static function (ItemEntity $item) {
                return $item->id;
            }, iterator_to_array($result->getItems()));
        };

        self::assertSame([1], $ids($service->fetchAllPaginated(['description' => 'd1'])));
        self::assertSame([2], $ids($service->fetchAllPaginated(['description' => 'd2'])));
    }
}
