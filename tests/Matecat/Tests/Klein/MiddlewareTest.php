<?php

declare(strict_types=1);

namespace Matecat\Tests\Klein;

use Klein\HttpMethod;
use Klein\Klein;
use Klein\Request;
use Klein\Response;
use Klein\Routes\Route;
use Throwable;

/**
 * Klein::middleware() registers a "*" route: a callback that runs on every request it matches,
 * with the route that answers it. It is the same as respond($method, '*', $callback).
 */
class MiddlewareTest extends AbstractKleinTestCase
{
    /**
     * @throws Throwable
     */
    public function testMiddlewareRegistersACatchAllRoute(): void
    {
        $route = $this->klein_app->middleware(function (): void {
            echo 'mw|';
        });
        $this->klein_app->respond('GET', '/r', function (): void {
            echo 'route';
        });
        $this->registerHttpErrorEcho();

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('*', $route->originalPath);
        $this->assertNull($route->method);
        $this->assertTrue($route->isMiddleware);
        $this->assertFalse($route->countMatch);
        $this->assertDispatch('mw|route', 200, '/r');
        $this->assertDispatch('mw|404', 404, '/nothing');
    }

    /**
     * @throws Throwable
     */
    public function testMiddlewareTakesAMethod(): void
    {
        $route = $this->klein_app->middleware(function (Request $request, Response $response): void {
            $response->header('X-Preflight', 'yes');
        }, HttpMethod::OPTIONS);
        $this->klein_app->middleware(function (): void {
            echo 'write|';
        }, ['POST', HttpMethod::PUT]);
        $this->klein_app->respond(['GET', 'POST', 'PUT'], '/r', function (): void {
            echo 'route';
        });

        $this->assertSame('OPTIONS', $route->method);
        $this->assertDispatch('route', 200, '/r');
        $this->assertNull($this->klein_app->response()->headers()->get('X-Preflight'));
        $this->assertDispatch('write|route', 200, '/r', 'POST');
        $this->assertDispatch('write|route', 200, '/r', 'PUT');
        $this->assertDispatch('', 200, '/r', 'OPTIONS');
        $this->assertSame('yes', $this->klein_app->response()->headers()->get('X-Preflight'));
    }

    /**
     * Inside with(), the middleware belongs to the namespace.
     *
     * @throws Throwable
     */
    public function testMiddlewareInsideANamespace(): void
    {
        $this->klein_app->with('/admin', function (Klein $klein): void {
            $klein->middleware(function (): void {
                echo 'guard|';
            });
            $klein->respond('GET', '/users', function (): void {
                echo 'users';
            });
        });
        $this->klein_app->respond('GET', '/home', function (): void {
            echo 'home';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('guard|users', 200, '/admin/users');
        $this->assertDispatch('guard|404', 404, '/admin');
        $this->assertDispatch('home', 200, '/home');
    }

    /**
     * Middleware keeps its place in the registration order.
     *
     * @throws Throwable
     */
    public function testMiddlewareRunsInRegistrationOrder(): void
    {
        $this->klein_app->middleware(function (): void {
            echo 'before|';
        });
        $this->klein_app->respond('GET', '/r', function (): void {
            echo 'route|';
        });
        $this->klein_app->middleware(function (): void {
            echo 'after';
        });

        $this->assertDispatch('before|route|after', 200, '/r');
    }
}
