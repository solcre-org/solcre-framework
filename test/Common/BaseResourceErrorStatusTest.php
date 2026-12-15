<?php
// test/Common/BaseResourceErrorStatusTest.php
// Tests that an exception's code becomes the response status only when it is a 4xx or 5xx. BaseResource::dispatch
// passed any code to ApiProblem, so a code of 1xx to 3xx answered an error as 200 or 302, and a BaseException that
// wraps a driver error (a PDO code, its SQLSTATE message) printed the driver's message to the caller.
// RELEVANT FILES: src/Common/BaseResource.php

namespace SolcreFrameworkTest\Common;

use Exception;
use Laminas\ApiTools\ApiProblem\ApiProblem;
use Laminas\ApiTools\MvcAuth\Identity\GuestIdentity;
use Laminas\ApiTools\Rest\ResourceEvent;
use Laminas\Http\Request;
use PHPUnit\Framework\TestCase;
use Solcre\SolcreFramework2\Common\BaseResource;
use Solcre\SolcreFramework2\Exception\BaseException;
use Solcre\SolcreFramework2\Service\BaseService;
use Throwable;

class BaseResourceErrorStatusTest extends TestCase
{
    private function problem(Throwable $thrown): ApiProblem
    {
        $service = $this->getMockBuilder(BaseService::class)->disableOriginalConstructor()->getMockForAbstractClass();
        $resource = new class ($service, $thrown) extends BaseResource {
            private $thrown;

            public function __construct(BaseService $service, Throwable $thrown)
            {
                parent::__construct($service);
                $this->thrown = $thrown;
            }

            public function create($data)
            {
                throw $this->thrown;
            }
        };

        $request = new Request();
        $request->setMethod('POST');
        $event = new ResourceEvent('create');
        $event->setIdentity(new GuestIdentity());
        $event->setRequest($request);
        $event->setParam('data', []);

        return $resource->dispatch($event);
    }

    /** @return array<string, array{0: Throwable}> */
    public function outOfRange(): array
    {
        return [
            'base 200'       => [new BaseException('done', 200)],
            'base 302'       => [new BaseException('moved', 302)],
            'base driver'    => [new BaseException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'db.secret' doesn't exist", 1146)],
            'base no code'   => [new BaseException('SQLSTATE[HY000] [2002] Connection refused')],
            'other 302'      => [new Exception('moved', 302)],
            'other 100'      => [new Exception('continue', 100)],
        ];
    }

    /** @dataProvider outOfRange */
    public function testACodeOutsideFourAndFiveHundredsIsAGeneric500(Throwable $thrown): void
    {
        $problem = $this->problem($thrown)->toArray();

        self::assertSame(500, $problem['status']);
        self::assertSame('Ha ocurrido un error inesperado', $problem['detail']);
    }

    public function testABaseExceptionWithAnErrorCodeKeepsItsStatusAndMessage(): void
    {
        $problem = $this->problem(new BaseException('El candidato no existe', 404))->toArray();

        self::assertSame(404, $problem['status']);
        self::assertSame('El candidato no existe', $problem['detail']);
    }

    public function testAnyOtherExceptionKeepsItsErrorStatusWithAGenericMessage(): void
    {
        $problem = $this->problem(new Exception('Plantilla inválida', 400))->toArray();

        self::assertSame(400, $problem['status']);
        self::assertSame('Ha ocurrido un error inesperado', $problem['detail']);
    }
}
