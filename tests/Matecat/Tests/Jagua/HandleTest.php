<?php

/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\AbstractResponse;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use RuntimeException;
use Throwable;

/**
 * Router::handle() runs a request as dispatch() does and returns the response without sending it
 */
final class HandleTest extends AbstractJaguaTestCase
{
    /**
     * @throws Throwable
     */
    public function testHandleReturnsTheResponseOfTheRouteWithoutSendingIt(): void
    {
        $this->router->respond('GET', '/page', fn() => 'page body');

        $this->expectOutputString('');
        $response = $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertSame('page body', $response->body());
        $this->assertSame(200, $response->code());
        $this->assertFalse($response->isSent());
        $this->assertSame($response, $this->router->response());
    }

    /**
     * @throws Throwable
     */
    public function testHandleRunsTheMiddlewareTheRouteAndTheAfterDispatchCallbacksInOrder(): void
    {
        $this->router->respond('GET', '/page', fn(Request $request, Response $response) => $response->append('route;'));
        $this->router->middleware(fn(Request $request, Response $response) => $response->append('middleware;'));
        $this->router->afterDispatch(fn(Router $router) => $router->response()->append('after;'));

        $response = $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertSame('middleware;route;after;', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testHandleGivesTheNamedParamsOfTheRouteToTheRequest(): void
    {
        $this->router->respond('GET', '/users/[i:id]', fn(Request $request) => 'user ' . $request->param('id'));

        $response = $this->router->handle(MockRequestFactory::create('/users/42'));

        $this->assertSame('user 42', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testHandleGivesARequestNoRouteMatchesToTheHttpErrorHandlers(): void
    {
        $codes = [];
        $this->router->respond('GET', '/page', fn() => 'page body');
        $this->router->onHttpError(function (int $code, Router $router, HttpExceptionInterface $e) use (&$codes) {
            $codes[] = $code;
            $router->response()->body('not here');
        });

        $response = $this->router->handle(MockRequestFactory::create('/missing'));

        $this->assertSame([404], $codes);
        $this->assertSame(404, $response->code());
        $this->assertSame('not here', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testHandleReturnsTheResponseARouteReturns(): void
    {
        $created = new Response('created', 201);
        $this->router->respond('POST', '/items', fn() => $created);

        $response = $this->router->handle(MockRequestFactory::create('/items', 'POST'));

        $this->assertSame($created, $response);
        $this->assertSame($created, $this->router->response());
    }

    /**
     * @throws Throwable
     */
    public function testHandleWorksOnTheResponseItIsGiven(): void
    {
        $given = new Response('before;');
        $this->router->respond('GET', '/page', fn() => 'route;');

        $response = $this->router->handle(MockRequestFactory::create('/page'), $given);

        $this->assertSame($given, $response);
        $this->assertSame('before;route;', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testHandleLeavesTheOutputOfARouteToTheCaller(): void
    {
        $level = ob_get_level();
        $levelInRoute = null;
        $this->router->respond('GET', '/page', function () use (&$levelInRoute) {
            $levelInRoute = ob_get_level();
            echo 'echoed;';

            return 'body;';
        });

        $this->expectOutputString('echoed;');
        $response = $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertSame($level, $levelInRoute);
        $this->assertSame($level, ob_get_level());
        $this->assertSame('body;', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testTheResponseOfHandleNeverStreams(): void
    {
        $allowedInRoute = null;
        $this->router->respond('GET', '/page', function (Request $request, Response $response) use (&$allowedInRoute) {
            $allowedInRoute = $response->isStreamingAllowed();
            $response->chunk('piece;');
        });

        $this->expectOutputString('piece;');
        $response = $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertFalse($allowedInRoute);
        $this->assertTrue($response->isChunked());
        // The rule handle() set for the other responses is back to what it was
        $this->assertTrue(AbstractResponse::allowStreamingInDispatch(true));
    }

    /**
     * @throws Throwable
     */
    public function testTheResponseHandleReturnsDoesNotStreamLater(): void
    {
        $this->router->respond('GET', '/page', fn() => 'body;');

        $response = $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertFalse($response->isStreamingAllowed());
    }

    /**
     * @throws Throwable
     */
    public function testAResponseARouteCreatesDoesNotStreamWhileHandleRuns(): void
    {
        $allowed = null;
        $this->router->respond('GET', '/page', function () use (&$allowed) {
            $allowed = (new Response())->isStreamingAllowed();
        });

        $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertFalse($allowed);
    }

    /**
     * @throws Throwable
     */
    public function testHandleLeavesTheRestOfAChunkedBodyInTheResponse(): void
    {
        $this->router->respond('GET', '/page', function (Request $request, Response $response) {
            $response->chunk('piece;');
            $response->unlock()->body('rest;');
        });

        $this->expectOutputString('piece;');
        $response = $this->router->handle(MockRequestFactory::create('/page'));

        $this->assertSame('rest;', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testAnExceptionLeavingHandleMarksTheResponseAs500AndRestoresTheStreamingRule(): void
    {
        $level = ob_get_level();
        $this->router->respond('GET', '/page', function () {
            echo 'echoed;';
            throw new RuntimeException('route failed');
        });

        $this->expectOutputString('echoed;');
        try {
            $this->router->handle(MockRequestFactory::create('/page'));
            $this->fail('handle() should rethrow the exception of the route');
        } catch (UnhandledException $e) {
            $this->assertSame('route failed', $e->getMessage());
        }

        $this->assertSame(500, $this->router->response()->code());
        $this->assertSame($level, ob_get_level());
        $this->assertTrue(AbstractResponse::allowStreamingInDispatch(true));
    }

    /**
     * @throws Throwable
     */
    public function testHandleEmptiesTheBodyOfAHeadResponse(): void
    {
        $this->router->respond('GET', '/page', fn() => 'page body');
        $this->router->afterDispatch(fn(Router $router) => $router->response()->append(';after'));

        $response = $this->router->handle(MockRequestFactory::create('/page', 'HEAD'));

        $this->assertSame('', $response->body());
        $this->assertSame(200, $response->code());
    }

    /**
     * @throws Throwable
     */
    public function testHandleKeepsTheBodyOfALockedHeadResponse(): void
    {
        $this->router->respond(
            'GET',
            '/page',
            fn(Request $request, Response $response) => $response->body('kept')->lock()
        );

        $response = $this->router->handle(MockRequestFactory::create('/page', 'HEAD'));

        $this->assertSame('kept', $response->body());
    }
}
