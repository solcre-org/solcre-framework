<?php
// test/Hydrator/EntityHydratorNestedRowsTest.php
// Tests that a nested array naming an existing row by its identifier (`{profile: {id: 1, name: ...}}`, a list of
// `{id, label}`) only links that row and never writes its other keys, unless the entity already owns that row through
// a one-to-one or one-to-many association (the account's own profile on an update), whose fields may change. Rows an
// entity shares with others (many-to-one, many-to-many) are only linked, even when it already holds them. A nested
// array without an identifier still creates a new child. In an owned association, an identifier (nested or bare) of a
// row the entity does not hold is dropped, so the row is never moved to the caller; a create holds nothing. Doctrine's
// hydrator loaded the named row and wrote the rest of the array onto it, and the next flush saved it: in api2 a users
// POST with `userProfile: {id, ...}` rewrote another user's profile, and `lines: [1]` moved another account's row.
// Test mappings on SQLite in memory, through BaseService::add and prepareEntity (EntityHydrator).
// RELEVANT FILES: src/Hydrator/EntityHydrator.php, src/Service/BaseService.php, test/TestAsset/Entity/AccountEntity.php,
// test/TestAsset/Entity/ProfileEntity.php, test/TestAsset/Entity/BadgeEntity.php, test/TestAsset/Entity/LineEntity.php,
// test/TestAsset/Service/AccountService.php

namespace SolcreFrameworkTest\Hydrator;

use Doctrine\Common\Annotations\AnnotationRegistry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\Setup;
use PHPUnit\Framework\TestCase;
use SolcreFrameworkTest\TestAsset\Entity\AccountEntity;
use SolcreFrameworkTest\TestAsset\Entity\BadgeEntity;
use SolcreFrameworkTest\TestAsset\Entity\LineEntity;
use SolcreFrameworkTest\TestAsset\Entity\ProfileEntity;
use SolcreFrameworkTest\TestAsset\Service\AccountService;

require_once __DIR__ . '/../TestAsset/User/UserEntity.php';

