<?php
// test/Filter/ExpandFilterTest.php
// Tests that `expand` from a request cannot crash a list. ExpandEmbeddedStrategy called getCollection() on whatever
// the field held, so `?expand=title(size:1)` on a scalar field, or a null association, answered 500 with the PHP
// error; and `?expand[]=x` reached preg_match_all as an array. A field that holds no collection now prints as it is,
// and an expand that is not a string expands nothing.
// RELEVANT FILES: src/Strategy/ExpandEmbeddedStrategy.php, src/Filter/ExpandFilterService.php

namespace SolcreFrameworkTest\Filter;

use Laminas\ApiTools\Hal\Collection;
use Laminas\ApiTools\Hal\Plugin\Hal;
use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Filter\ExpandFilterService;
use Solcre\SolcreFramework2\Strategy\ExpandEmbeddedStrategy;

class ExpandFilterTest extends TestCase
{
    private function strategy(): ExpandEmbeddedStrategy
    {
        $strategy = new ExpandEmbeddedStrategy();
        $strategy->setExpand(['size' => '1']);

        return $strategy;
    }

    /** @return array<string, array{0: mixed}> */
    public function notCollections(): array
    {
        return [
            'string' => ['a title'],
            'int'    => [7],
            'null'   => [null],
            'object' => [new \DateTime('2020-01-01')],
        ];
    }

    /** @dataProvider notCollections */
    public function testAFieldThatHoldsNoCollectionPrintsAsItIs($value): void
    {
        self::assertSame($value, $this->strategy()->extract($value));
    }

    public function testACollectionIsStillPaged(): void
    {
        $extracted = $this->strategy()->extract(new Collection([1, 2, 3]));

        self::assertSame([1], $extracted->toArray());
    }

    public function testAnExpandThatIsNoStringExpandsNothing(): void
    {
        $filter = new ExpandFilterService($this->createStub(Hal::class));
        $filter->setOptions(['children(size:2)']);

        self::assertSame([], $filter->getOptions());

        $filter->setOptions('children(size:2)');
        self::assertSame(['children' => ['size' => '2']], $filter->getOptions());
    }
}
