<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Throwable;

/**
 * Dispatch runs one route per request: the first one, in registration order, whose path and
 * method match. Middleware runs on every request it matches, before that route, wherever it is
 * registered; among middleware, the registration order holds. A route is middleware when its
 * path is "*" (global or inside a namespace) or negated ("!...").
 */
class FirstMatchDispatchTest extends AbstractJaguaTestCase
{
    /**
     * @throws Throwable
     */
    public function testTheFirstMatchingRouteWins(): void
    {
        $this->router->respond('GET', '/users/[:name]', function (): void {
            echo 'profile';
        });
        $this->router->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('profile', 200, '/users/new');
        $this->assertDispatch('profile', 200, '/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testTheStaticRouteWinsWhenItIsRegisteredFirst(): void
    {
        $this->router->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->router->respond('GET', '/users/[:name]', function (): void {
            echo 'profile';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('new-form', 200, '/users/new');
        $this->assertDispatch('profile', 200, '/users/alice');
    }

    /**
     * @throws Throwable
     */
    public function testTwoRoutesWithTheSamePathRunOnlyTheFirst(): void
    {
        $this->router->respond('GET', '/r', function (): void {
            echo 'first';
        });
        $this->router->respond('GET', '/r', function (): void {
            echo 'second';
        });

        $this->assertDispatch('first', 200, '/r');
    }

    /**
     * A route with another method is not the first match. Where no route accepts the method,
     * Allow lists the methods of every route whose path matches.
     *
     * @throws Throwable
     */
    public function testTheFirstRouteThatAcceptsTheMethodWins(): void
    {
        $this->router->respond('GET', '/user/[:key]', function (Request $request): void {
            echo 'uid:' . $request->param('key');
        });
        $this->router->respond('PUT', '/user/metadata', function (): void {
            echo 'metadata-saved';
        });
        $this->router->respond('PUT', '/user/[:key]', function (): void {
            echo 'never';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('uid:metadata', 200, '/user/metadata');
        $this->assertDispatch('metadata-saved', 200, '/user/metadata', 'PUT');
        $this->assertDispatch('405', 405, '/user/metadata', 'POST');
        $this->assertSame('GET, PUT', $this->router->response()->headers()->get('Allow'));
        $this->assertDispatch('', 200, '/user/metadata', 'OPTIONS');
        $this->assertSame('GET, PUT', $this->router->response()->headers()->get('Allow'));
        $this->assertDispatch('uid:abc-def', 200, '/user/abc-def');
        $this->assertDispatch('', 200, '/user/metadata', 'HEAD');
    }

    /**
     * A custom regex route ("@...") is a route like the others: it wins only when it is the first match.
     *
     * @throws Throwable
     */
    public function testACustomRegexRouteCompetesWithTheOtherRoutes(): void
    {
        $this->router->respond('GET', '/a/[i:x]', function (): void {
            echo 'plain';
        });
        $this->router->respond('GET', '@^/a/(?P<x>[0-9]+)$', function (): void {
            echo 'regex';
        });
        $this->router->respond('GET', '@^/b/(?P<x>[0-9]+)$', function (): void {
            echo 'regex';
        });
        $this->router->respond('GET', '/b/[i:x]', function (): void {
            echo 'plain';
        });

        $this->assertDispatch('plain', 200, '/a/5');
        $this->assertDispatch('regex', 200, '/b/5');
    }

    /**
     * A guard written as a route hides the deeper routes registered after it. Write it as
     * middleware instead: see testNamespacedMiddlewareRunsOnlyInsideItsNamespace().
     *
     * @throws Throwable
     */
    public function testAGuardWrittenAsARouteHidesTheLaterRoutes(): void
    {
        $this->router->respond('GET', '/api/[*:rest]', function (): void {
            echo 'guard|';
        });
        $this->router->respond('GET', '/api/v1/users', function (): void {
            echo 'users';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('guard|', 200, '/api/v1/users');
        $this->assertDispatch('404', 404, '/other');
    }

    /**
     * Middleware runs before the route that answers, even when it is registered after the routes.
     *
     * @throws Throwable
     */
    public function testMiddlewareRunsBeforeTheFirstMatchingRoute(): void
    {
        $this->router->respond(null, '*', function (): void {
            echo 'first-mw|';
        });
        $this->router->respond('GET', '/users/[:name]', function (): void {
            echo 'profile|';
        });
        $this->router->respond('GET', '/users/new', function (): void {
            echo 'new-form|';
        });
        $this->router->respond(null, '*', function (): void {
            echo 'second-mw|';
        });

        $this->assertDispatch('first-mw|second-mw|profile|', 200, '/users/new');
    }

    /**
     * @throws Throwable
     */
    public function testMiddlewareWithAMethodRunsOnlyForThatMethod(): void
    {
        $this->router->respond('POST', '*', function (): void {
            echo 'post-only|';
        });
        $this->router->respond(['GET', 'POST'], '/r', function (): void {
            echo 'route';
        });

        $this->assertDispatch('route', 200, '/r');
        $this->assertDispatch('post-only|route', 200, '/r', 'POST');
    }

    /**
     * Middleware with path "*" alone is no match: the request answers 404, after the middleware ran.
     *
     * @throws Throwable
     */
    public function testMiddlewareAloneAnswers404(): void
    {
        $this->router->respond(null, '*', function (): void {
            echo 'mw|';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('mw|404', 404, '/nothing');
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedMiddlewareRunsOnlyInsideItsNamespace(): void
    {
        $this->router->with('/api', function (Router $router): void {
            $router->respond(null, '*', function (): void {
                echo 'api|';
            });
            $router->respond('GET', '/users', function (): void {
                echo 'users';
            });
        });
        $this->router->respond('GET', '/home', function (): void {
            echo 'home';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('api|users', 200, '/api/users');
        $this->assertDispatch('home', 200, '/home');
        $this->assertDispatch('api|404', 404, '/api/nothing');
    }

    /**
     * A namespaced "*" registered after a route of its namespace still runs before that route.
     *
     * @throws Throwable
     */
    public function testNamespacedMiddlewareRegisteredLastRunsBeforeTheRoute(): void
    {
        $this->router->with('/api', function (Router $router): void {
            $router->respond('GET', '/users', function (): void {
                echo 'users';
            });
            $router->respond(null, '*', function (): void {
                echo 'api|';
            });
        });

        $this->assertDispatch('api|users', 200, '/api/users');
    }

    /**
     * skipRemaining() in a middleware registered after the route stops the route: the middleware
     * ran first, so no route answers and the request gives 404.
     *
     * @throws Throwable
     */
    public function testSkipRemainingInMiddlewareRegisteredLastStopsTheRoute(): void
    {
        $this->router->respond('GET', '/x', function (): void {
            echo 'route|';
        });
        $this->router->respond(null, '*', function ($rq, $rs, $service, $app, Router $router): void {
            echo 'mw|';
            $router->skipRemaining();
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('mw|404', 404, '/x');
    }

    /**
     * A negated route is middleware: it runs with the first matching route, but it does not answer
     * the request, so a URI that only a negated route matches answers 404, as with a "*" route.
     *
     * @throws Throwable
     */
    public function testANegatedRouteIsMiddleware(): void
    {
        $this->router->respond('GET', '!/admin', function (): void {
            echo 'not-admin|';
        });
        $this->router->respond('GET', '!@^/admin', function (): void {
            echo 'not-admin-regex|';
        });
        $this->router->respond('GET', '/home', function (): void {
            echo 'home';
        });
        $this->router->respond('GET', '/admin', function (): void {
            echo 'admin';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('not-admin|not-admin-regex|home', 200, '/home');
        $this->assertDispatch('admin', 200, '/admin');
        $this->assertDispatch('not-admin|not-admin-regex|404', 404, '/other');
    }

    /**
     * @throws Throwable
     */
    public function testSkipThisHandsTheRequestToTheNextMatchingRoute(): void
    {
        $this->router->respond('GET', '/x', function ($rq, $rs, $service, $app, Router $router): void {
            echo 'first|';
            $router->skipThis();
        });
        $this->router->respond('GET', '/[:any]', function (): void {
            echo 'second|';
        });
        $this->router->respond('GET', '/[:other]', function (): void {
            echo 'third|';
        });

        $this->assertDispatch('first|second|', 200, '/x');
    }

    /**
     * @throws Throwable
     */
    public function testSkipThisInTheOnlyMatchingRouteAnswers404(): void
    {
        $this->router->respond('GET', '/x', function ($rq, $rs, $service, $app, Router $router): void {
            echo 'first|';
            $router->skipThis();
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('first|404', 404, '/x');
    }

    /**
     * skipThis() in middleware does not use up the one route of the request.
     *
     * @throws Throwable
     */
    public function testSkipThisInMiddlewareLeavesTheRouteToRun(): void
    {
        $this->router->respond(null, '*', function ($rq, $rs, $service, $app, Router $router): void {
            echo 'mw|';
            $router->skipThis();
        });
        $this->router->respond('GET', '/x', function (): void {
            echo 'route';
        });

        $this->assertDispatch('mw|route', 200, '/x');
    }

    /**
     * Only the route that runs sets its named params on the request.
     *
     * @throws Throwable
     */
    public function testARouteThatDoesNotRunSetsNoParams(): void
    {
        $this->router->respond('GET', '/a/[:x]', function (Request $request): void {
            echo 'x=' . $request->param('x') . ' y=' . var_export($request->param('y'), true);
        });
        $this->router->respond('GET', '/a/[:y]', function (): void {
            echo 'never';
        });

        $this->assertDispatch('x=1 y=NULL', 200, '/a/1');
    }

    /**
     * A GET route answers HEAD too, so a HEAD route registered after it for the same path does not run.
     *
     * @throws Throwable
     */
    public function testAGetRouteAnswersHeadBeforeALaterHeadRoute(): void
    {
        $this->router->respond('GET', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'get');
        });
        $this->router->respond('HEAD', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'head');
        });

        $this->assertDispatch('', 200, '/x', 'HEAD');
        $this->assertSame('get', $this->router->response()->headers()->get('X-Which'));
    }

    /**
     * Registered first, the HEAD route answers HEAD and the GET route still answers GET.
     *
     * @throws Throwable
     */
    public function testAHeadRouteRegisteredFirstAnswersHead(): void
    {
        $this->router->respond('HEAD', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'head');
        });
        $this->router->respond('GET', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'get');
        });

        $this->assertDispatch('', 200, '/x', 'HEAD');
        $this->assertSame('head', $this->router->response()->headers()->get('X-Which'));
        $this->assertDispatch('', 200, '/x', 'GET');
        $this->assertSame('get', $this->router->response()->headers()->get('X-Which'));
    }

    /**
     * skipThis() in the only plain route gives 404; the middleware, registered after the route,
     * ran before it.
     *
     * @throws Throwable
     */
    public function testSkipThisInTheOnlyRouteGives404AfterTheMiddleware(): void
    {
        $this->router->respond('GET', '/x', function ($rq, $rs, $service, $app, Router $router): void {
            echo 'first|';
            $router->skipThis();
        });
        $this->router->respond(null, '*', function (): void {
            echo 'mw|';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('mw|first|404', 404, '/x');
    }
    /**
     * A declared "/*" is a plain path, as in klein.php: it matches only the URI "/*", and never
     * takes the place of a later route.
     *
     * @throws Throwable
     */
    public function testADeclaredSlashStarRouteMatchesOnlyItsOwnPath(): void
    {
        $this->router->respond('GET', '/*', function (): void {
            echo 'slash-star';
        });
        $this->router->respond('GET', '/health', function (): void {
            echo 'health';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('health', 200, '/health');
        $this->assertDispatch('slash-star', 200, '/*');
        $this->assertDispatch('404', 404, '/other');
    }
}
