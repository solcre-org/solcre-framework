<?php

namespace Solcre\SolcreFramework2\Common;

use Exception;
use Laminas\ApiTools\ApiProblem\ApiProblem;
use Laminas\ApiTools\MvcAuth\Identity\GuestIdentity;
use Laminas\ApiTools\MvcAuth\Identity\IdentityInterface;
use Laminas\ApiTools\MvcAuth\Identity\IdentityInterface as IdentityInterfaceLaminas;
use Laminas\ApiTools\Rest\AbstractResourceListener;
use Laminas\ApiTools\Rest\ResourceEvent;
use Laminas\EventManager\Event;
use Laminas\Http\Request;
use Laminas\Router\RouteMatch;
use Laminas\Stdlib\Parameters;
use Laminas\Stdlib\RequestInterface;
use Psr\Log\LoggerInterface;
use Solcre\SolcreFramework2\Exception\BaseException;
use Solcre\SolcreFramework2\Interfaces\LoggerAwareInterface;
use Solcre\SolcreFramework2\Interfaces\PermissionInterface;
use Solcre\SolcreFramework2\Service\BaseService;

class BaseResource extends AbstractResourceListener
{
    public const NO_PERMISSION = 'permission-undefined';
    private const GUEST_MAX_PAGE_SIZE = 100;
    private const UNEXPECTED_ERROR = 'Ha ocurrido un error inesperado';

    protected $service;
    protected $permissionService;

    /** The request PHP received (Module::onBootstrap); null outside an MVC application. */
    private static $applicationRequest;

    public function __construct(BaseService $service, ?PermissionInterface $permissionService = null)
    {
        $this->service = $service;
        $this->permissionService = $permissionService;
    }

    public function dispatch(ResourceEvent $event)
    {
        try {
            $this->event = $event;

            $this->setIdentity();
            $this->checkPermission($event);

            $request = $event->getRequest();
            if (!$request instanceof Request) {
                throw new BaseException('Request does not exists', 404);
            }

            $method = $request->getMethod();
            if ($method === Request::METHOD_GET) {
                $this->normalizeQueryParams($event);

                $page = $request->getQuery('page', 1);
                $pageSize = $request->getQuery('size', $this->service->getItemsCountPerPage());
                $guestSize = $request->getQuery('size') !== null && $event->getIdentity() instanceof GuestIdentity && ! $this->isForwarded($request);
                if ($guestSize) {
                    $pageSize = is_numeric($pageSize) ? (int) max(1, min(self::GUEST_MAX_PAGE_SIZE, (float) $pageSize)) : $this->service->getItemsCountPerPage();
                }
                $this->service->setCurrentPage($page);
                $this->service->setItemsCountPerPage($pageSize);

                // Remove size parameter
                $parameters = $event->getQueryParams();
                if ($parameters instanceof Parameters & $parameters->offsetExists('size')) {
                    $parameters->offsetUnset('size');
                }
                if ($guestSize) {
                    // api-tools' RestController pages the HAL collection by the request's own `size`, after this.
                    $request->getQuery()->set('size', (string) $pageSize);
                }
            } elseif ($method === Request::METHOD_POST || $method === Request::METHOD_PUT || $method === Request::METHOD_PATCH || $method === Request::METHOD_DELETE) {
                $this->normalizeBodyParams($event);
            }

            return parent::dispatch($event);
        } catch (BaseException $baseException) {
            if (self::isErrorStatus($baseException->getCode())) {
                return new ApiProblem($baseException->getCode(), $baseException->getMessage());
            }

            // Any other code is a wrapped driver or library error, whose message is not for the caller.
            return $this->unexpectedError($baseException);
        } catch (\Throwable $exc) {
            return $this->unexpectedError($exc);
        }
    }

    private function unexpectedError(\Throwable $exc): ApiProblem
    {
        if ($this->service->logger instanceof LoggerInterface) {
            $this->service->logger->error($exc->getMessage());
        }

        return new ApiProblem(self::isErrorStatus($exc->getCode()) ? $exc->getCode() : 500, self::UNEXPECTED_ERROR);
    }

    private static function isErrorStatus($code): bool
    {
        return \is_int($code) && $code >= 400 && $code <= 599;
    }

    public static function bindApplicationRequest(?RequestInterface $request): void
    {
        self::$applicationRequest = $request;
    }

