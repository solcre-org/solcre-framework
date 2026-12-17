<?php

namespace SolcreFrameworkTest\Common;

use Exception;
use Laminas\ApiTools\MvcAuth\Identity\AuthenticatedIdentity;
use Laminas\ApiTools\MvcAuth\Identity\GuestIdentity;
use Laminas\ApiTools\MvcAuth\Identity\IdentityInterface;
use Laminas\ApiTools\Rest\ResourceEvent;
use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Common\BaseResource;
use Solcre\SolcreFramework2\Exception\BaseException;
use Solcre\SolcreFramework2\Interfaces\PermissionInterface;
use Solcre\SolcreFramework2\Service\BaseService;

class BaseResourcePermissionTest extends TestCase
{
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
            public function __construct(private bool $allowed)
            {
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

    public function testLoggedUserWithPermissionPasses(): void
    {
        $identity = new AuthenticatedIdentity(['user_id' => 7]);

        $this->assertTrue($this->resource($this->permissions(true))->checkPermission($this->event($identity)));
    }

    public function testLoggedUserWithoutPermissionIsRefused(): void
    {
        $this->expectException(BaseException::class);

        $this->resource($this->permissions(false))->checkPermission($this->event(new AuthenticatedIdentity(['user_id' => 7])));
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

    public function testClientTokenWithoutUserIsRefused(): void
    {
        $identity = new AuthenticatedIdentity(['client_id' => 'rrhh-sync']);

        $this->expectException(BaseException::class);
        $this->expectExceptionCode(401);

        $this->resource($this->permissions(true))->checkPermission($this->event($identity));
    }

    public function testClientTokenWithoutUserGetsFalseWithoutExceptions(): void
    {
        $identity = new AuthenticatedIdentity(['client_id' => 'rrhh-sync']);

        $this->assertFalse($this->resource($this->permissions(true))->checkPermission($this->event($identity), null, false));
    }
}
