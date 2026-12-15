<?php
// test/Common/BaseResourcePageSizeTest.php
// Tests that a guest cannot dump a public list in one request: `size` reached BaseService::setItemsCountPerPage as
// written, and Laminas Paginator returns every row for a value below 1, so `?size=-1` or `size=2147483648` on any
// public list read the whole table. A guest's size is now 1 to 100; a token holder keeps `size=-1`, and a page
// generation sub-request (RouteForwardPlugin, the visitor's identity with a component's stored size) keeps its size.
// A sub-request is told apart by object identity with the application's request (bound by Module::onBootstrap),
// never by its URI, which the visitor writes: `//004/news` or a raw `#` used to pass for a sub-request.
// RELEVANT FILES: src/Common/BaseResource.php, src/Module.php, src/Service/BaseService.php

namespace SolcreFrameworkTest\Common;

use Laminas\ApiTools\MvcAuth\Identity\AuthenticatedIdentity;
use Laminas\ApiTools\MvcAuth\Identity\GuestIdentity;
use Laminas\ApiTools\MvcAuth\Identity\IdentityInterface;
use Laminas\ApiTools\Rest\ResourceEvent;
use Laminas\Http\PhpEnvironment\Request as PhpRequest;
use Laminas\Mvc\Application;
use Laminas\Mvc\MvcEvent;
use Laminas\Stdlib\Parameters;
use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Common\BaseResource;
use Solcre\SolcreFramework2\Module;
use Solcre\SolcreFramework2\Service\BaseService;

class BaseResourcePageSizeTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseResource::bindApplicationRequest(null);
    }

    /** A request as PHP builds it from REQUEST_URI, the way Laminas derives its URI path. */
    private static function request(string $requestUri, array $query): PhpRequest
    {
        $request = new PhpRequest();
        $request->setMethod('GET');
        $request->setRequestUri($requestUri);
        $request->setServer(new Parameters(['REQUEST_URI' => $requestUri]));
        $request->setQuery(new Parameters($query));

        return $request;
    }

    /** Boots the framework module with `$applicationRequest` as the application's request. */
    private function boot(PhpRequest $applicationRequest): void
    {
        $application = $this->createMock(Application::class);
        $application->method('getRequest')->willReturn($applicationRequest);
        $event = new MvcEvent();
        $event->setApplication($application);
        (new Module())->onBootstrap($event);
    }

    /** The page size the service gets for a GET list dispatched with `$request`. */
    private function dispatched(IdentityInterface $identity, PhpRequest $request)
    {
        $service = $this->getMockBuilder(BaseService::class)->disableOriginalConstructor()->onlyMethods([])->getMockForAbstractClass();
        $resource = new class ($service) extends BaseResource {
        };

        $event = new ResourceEvent('fetchAll');
        $event->setIdentity($identity);
        $event->setRequest($request);
        $event->setQueryParams($request->getQuery());
        $resource->dispatch($event);

        return $service->getItemsCountPerPage();
    }

    /** The page size for a direct GET list with `$query`: the request is the application's own. */
    private function pageSize(IdentityInterface $identity, array $query, string $requestUri = '/011/columnis/news')
    {
        $request = self::request($requestUri, $query);
        $this->boot($request);

        return $this->dispatched($identity, $request);
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    public function guestSizes(): array
    {
        return [
            'minus one'      => ['-1', 1],
            'zero'           => ['0', 1],
            'past int32'     => ['2147483648', 100],
            'exponent'       => ['1e30', 100],
            'past PHP_INT'   => ['99999999999999999999999', 100],
            'shop page'      => ['100', 100],
            'one past'       => ['101', 100],
            'usual'          => ['12', 12],
            'word'           => ['all', 50],
            'list'           => [['-1'], 50],
        ];
    }

    /** @dataProvider guestSizes */
    public function testAGuestsSizeIsOneToAHundred($size, int $expected): void
    {
        self::assertSame($expected, $this->pageSize(new GuestIdentity(), ['size' => $size]));
    }

    public function testAGuestWithoutSizeGetsTheDefault(): void
    {
        self::assertSame(50, $this->pageSize(new GuestIdentity(), []));
    }

    public function testATokenHolderKeepsSizeMinusOne(): void
    {
        self::assertSame(-1, $this->pageSize(new AuthenticatedIdentity(['user_id' => 7]), ['size' => '-1']));
        self::assertSame(-1, $this->pageSize(new AuthenticatedIdentity(['client_id' => 'site']), ['size' => '-1']));
    }

    /** @return array<string, array{0: string}> */
    public function trickyUris(): array
    {
        return [
            'double slash, read as a host' => ['//004/columnis/news?size=-1'],
            'raw # before the query'       => ['/004/columnis/news#x?size=-1'],
            'scheme and host'              => ['http://api2.columnis.com/004/columnis/news?size=-1'],
        ];
    }

    /** @dataProvider trickyUris */
    public function testAGuestsTrickyUriIsStillCapped(string $requestUri): void
    {
        self::assertSame(1, $this->pageSize(new GuestIdentity(), ['size' => '-1'], $requestUri));
    }

    /** api-tools' RestController::getList pages the HAL collection by the request's own `size`, after the resource. */
    public function testTheRequestThatPagesTheCollectionCarriesTheGuestsCap(): void
    {
        $request = self::request('/011/columnis/news', ['size' => '-1']);
        $this->boot($request);
        $this->dispatched(new GuestIdentity(), $request);

        self::assertSame(1, (int) $request->getQuery('size'));
    }

    public function testAGuestIsCappedWhenNoApplicationRequestIsBound(): void
    {
        self::assertSame(1, $this->dispatched(new GuestIdentity(), self::request('/011/columnis/news', ['size' => '-1'])));
    }

    public function testAPageGenerationSubRequestKeepsItsComponentsSize(): void
    {
        $this->boot(self::request('/011/columnis/pages/5/generate', []));

        // RouteForwardPlugin::simulateEvent: a request of its own, its path set to the component's route.
        $forwarded = self::request('/011/columnis/pages/5/generate', ['size' => '-1']);
        $forwarded->getUri()->setPath('/011/ecommerce/products');

        self::assertSame(-1, $this->dispatched(new GuestIdentity(), $forwarded));
    }
}