class EntityHydratorNestedRowsTest extends TestCase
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
        (new SchemaTool($this->em))->createSchema(array_map([$this->em, 'getClassMetadata'], [AccountEntity::class, ProfileEntity::class, BadgeEntity::class, LineEntity::class]));
        $this->db->insert('profiles', ['id' => 1, 'name' => 'Admin']);
        $this->db->insert('profiles', ['id' => 2, 'name' => 'Eve']);
        $this->db->insert('badges', ['id' => 1, 'label' => 'staff']);
        $this->db->insert('badges', ['id' => 2, 'label' => 'buyer']);
        $this->db->insert('accounts', ['id' => 1, 'email' => 'admin@example.com', 'profile_id' => 1, 'main_badge_id' => 1]);
        $this->db->insert('accounts', ['id' => 2, 'email' => 'eve@example.com', 'profile_id' => 2, 'main_badge_id' => 2]);
        $this->db->insert('accounts_badges', ['accountentity_id' => 2, 'badgeentity_id' => 2]);
        $this->db->insert('lines', ['id' => 1, 'text' => 'admin line', 'account_id' => 1]);
        $this->db->insert('lines', ['id' => 2, 'text' => 'eve line', 'account_id' => 2]);
    }

    private function value(string $sql)
    {
        return $this->db->fetchOne($sql);
    }

    private function hydrate(int $id, array $data): AccountEntity
    {
        $account = $this->em->find(AccountEntity::class, $id);
        (new AccountService($this->em))->prepareEntity($data, $account);

        return $account;
    }

    public function testACreateOnlyLinksTheRowsItNames(): void
    {
        $account = (new AccountService($this->em))->add([
            'email' => 'new@example.com',
            'mainBadge' => ['id' => 1, 'label' => 'hacked'],
            'badges' => [['id' => 1, 'label' => 'hacked']],
        ]);
        // add() flushes the account alone; the caller's next full flush saves whatever else the hydrator changed.
        $this->em->flush();

        self::assertSame('staff', $this->value('SELECT label FROM badges WHERE id = 1'));
        self::assertSame(1, (int) $account->getMainBadge()->getId());
        self::assertSame([1], array_map(static function (BadgeEntity $badge) {
            return (int) $badge->getId();
        }, $account->getBadges()->toArray()));
    }

    public function testAnUpdateNeverWritesAnotherAccountsProfile(): void
    {
        $this->hydrate(2, ['profile' => ['id' => 1, 'name' => 'hacked']]);

        self::assertSame('Admin', $this->em->find(ProfileEntity::class, 1)->getName());
    }

    public function testAnUpdateWritesTheProfileTheAccountOwns(): void
    {
        $this->hydrate(2, ['profile' => ['id' => 2, 'name' => 'Eve Paz']]);
        $this->em->flush();

        self::assertSame('Eve Paz', $this->value('SELECT name FROM profiles WHERE id = 2'));
    }

    public function testAnUpdateWritesItsOwnLinesOnly(): void
    {
        $this->hydrate(2, ['lines' => [['id' => 2, 'text' => 'eve line edited'], ['id' => 1, 'text' => 'copied']]]);
        $this->em->flush();

        self::assertSame(['eve line edited', 'copied'], $this->db->fetchFirstColumn('SELECT text FROM lines WHERE account_id = 2 ORDER BY id'));
        self::assertSame(['1', 'admin line'], array_map('strval', $this->db->fetchNumeric('SELECT account_id, text FROM lines WHERE id = 1')));
    }

    public function testALineSentToTheAccountBelongsToItWhateverTheBodySays(): void
    {
        $this->hydrate(2, ['lines' => [['id' => 2, 'text' => 'eve line', 'account' => 1], ['text' => 'new line', 'account' => ['id' => 1]]]]);
        $this->em->flush();

        self::assertSame(['eve line', 'new line'], $this->db->fetchFirstColumn('SELECT text FROM lines WHERE account_id = 2 ORDER BY id'));
        self::assertSame(['admin line'], $this->db->fetchFirstColumn('SELECT text FROM lines WHERE account_id = 1'));
    }

    public function testAZeroPaddedIdNamesTheSameHeldRow(): void
    {
        $this->hydrate(2, ['profile' => ['id' => '002', 'name' => 'Eve Paz'], 'lines' => [['id' => '02', 'text' => 'eve line edited'], '02']]);
        $this->em->flush();

        self::assertSame('Eve Paz', $this->value('SELECT name FROM profiles WHERE id = 2'));
        self::assertSame(['2' => 'eve line edited'], $this->db->fetchAllKeyValue('SELECT id, text FROM lines WHERE account_id = 2'));
    }

    public function testAnUpdateNeverMovesAnotherAccountsRowsByBareId(): void
    {
        $this->hydrate(2, ['profile' => 1, 'lines' => [2, 1]]);
        $this->em->flush();

        self::assertSame('2', (string) $this->value('SELECT profile_id FROM accounts WHERE id = 2'));
        self::assertSame(['1' => '1', '2' => '2'], array_map('strval', $this->db->fetchAllKeyValue('SELECT id, account_id FROM lines ORDER BY id')));
    }

    public function testACreateTakesNoOwnedRowById(): void
    {
        $account = (new AccountService($this->em))->add(['email' => 'new@example.com', 'profile' => 1, 'lines' => [['id' => 2, 'text' => 'copied'], 1]]);
        $this->em->flush();

        self::assertNull($account->getProfile());
        self::assertSame(['1' => '1', '2' => '2'], array_map('strval', $this->db->fetchAllKeyValue('SELECT id, account_id FROM lines WHERE id IN (1, 2)')));
        self::assertSame(['copied'], $this->db->fetchFirstColumn('SELECT text FROM lines WHERE account_id = ' . (int) $account->getId()));
    }

    public function testAnUpdateNeverWritesASharedRowEvenOneItHolds(): void
    {
        $this->hydrate(2, ['mainBadge' => ['id' => 2, 'label' => 'renamed'], 'badges' => [['id' => 2, 'label' => 'renamed'], ['id' => 1, 'label' => 'hacked']]]);
        $this->em->flush();

        self::assertSame(['staff', 'buyer'], [$this->value('SELECT label FROM badges WHERE id = 1'), $this->value('SELECT label FROM badges WHERE id = 2')]);
    }

    public function testANestedArrayWithoutAnIdStillCreatesAChild(): void
    {
        $account = (new AccountService($this->em))->add(['email' => 'new@example.com', 'profile' => ['name' => 'Fresh']]);

        self::assertNotContains((int) $account->getProfile()->getId(), [1, 2]);
        self::assertSame('Fresh', $this->value('SELECT name FROM profiles WHERE id = ' . (int) $account->getProfile()->getId()));
    }
}