    /**
     * Page generation (api2's RouteForwardPlugin) dispatches a component's stored query, with the visitor's identity,
     * in a request object of its own. Compared by identity: a URI is what the visitor writes.
     */
    private function isForwarded(?RequestInterface $request): bool
    {
        return $request !== null && self::$applicationRequest !== null && $request !== self::$applicationRequest;
    }

    private function setIdentity(): void
    {
        if ($this->service instanceof LoggerAwareInterface) {
            $identityService = $this->service->getIdentityService();
            $identityService->setUserId($this->getLoggedUserId());
            $identityService->setOauthType($this->getLoggedUserOauthType());
        }
    }

    public function getLoggedUserId($event = null)
    {
        $identity = $this->getIdentity();

        if (!empty($event)) {
            $identity = $event->getIdentity();
        }

        $identityData = $identity->getAuthenticationIdentity();

        return $identityData['user_id'] ?? null;
    }

    public function getLoggedUserOauthType(Event $event = null)
    {
        $identity = $this->getLoggedUserIdentity($event);
        if ($identity instanceof IdentityInterface) {
            $identityData = $identity->getAuthenticationIdentity();
            return $identityData['oauth_type'] ?? null;
        }
        return null;
    }

    private function getLoggedUserIdentity(Event $event = null): ?IdentityInterfaceLaminas
    {
        $identity = null;

        if ($event instanceof ResourceEvent) {
            $identity = $event->getIdentity();
        } else {
            $identity = $this->getIdentity();
        }

        return $identity;
    }

    public function checkPermission(ResourceEvent $event, $permissionName = null, $throwExceptions = true): bool
    {
        if (!$this->permissionService instanceof PermissionInterface) {
            return true;
        }

        $permissionName = empty($permissionName) ? $this->getPermissionName() : $permissionName;
        $loggedUserId = $this->getLoggedUserId($event);
        if (empty($permissionName) || $permissionName === self::NO_PERMISSION) {
            return true;
        }

        if ($loggedUserId === null) {
            // Client-credential tokens carry no user and keep passing; only guests are refused. Page generation's
            // sub-requests stay legacy's public reads (ADR 0016): they skip mvc-auth, and v2.1.5 let the guest in.
            if (! $this->getLoggedUserIdentity($event) instanceof GuestIdentity || $this->isForwarded($event->getRequest())) {
                return true;
            }

            if ($throwExceptions) {
                throw new BaseException('Unauthorized', 401);
            }

            return false;
        }

        $hasPermission = $this->permissionService->hasPermission($event->getName(), $permissionName, $loggedUserId, $this->getLoggedUserOauthType($event));
        if (!$hasPermission && $throwExceptions) {
            $this->permissionService->throwMethodNotAllowedForCurrentUserException();
        }
        return $hasPermission;
    }

    public function getPermissionName(): string
    {
        return self::NO_PERMISSION;
    }

    protected function normalizeQueryParams(ResourceEvent $event = null): void
    {
        if ($event === null) {
            return;
        }

        //Get event query params
        $queryParams = $event->getQueryParams() ?: [];
        /* @var $queryParams Parameters */

        //Normalize
        if (($queryParams instanceof Parameters) && $queryParams->count() > 0) {
            //Array for iteration
            $qp = $queryParams->toArray();

            //For each qp
            foreach ($qp as $key => $value) {
                //Check now()
                if ($value === 'now()') {
                    $queryParams->set($key, date('Y-m-d H:i:s'));
                }

                if ($value === 'null') {
                    $queryParams->set($key, null);
                }
            }

            $event->setQueryParams($queryParams);
        }
    }

    protected function normalizeBodyParams(ResourceEvent $event = null): void
    {
        if ($event === null) {
            return;
        }

        $bodyParams = $event->getParam('data', []);

        if (!empty($bodyParams)) {
            //For each qp
            foreach ($bodyParams as $key => $value) {
                if ($value === 'null') {
                    $bodyParams->$key = null;
                }
            }
        }

        $event->setParam('data', (array)$bodyParams);
    }

    public function getUriParam($key)
    {
        $event = $this->getEvent();

        if ($event instanceof ResourceEvent) {
            $route = $event->getRouteMatch();

            if ($route instanceof RouteMatch) {
                return $route->getParam($key);
            }
        }

        return null;
    }
}
