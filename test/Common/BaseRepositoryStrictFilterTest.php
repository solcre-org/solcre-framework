<?php

namespace SolcreFrameworkTest\Common;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Common\BaseRepository;
use Solcre\SolcreFramework2\Exception\BaseException;
use SolcreFrameworkTest\TestAsset\Entity\Account;
use SolcreFrameworkTest\TestAsset\Entity\AllowingPostRepository;
use SolcreFrameworkTest\TestAsset\Entity\Post;

class BaseRepositoryStrictFilterTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $config = new \Doctrine\ORM\Configuration();
        $config->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/../TestAsset/Entity']));
        $config->setProxyDir(sys_get_temp_dir());
        $config->setProxyNamespace('StrictFilterProxies');
        $this->em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $admin = $this->account('admin@example.test', 'admin', '$2y$hashadmin', 'tok-abc');
        $bob   = $this->account('bob@example.test', 'user', '$2y$hashbob', null);
        $bob->referrer = $admin;
        $this->em->persist($admin);
        $this->em->persist($bob);
        foreach ([['Alpha', $bob], ['Beta', $admin], ['Gamma', $bob]] as [$title, $author]) {
            $post         = new Post();
            $post->title  = $title;
            $post->author = $author;
            $this->em->persist($post);
        }
        $this->em->flush();
        $this->em->clear();
    }

    private function account(string $email, string $role, string $password, ?string $token): Account
    {
        $account                = new Account();
        $account->email         = $email;
        $account->role          = $role;
        $account->password      = $password;
        $account->recoveryToken = $token;

        return $account;
    }

    /** Runs a raw query string the way a consumer resource does and returns the matching titles, or the exception class. */
    private function titles(string $queryString, string $entity = Post::class, bool $allowing = false): array|string
    {
        parse_str($queryString, $params);
        $repository = $allowing
            ? new AllowingPostRepository($this->em, $this->em->getClassMetadata(Post::class))
            : $this->em->getRepository($entity);
        try {
            $rows = $repository->findByPaginated($params, $params['sort'] ?? [])->getItems(0, 100);
            $rows = iterator_to_array($rows);
        } catch (\Throwable $e) {
            return $e::class;
        }
        $titles = array_map(static fn ($row) => $row->title ?? $row->email, $rows);
        sort($titles);
        $this->em->clear();

        return $titles;
    }

    private function allowing(string $queryString): array|string
    {
        return $this->titles($queryString, Post::class, true);
    }

    public function testAssociationKeyInjectionIsRefused(): void
    {
        $this->assertSame(BaseException::class, $this->titles('author[id %3D 0 OR 1 %3D 1 OR author.id]=0'));
        $this->assertSame(BaseException::class, $this->titles('author[id %3D 9 AND 1 %3D 0 OR author.id]=0'));
    }

    public function testBlindSubqueryInjectionIsInert(): void
    {
        $hit  = $this->titles("author[id IN (SELECT u2.id FROM " . Account::class . " u2 WHERE u2.recoveryToken LIKE 'tok-a%25') OR author.id]=0");
        $miss = $this->titles("author[id IN (SELECT u2.id FROM " . Account::class . " u2 WHERE u2.recoveryToken LIKE 'tok-z%25') OR author.id]=0");
        $this->assertSame($miss, $hit);
    }

    public function testNotInInjectionKeyIsRefused(): void
    {
        $this->assertSame(BaseException::class, $this->titles("notIn[title %3D 'Alpha' AND a.id][]=0"));
    }

    public function testNotInStringValueCannotCarryDql(): void
    {
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->titles('notIn[id]=3) AND (1 %3D 0'));
    }

    public function testTopLevelUnmappedKeyIsRefused(): void
    {
        $this->assertSame(BaseException::class, $this->titles('title %3D title OR a.id=1 OR a.title=x'));
    }

    public function testLikeOnRelatedSecretFieldIsRefused(): void
    {
        $this->assertSame(BaseException::class, $this->titles('author[password]=~$2y$hashadmin'));
        $this->assertSame(BaseException::class, $this->titles('author[recoveryToken]=~tok-a'));
    }

    public function testRangeOnRelatedFieldNotInAllowlistIsRefused(): void
    {
        $this->assertSame(BaseException::class, $this->titles('author[role]=b|c'));
    }

    public function testLikeOnRootSecretFieldIsRefused(): void
    {
        $this->assertSame(BaseException::class, $this->titles('accessToken=~a'));
        $this->assertSame(BaseException::class, $this->titles('password=~hashadmin', Account::class));
    }

    public function testSortDirectionInjectionIsNeutralised(): void
    {
        $this->assertNotSame(\Doctrine\ORM\Query\QueryException::class, $this->titles('sort[title]=ASC, a.id DESC'));
        $this->assertIsArray($this->titles('sort[title]=ASC, a.id DESC'));
        $this->assertIsArray($this->titles('sort[title]=desc'));
    }

    public function testSortDirectionFallsBackToAsc(): void
    {
        $repository = new class ($this->em, $this->em->getClassMetadata(Post::class)) extends BaseRepository {
            public function dql(array $orderBy): string
            {
                $qb = $this->createQueryBuilder('a');
                $this->setOrderBy($orderBy, $qb, 'a');

                return $qb->getDQL();
            }
        };
        $this->assertStringEndsWith('ORDER BY a.title ASC', $repository->dql(['title' => 'ASC, a.id DESC']));
        $this->assertStringEndsWith('ORDER BY a.title DESC', $repository->dql(['title' => 'desc']));
        $this->assertStringNotContainsString('ORDER BY', $repository->dql(['accessToken' => 'ASC']));
    }

    // Regressions: legitimate inputs that must behave the same before and after.

    public function testAssociationIdListStillFilters(): void
    {
        $bobId   = $this->em->getRepository(Account::class)->findOneBy(['email' => 'bob@example.test'])->id;
        $adminId = $this->em->getRepository(Account::class)->findOneBy(['email' => 'admin@example.test'])->id;
        $this->em->clear();
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->titles("author[]=$bobId&author[]=$adminId"));
        $this->assertSame(['Alpha', 'Gamma'], $this->titles("author[]=$bobId"));
        $this->assertSame(['Alpha', 'Gamma'], $this->titles("author[id]=$bobId"));
    }

    public function testScalarEqualityStillFilters(): void
    {
        $this->assertSame(['Beta'], $this->titles('title=Beta'));
    }

    public function testListOnRootFieldStillFilters(): void
    {
        $this->assertSame(['Alpha', 'Beta'], $this->titles('title[]=Alpha&title[]=Beta'));
    }

    public function testLikeAndRangeOnRootNonSecretFieldStillWork(): void
    {
        $this->assertSame(['Gamma'], $this->titles('title=~amm'));
        $this->assertSame(['Alpha', 'Beta'], $this->titles('title=A|C'));
    }

    public function testNullAndNotNullStillWork(): void
    {
        $this->assertSame([], $this->titles('subtitle=!null'));
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->titles('subtitle=null'));
    }

    public function testNotInOnMappedFieldStillWorks(): void
    {
        $this->assertSame(['Alpha', 'Gamma'], $this->titles('notIn[title][]=Beta'));
    }

    public function testSortStillOrders(): void
    {
        parse_str('sort[title]=DESC', $params);
        $titles = array_map(static fn ($p) => $p->title, iterator_to_array($this->em->getRepository(Post::class)->findByPaginated([], $params['sort'])->getItems(0, 10)));
        $this->assertSame(['Gamma', 'Beta', 'Alpha'], $titles);
    }

    public function testAllowlistedRelatedSubFieldStillFilters(): void
    {
        $this->assertSame(['Beta'], $this->allowing('author[role]=admin'));
    }

    public function testAllowlistCannotUnlockASecretField(): void
    {
        $this->assertSame(BaseException::class, $this->allowing('author[password]=~hashadmin'));
    }

    public function testAllowlistDoesNotOpenOtherSubFields(): void
    {
        $this->assertSame(BaseException::class, $this->allowing('author[email]=admin@example.test'));
    }

    public function testAllowlistedAssociationSubFieldStillFilters(): void
    {
        $this->assertSame(['Alpha', 'Gamma'], $this->allowing('author[referrer]=1'));
    }
}
