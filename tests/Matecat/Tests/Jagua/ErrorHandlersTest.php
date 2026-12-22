<?php

/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Dispatch\ErrorHandlers;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\RouteCacheException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\ServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

final class ErrorHandlersTest extends TestCase
{
    private ErrorHandlers $handlers;
    private Router $router;
    private Response $response;
    private ServiceProvider $service;

    /**
     * @throws Throwable
     */
    protected function setUp(): void
    {
        $this->handlers = new ErrorHandlers();
        $this->service = new ServiceProvider();
        $this->router = new Router($this->service);
        $this->response = new Response();
    }

    /**
     * Ends the session that a redirect test opens to flash its message
     */
    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    /**
     * Hands an exception to the error handlers, with the response of the test unless another one is given
     *
     * @throws Throwable What error() lets leave
     */
    private function raise(?Throwable $error = null, ?Response $response = null): void
    {
        $this->handlers->error($error ?? new RuntimeException('failed'), $this->router, $response ?? $this->response);
    }

    /**
     * @throws Throwable
     */
    private function assertLeavesAsUnhandled(RuntimeException $error): void
    {
        try {
            $this->raise($error);
            $this->fail('error() should throw');
        } catch (UnhandledException $e) {
            $this->assertSame($error->getMessage(), $e->getMessage());
            $this->assertSame($error->getCode(), $e->getCode());
            $this->assertSame($error, $e->getPrevious());
        }
    }

    /**
     * @throws Throwable
     */
    public function testAnErrorWithNoHandlerThrowsUnhandledExceptionAndMarksTheResponseAs500(): void
    {
        $this->assertLeavesAsUnhandled(new RuntimeException('failed', 7));

        $this->assertSame(500, $this->response->code());
    }

    /**
     * The code can be a string: a PDOException has the SQLSTATE, such as '42S02'. PDO may not be installed,
     * so the test uses its own exception.
     *
     * @throws Throwable
     */
    public function testAnErrorWithACodeThatIsNotAnIntegerLeavesWithTheCode0(): void
    {
        $error = new class ('no such table') extends RuntimeException {
            /** @var int|string */
            protected $code = '42S02';
        };

        try {
            $this->raise($error);
            $this->fail('error() should throw');
        } catch (UnhandledException $e) {
            $this->assertSame('no such table', $e->getMessage());
            $this->assertSame(0, $e->getCode());
            $this->assertSame($error, $e->getPrevious());
        }
    }

    /**
     * @throws Throwable
     */
    public function testARoutePathCompilationErrorWithNoHandlerLeavesAsItIs(): void
    {
        $error = RoutePathCompilationException::createFromRoute(new Route(fn() => null, '/a'));

        $this->expectExceptionObject($error);
        $this->raise($error);
    }

    /**
     * @throws Throwable
     */
    public function testARouteCacheErrorSkipsTheHandlers(): void
    {
        $called = false;
        $this->handlers->onError(function () use (&$called) {
            $called = true;
        });
        $error = new RouteCacheException('stale cache');

        try {
            $this->raise($error);
            $this->fail('error() should rethrow the route cache error');
        } catch (RouteCacheException $e) {
            $this->assertSame($error, $e);
        }

        $this->assertFalse($called);
        $this->assertSame(500, $this->response->code());
    }

