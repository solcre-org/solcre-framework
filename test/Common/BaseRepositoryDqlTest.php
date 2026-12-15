<?php
// test/Common/BaseRepositoryDqlTest.php
// Tests that a request cannot write DQL or read a secret through BaseRepository::findBy and findByPaginated. A sort
// direction, a nested filter key, a scalar notIn value and a top-level key that is no field reached the DQL as
// written, so a guest GET could read any mapped row one bit at a time; a LIKE, range or IN filter on a credential, or
// a sort by one, read it bit by bit; and a filter or sort through an association into a user read the user's email. Port of
// api2's vendor/solcre/shared/src/Repository/BaseRepository.php into the framework. Test mappings on SQLite in memory.
// RELEVANT FILES: src/Common/BaseRepository.php, test/TestAsset/Entity/GroupEntity.php,
// test/TestAsset/Entity/ItemEntity.php, test/TestAsset/User/UserEntity.php

namespace SolcreFrameworkTest\Common;

use Doctrine\Common\Annotations\AnnotationRegistry;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\Setup;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Solcre\SolcreFramework2\Common\BaseRepository;
use Solcre\User\Entity\UserEntity;
use SolcreFrameworkTest\TestAsset\Entity\GroupEntity;
use SolcreFrameworkTest\TestAsset\Entity\ItemEntity;

require_once __DIR__ . '/../TestAsset/User/UserEntity.php';

class BaseRepositoryDqlTest extends TestCase
{
    /** @var EntityManager */
    private $em;

    protected function setUp(): void
    {
        AnnotationRegistry::registerLoader('class_exists');
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config = Setup::createAnnotationMetadataConfiguration([__DIR__ . '/../TestAsset/Entity', __DIR__ . '/../TestAsset/User'], true, null, null, false);
        $this->em = EntityManager::create($db, $config);
        (new SchemaTool($this->em))->createSchema(array_map([$this->em, 'getClassMetadata'], [UserEntity::class, GroupEntity::class, ItemEntity::class]));
        $db->insert('users', ['id' => 1, 'email' => 'owner@example.com', 'password' => '$2y$10$abcdefghijklmnopqrstuv']);
        $db->insert('groups_', ['id' => 1, 'name' => 'colors', 'secret_code' => 'S3CRET', 'owner_id' => 1]);
        foreach ([1, 2, 3] as $id) {
            $db->insert('items', ['id' => $id, 'name' => 'same', 'description' => "d$id", 'group_id' => 1]);
        }
    }

    /** Ids in result order, or the exception class when the query fails. */
    private function items(array $params, ?array $orderBy = null): string
    {
        try {
            return implode(',', array_map(static function (ItemEntity $item) {
                return $item->id;
            }, $this->em->getRepository(ItemEntity::class)->findBy($params, $orderBy)));
        } catch (\Throwable $e) {
            return get_class($e);
        }
    }

    private function groupsDql(array $params, ?array $orderBy = null): string
    {
        $query = new ReflectionMethod(BaseRepository::class, 'getFindByQuery');
        $query->setAccessible(true);

        return $query->invoke($this->em->getRepository(GroupEntity::class), $params, $orderBy, ['fields' => false])->getDQL();
    }

    private static function secret(string $guess): string
    {
        return "EXISTS(SELECT g.id FROM SolcreFrameworkTest\\TestAsset\\Entity\\GroupEntity g WHERE g.secretCode = '$guess')";
    }

    public function testASortDirectionCannotCarryDql(): void
    {
        $direction = static function (string $guess) {
            return 'ASC, (CASE WHEN ' . self::secret($guess) . ' THEN a.id ELSE 0 - a.id END) * 1';
        };

        self::assertSame($this->items([], ['name' => $direction('S3CRET')]), $this->items([], ['name' => $direction('nothing')]));
    }

    public function testANestedFilterKeyCannotCarryDql(): void
    {
        $groups = function (string $guess) {
            $key = 'id = 999 OR ' . self::secret($guess) . ' OR items.id';

            return count($this->em->getRepository(GroupEntity::class)->findBy(['items' => [$key => '999']]));
        };

        self::assertSame($groups('S3CRET'), $groups('nothing'));
    }

    public function testAScalarNotInValueIsAValueNotDql(): void
    {
        $value = static function (string $guess) {
            return '0) AND ' . self::secret($guess) . ' AND a.id NOT IN (0';
        };

        self::assertSame($this->items(['notIn' => ['id' => $value('S3CRET')]]), $this->items(['notIn' => ['id' => $value('nothing')]]));
    }

