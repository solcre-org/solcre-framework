<?php

namespace SolcreFrameworkTest\Common;

use Exception;
use Laminas\ApiTools\ApiProblem\ApiProblem;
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
use Solcre\SolcreFramework2\Exception\BaseException;
use Solcre\SolcreFramework2\Interfaces\PermissionInterface;
use Solcre\SolcreFramework2\Service\BaseService;

class BaseResourcePermissionTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseResource::bindApplicationRequest(null);
    }

    private function resource(?PermissionInterface $permissions): BaseResource
    {
        $service = $this->createStub(BaseService::class);

        return new class ($service, $permissions) extends BaseResource {
            public function getPermissionName(): string
            {
                return 'documents';
            }
        };
    }

    private function permissions(bool $allowed): PermissionInterface
    {
        return new class ($allowed) implements PermissionInterface {
            private $allowed;

            public function __construct(bool $allowed)
            {
                $this->allowed = $allowed;
            }

            public function hasPermission(string $event, ?string $permissionName = null, $loggedUserId = null, $oauthType = null, bool $throwExceptions = true): bool
            {
                return $this->allowed;
            }

            public function throwMethodNotAllowedForCurrentUserException(): Exception
            {
                throw new BaseException('Method not allowed for current user', 400);
            }
        };
    }

    private function event(IdentityInterface $identity): ResourceEvent
    {
        $event = new ResourceEvent('delete');
        $event->setIdentity($identity);

        return $event;
    }

    public function testGuestIsRefusedWhenTheResourceNeedsAPermission(): void
    {
        $this->expectException(BaseException::class);
        $this->expectExceptionCode(401);

        $this->resource($this->permissions(true))->checkPermission($this->event(new GuestIdentity()));
    }

    public function testGuestGetsFalseWithoutExceptions(): void
    {
        $this->assertFalse(
            $this->resource($this->permissions(true))->checkPermission($this->event(new GuestIdentity()), null, false)
        );
    }

    public function testGuestDispatchAnswers401(): void
    {
        $problem = $this->resource($this->permissions(true))->dispatch($this->event(new GuestIdentity()));

        $this->assertInstanceOf(ApiProblem::class, $problem);
        $this->assertSame(401, $problem->status);
    }

    public function testLoggedUserWithPermissionPasses(): void
    {
        $identity = new AuthenticatedIdentity(['user_id' => 7]);

        $this->assertTrue($this->resource($this->permissions(true))->checkPermission($this->event($identity)));
    }

    public function testLoggedUserWithoutPermissionIsRefused(): void
    {
        $this->expectException(BaseException::class);
        $this->expectExceptionCode(400);

        $this->resource($this->permissions(false))->checkPermission($this->event(new AuthenticatedIdentity(['user_id' => 7])));
    }

    public function testClientTokenWithoutUserKeepsPassing(): void
    {
        $identity = new AuthenticatedIdentity(['client_id' => 'site-client']);

        $this->assertTrue($this->resource($this->permissions(false))->checkPermission($this->event($identity)));
    }

    public function testResourceWithoutPermissionNameStaysOpen(): void
    {
        $service  = $this->createStub(BaseService::class);
        $resource = new class ($service, $this->permissions(false)) extends BaseResource {
        };

        $this->assertTrue($resource->checkPermission($this->event(new GuestIdentity())));
    }

    public function testResourceWithoutPermissionServiceStaysOpen(): void
    {
        $this->assertTrue($this->resource(null)->checkPermission($this->event(new GuestIdentity())));
    }

    public function testExplicitNoPermissionStaysOpenForGuests(): void
    {
        $this->assertTrue(
            $this->resource($this->permissions(false))->checkPermission($this->event(new GuestIdentity()), BaseResource::NO_PERMISSION)
        );
    }

    // Page generation (ADR 0016) reads permissioned resources for anonymous visitors through RouteForwardPlugin, in a
    // request object of its own; v2.1.5 let that guest through and the guest refusal turned /pages/{id}/generate into
    // a 404. A forwarded request is told apart by identity with the application's request, never by its URI.

    private static function request(string $requestUri): PhpRequest
    {
        $request = new PhpRequest();
        $request->setRequestUri($requestUri);
        $request->setServer(new Parameters(['REQUEST_URI' => $requestUri]));

        return $request;
    }

    private function boot(PhpRequest $applicationRequest): void
    {
        $application = $this->createMock(Application::class);
        $application->method('getRequest')->willReturn($applicationRequest);
        $event = new MvcEvent();
        $event->setApplication($application);
        (new Module())->onBootstrap($event);
    }

    private function guestEvent(PhpRequest $request): ResourceEvent
    {
        $event = new ResourceEvent('fetch');
        $event->setIdentity(new GuestIdentity());
        $event->setRequest($request);

        return $event;
    }

    public function testAForwardedGuestRequestPassesAResourceWithAPermission(): void
    {
        $this->boot(self::request('/004/columnis/pages/1/generate'));
        $forwarded = self::request('/004/columnis/pages/1/generate');
        $forwarded->getUri()->setPath('/004/columnis/pages/1');

        $this->assertTrue($this->resource($this->permissions(false))->checkPermission($this->guestEvent($forwarded)));
    }

    /** @return array<string, array{0: string}> */
    public function directUris(): array
    {
        return [
            'plain'                        => ['/004/columnis/pages/1'],
            'double slash, read as a host' => ['//004/columnis/pages/1'],
            'raw # before the query'       => ['/004/columnis/pages/1#x?size=-1'],
        ];
    }

    /** @dataProvider directUris */
    public function testADirectGuestRequestIsStillRefused(string $requestUri): void
    {
        $request = self::request($requestUri);
        $this->boot($request);

        $problem = $this->resource($this->permissions(true))->dispatch($this->guestEvent($request));

        $this->assertInstanceOf(ApiProblem::class, $problem);
        $this->assertSame(401, $problem->status);
    }
}