    /**
     * @throws Throwable
     */
    public function testOnlyTheLastHandlerAddedRunsAndTheResponseIsLockedAfterIt(): void
    {
        $calls = [];
        $this->handlers->onError(function () use (&$calls) {
            $calls[] = 'first';
        });
        $this->handlers->onError(function (Router $router, string $message, string $class, Throwable $t) use (&$calls) {
            $calls[] = [$router, $message, $class, $t];

            return true;
        });
        $error = new RuntimeException('failed');

        $this->raise($error);

        $this->assertSame([[$this->router, 'failed', RuntimeException::class, $error]], $calls);
        $this->assertTrue($this->response->isLocked());
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('resultsThatDoNotHandleTheError')]
    public function testTheErrorLeavesUnlessTheHandlerReturnsTrue(mixed $result): void
    {
        $this->handlers->onError(function () use ($result): mixed {
            $this->response->code(503);

            return $result;
        });
        $this->assertLeavesAsUnhandled(new RuntimeException('failed', 7));

        $this->assertSame(500, $this->response->code());
        $this->assertFalse($this->response->isLocked());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function resultsThatDoNotHandleTheError(): array
    {
        return [
            'null' => [null],
            'false' => [false],
            'the integer 1' => [1],
            'the string true' => ['true'],
            'an object' => [new stdClass()],
        ];
    }

    /**
     * @throws Throwable
     */
    public function testAHandledErrorIsA500UnlessTheHandlerSetsACode(): void
    {
        $this->handlers->onError(fn(): bool => true);
        $this->raise();
        $this->assertSame(500, $this->response->code());
        $this->assertTrue($this->response->isLocked());

        $response = new Response();
        $this->handlers->onError(function () use ($response): bool {
            $response->code(503);

            return true;
        });
        $this->raise(response: $response);
        $this->assertSame(503, $response->code());
        $this->assertTrue($response->isLocked());
    }

    /**
     * @throws Throwable
     */
    public function testARoutePathCompilationErrorThatIsNotHandledLeavesAsItIs(): void
    {
        $this->handlers->onError(fn() => null);
        $error = RoutePathCompilationException::createFromRoute(new Route(fn() => null, '/a'));

        $this->expectExceptionObject($error);
        $this->raise($error);
    }

    /**
     * @throws Throwable
     */
    public function testALockedResponseKeepsItsCode(): void
    {
        $locked = (new Response('', 403))->lock();

        $this->handlers->onError(fn(): bool => true);
        $this->raise(response: $locked);
        $this->assertSame(403, $locked->code());

        $this->handlers->onError(fn() => null);
        try {
            $this->raise(response: $locked);
            $this->fail('error() should throw');
        } catch (UnhandledException $e) {
            $this->assertSame('failed', $e->getMessage());
        }
        $this->assertSame(403, $locked->code());
    }

    /**
     * @throws Throwable
     */
    public function testAStringThatIsNotCallableRedirectsThere(): void
    {
        $this->handlers->onError('/error-page');

        $this->raise();

        $this->assertSame(302, $this->response->code());
        $this->assertSame('/error-page', $this->response->headers()->get('Location'));
        $this->assertTrue($this->response->isLocked());
        $this->assertSame(['info' => ['failed']], $this->service->flashes());
    }

    /**
     * @throws Throwable
     */
    public function testAStringThatBecameCallableIsCalledAsAFunction(): void
    {
        $function = 'jagua_error_handlers_test_late_function';
        $this->handlers->onError($function);
        if (!function_exists($function)) {
            eval('function ' . $function . '(): bool { return $GLOBALS["jagua_late_called"] = true; }');
        }

        $this->raise();

        $this->assertTrue($GLOBALS['jagua_late_called']);
        $this->assertSame(500, $this->response->code());
    }

    /**
     * @throws Throwable
     */
    public function testAHandlerThatThrowsMarksTheResponseAs500UnlessItIsLocked(): void
    {
        $this->handlers->onError(function () {
            throw new RuntimeException('handler failed');
        });

        try {
            $this->raise();
            $this->fail('error() should rethrow what the handler throws');
        } catch (RuntimeException $e) {
            $this->assertSame('handler failed', $e->getMessage());
        }
        $this->assertSame(500, $this->response->code());

        $locked = (new Response('', 403))->lock();
        try {
            $this->raise(response: $locked);
            $this->fail('error() should rethrow what the handler throws');
        } catch (RuntimeException) {
        }
        $this->assertSame(403, $locked->code());
    }

    /**
     * @throws Throwable
     */
    public function testAnHttpErrorSetsTheCodeAndRunsEveryHandlerFromTheLastAdded(): void
    {
        $calls = [];
        $route = new Route(fn() => null);
        $this->handlers->onHttpError(function (int $code) use (&$calls) {
            $calls[] = 'callable ' . $code;
        });
        $this->handlers->onHttpError($route);
        $this->handlers->onHttpError(function (int $code, Router $router, HttpExceptionInterface $e) use (&$calls) {
            $calls[] = [$code, $router, $e];
        });
        $error = HttpException::createFromCode(404);

        $this->handlers->httpError($error, $this->router, $this->response, function (Route $ran) use (&$calls) {
            $calls[] = $ran;
        });

        $this->assertSame([[404, $this->router, $error], $route, 'callable 404'], $calls);
        $this->assertSame(404, $this->response->code());
    }

    /**
     * @throws Throwable
     */
    public function testAnHttpErrorKeepsTheCodeOfALockedResponse(): void
    {
        $locked = (new Response('', 403))->lock();

        $this->handlers->httpError(HttpException::createFromCode(404), $this->router, $locked, fn() => null);

        $this->assertSame(403, $locked->code());
    }
}