    public function testATopLevelKeyThatIsNotAFieldCannotCarryDql(): void
    {
        $query = static function (string $guess): array {
            return ["id = 999 OR " . self::secret($guess) . " OR a.id" => '999'];
        };

        self::assertSame($this->items($query('S3CRET')), $this->items($query('nothing')));
    }

    /** @return array<string, array{0: array}> */
    public function readingFilters(): array
    {
        return [
            'LIKE'                   => [['secretCode' => '~S3']],
            'range'                  => [['secretCode' => 'A|T']],
            'IN'                     => [['secretCode' => ['S3CRET', 'other']]],
            'notIn'                  => [['notIn' => ['secretCode' => ['S3CRET']]]],
            'nested LIKE'            => [['owner' => ['password' => '~$2y']]],
            'nested exact'           => [['owner' => ['password' => '$2y$10$abcdefghijklmnopqrstuv']]],
            'nested email'           => [['owner' => ['email' => '~@example.com']]],
            'nested LIKE beside id'  => [['owner' => ['id' => '1', 'password' => '~$2y']]],
        ];
    }

    /** @dataProvider readingFilters */
    public function testAFilterCannotReadASecretOrAUsersPersonalData(array $params): void
    {
        self::assertStringNotContainsString('WHERE', $this->groupsDql($params));
    }

    public function testASortCannotOrderByACredential(): void
    {
        $dql = $this->groupsDql([], ['secretCode' => 'ASC', 'owner.password' => 'DESC', 'name' => 'DESC']);

        self::assertStringNotContainsString('secretCode', $dql);
        self::assertStringNotContainsString('password', $dql);
        self::assertStringContainsString('a.name DESC', $dql);
    }

    public function testASortCannotOrderByAUsersPersonalData(): void
    {
        $dql = $this->groupsDql([], ['owner.email' => 'ASC', 'owner.id' => 'DESC']);

        self::assertStringNotContainsString('email', $dql);
        self::assertStringContainsString('.id DESC', $dql);
    }

    /** @return array<string, array{0: string}> */
    public function tokenFields(): array
    {
        return [['client_secret'], ['analyticsToken'], ['couponCode'], ['voucherCode']];
    }

    /** @dataProvider tokenFields */
    public function testTokenFieldsAreSecrets(string $field): void
    {
        $method = new ReflectionMethod(BaseRepository::class, 'readsNoSecret');
        $method->setAccessible(true);

        self::assertFalse($method->invoke(null, $field, '~prefix'));
        self::assertTrue($method->invoke(null, $field, 'WHOLE-VALUE'));
    }

    public function testAnExactMatchOnACredentialStillFilters(): void
    {
        self::assertStringContainsString('a.secretCode =', $this->groupsDql(['secretCode' => 'S3CRET']));
        self::assertSame(1, count($this->em->getRepository(GroupEntity::class)->findBy(['secretCode' => 'S3CRET'])));
    }

    public function testValidSortsAndFiltersStillWork(): void
    {
        self::assertSame('3,2,1', $this->items([], ['id' => 'DESC']));
        self::assertSame('1,2,3', $this->items([], ['id' => 'asc']));
        self::assertSame('2', $this->items(['description' => 'd2']));
        self::assertSame('2', $this->items(['description' => '~2']));
        self::assertSame('1,2', $this->items(['id' => '|2']));
        self::assertSame('1,3', $this->items(['id' => ['1', '3']]));
        self::assertSame('1,3', $this->items(['notIn' => ['id' => ['2']]]));
        self::assertSame('1', $this->items(['notIn' => ['id' => '2,3']]));
        self::assertSame('1,2,3', $this->items(['description' => '!null']));
        self::assertSame('', $this->items(['description' => null]));
        self::assertSame('1,2,3', $this->items(['category' => ['name' => 'colors']]));
        self::assertSame(1, count($this->em->getRepository(GroupEntity::class)->findBy(['items' => ['description' => 'd3']])));
        self::assertSame(1, count($this->em->getRepository(GroupEntity::class)->findBy(['owner' => ['id' => '1']])));
        self::assertSame(1, count($this->em->getRepository(GroupEntity::class)->findBy(['owner' => 1])));
    }
}
