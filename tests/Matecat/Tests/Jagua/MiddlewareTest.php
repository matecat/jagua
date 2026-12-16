<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\HttpMethod;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Routes\Route;
use Throwable;

/**
 * Router::middleware() registers a "*" route: a callback that runs on every request it matches,
 * with the route that answers it. It is the same as respond($method, '*', $callback).
 */
class MiddlewareTest extends AbstractJaguaTestCase
{
    /**
     * @throws Throwable
     */
    public function testMiddlewareRegistersACatchAllRoute(): void
    {
        $route = $this->router->middleware(function (): void {
            echo 'mw|';
        });
        $this->router->respond('GET', '/r', function (): void {
            echo 'route';
        });
        $this->registerHttpErrorEcho();

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('*', $route->originalPath);
        $this->assertNull($route->method);
        $this->assertTrue($route->isMiddleware);
        $this->assertDispatch('mw|route', 200, '/r');
        $this->assertDispatch('mw|404', 404, '/nothing');
    }

    /**
     * @throws Throwable
     */
    public function testMiddlewareTakesAMethod(): void
    {
        $route = $this->router->middleware(function (Request $request, Response $response): void {
            $response->header('X-Preflight', 'yes');
        }, HttpMethod::OPTIONS);
        $this->router->middleware(function (): void {
            echo 'write|';
        }, ['POST', HttpMethod::PUT]);
        $this->router->respond(['GET', 'POST', 'PUT'], '/r', function (): void {
            echo 'route';
        });

        $this->assertSame('OPTIONS', $route->method);
        $this->assertDispatch('route', 200, '/r');
        $this->assertNull($this->router->response()->headers()->get('X-Preflight'));
        $this->assertDispatch('write|route', 200, '/r', 'POST');
        $this->assertDispatch('write|route', 200, '/r', 'PUT');
        $this->assertDispatch('', 200, '/r', 'OPTIONS');
        $this->assertSame('yes', $this->router->response()->headers()->get('X-Preflight'));
    }

    /**
     * Inside with(), the middleware belongs to the namespace.
     *
     * @throws Throwable
     */
    public function testMiddlewareInsideANamespace(): void
    {
        $this->router->with('/admin', function (Router $router): void {
            $router->middleware(function (): void {
                echo 'guard|';
            });
            $router->respond('GET', '/users', function (): void {
                echo 'users';
            });
        });
        $this->router->respond('GET', '/home', function (): void {
            echo 'home';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('guard|users', 200, '/admin/users');
        $this->assertDispatch('guard|404', 404, '/admin');
        $this->assertDispatch('home', 200, '/home');
    }

    /**
     * Middleware runs before every other route, whatever the registration order. Among
     * themselves, middleware keeps the registration order.
     *
     * @throws Throwable
     */
    public function testMiddlewareRunsBeforeTheRoutes(): void
    {
        $this->router->middleware(function (): void {
            echo 'first|';
        });
        $this->router->respond('GET', '/r', function (): void {
            echo 'route';
        });
        $this->router->middleware(function (): void {
            echo 'second|';
        });
        $this->router->respond('GET', '!/admin', function (): void {
            echo 'not-admin|';
        });

        $this->assertDispatch('first|second|not-admin|route', 200, '/r');
    }
}
