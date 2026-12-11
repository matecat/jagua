<?php

declare(strict_types=1);

namespace Matecat\Tests\Klein;

use Klein\Klein;
use Klein\Request;
use Klein\Response;
use Matecat\Tests\Klein\Mocks\MockRequestFactory;
use Throwable;

/**
 * Dispatch runs one route per request: the first one, in registration order, whose path and
 * method match. Middleware runs on every request it matches, in registration order, before or
 * after that route. A route is middleware when its path is "*" (global or inside a namespace)
 * or negated ("!...").
 */
class FirstMatchDispatchTest extends AbstractKleinTestCase
{
    /**
     * @throws Throwable
     */
    public function testTheFirstMatchingRouteWins(): void
    {
        $this->klein_app->respond('GET', '/users/[:name]', function (): void {
            echo 'profile';
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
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
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->klein_app->respond('GET', '/users/[:name]', function (): void {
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
        $this->klein_app->respond('GET', '/r', function (): void {
            echo 'first';
        });
        $this->klein_app->respond('GET', '/r', function (): void {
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
        $this->klein_app->respond('GET', '/user/[:key]', function (Request $request): void {
            echo 'uid:' . $request->param('key');
        });
        $this->klein_app->respond('PUT', '/user/metadata', function (): void {
            echo 'metadata-saved';
        });
        $this->klein_app->respond('PUT', '/user/[:key]', function (): void {
            echo 'never';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('uid:metadata', 200, '/user/metadata');
        $this->assertDispatch('metadata-saved', 200, '/user/metadata', 'PUT');
        $this->assertDispatch('405', 405, '/user/metadata', 'POST');
        $this->assertSame('GET, PUT', $this->klein_app->response()->headers()->get('Allow'));
        $this->assertDispatch('', 200, '/user/metadata', 'OPTIONS');
        $this->assertSame('GET, PUT', $this->klein_app->response()->headers()->get('Allow'));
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
        $this->klein_app->respond('GET', '/a/[i:x]', function (): void {
            echo 'plain';
        });
        $this->klein_app->respond('GET', '@^/a/(?P<x>[0-9]+)$', function (): void {
            echo 'regex';
        });
        $this->klein_app->respond('GET', '@^/b/(?P<x>[0-9]+)$', function (): void {
            echo 'regex';
        });
        $this->klein_app->respond('GET', '/b/[i:x]', function (): void {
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
        $this->klein_app->respond('GET', '/api/[*:rest]', function (): void {
            echo 'guard|';
        });
        $this->klein_app->respond('GET', '/api/v1/users', function (): void {
            echo 'users';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('guard|', 200, '/api/v1/users');
        $this->assertDispatch('404', 404, '/other');
    }

    /**
     * Middleware keeps its place in the registration order: one registered after the routes
     * runs after the route that answered.
     *
     * @throws Throwable
     */
    public function testMiddlewareRunsAroundTheFirstMatchingRoute(): void
    {
        $this->klein_app->respond(null, '*', function (): void {
            echo 'before|';
        });
        $this->klein_app->respond('GET', '/users/[:name]', function (): void {
            echo 'profile|';
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form|';
        });
        $this->klein_app->respond(null, '*', function (): void {
            echo 'after';
        });

        $this->assertDispatch('before|profile|after', 200, '/users/new');
    }

    /**
     * @throws Throwable
     */
    public function testMiddlewareWithAMethodRunsOnlyForThatMethod(): void
    {
        $this->klein_app->respond('POST', '*', function (): void {
            echo 'post-only|';
        });
        $this->klein_app->respond(['GET', 'POST'], '/r', function (): void {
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
        $this->klein_app->respond(null, '*', function (): void {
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
        $this->klein_app->with('/api', function (Klein $klein): void {
            $klein->respond(null, '*', function (): void {
                echo 'api|';
            });
            $klein->respond('GET', '/users', function (): void {
                echo 'users';
            });
        });
        $this->klein_app->respond('GET', '/home', function (): void {
            echo 'home';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('api|users', 200, '/api/users');
        $this->assertDispatch('home', 200, '/home');
        $this->assertDispatch('api|404', 404, '/api/nothing');
    }

    /**
     * A negated route is middleware: it runs with the first matching route, and it counts as a
     * match, so a URI that only a negated route matches answers 200.
     *
     * @throws Throwable
     */
    public function testANegatedRouteIsMiddleware(): void
    {
        $this->klein_app->respond('GET', '!/admin', function (): void {
            echo 'not-admin|';
        });
        $this->klein_app->respond('GET', '!@^/admin', function (): void {
            echo 'not-admin-regex|';
        });
        $this->klein_app->respond('GET', '/home', function (): void {
            echo 'home';
        });
        $this->klein_app->respond('GET', '/admin', function (): void {
            echo 'admin';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('not-admin|not-admin-regex|home', 200, '/home');
        $this->assertDispatch('admin', 200, '/admin');
        $this->assertDispatch('not-admin|not-admin-regex|', 200, '/other');
    }

    /**
     * @throws Throwable
     */
    public function testSkipThisHandsTheRequestToTheNextMatchingRoute(): void
    {
        $this->klein_app->respond('GET', '/x', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'first|';
            $klein->skipThis();
        });
        $this->klein_app->respond('GET', '/[:any]', function (): void {
            echo 'second|';
        });
        $this->klein_app->respond('GET', '/[:other]', function (): void {
            echo 'third|';
        });

        $this->assertDispatch('first|second|', 200, '/x');
    }

    /**
     * @throws Throwable
     */
    public function testSkipThisInTheOnlyMatchingRouteAnswers404(): void
    {
        $this->klein_app->respond('GET', '/x', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'first|';
            $klein->skipThis();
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
        $this->klein_app->respond(null, '*', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'mw|';
            $klein->skipThis();
        });
        $this->klein_app->respond('GET', '/x', function (): void {
            echo 'route';
        });

        $this->assertDispatch('mw|route', 200, '/x');
    }

    /**
     * skipNext() counts the next routes whose path matches, in registration order. From
     * middleware it skips the first matching route, and the one after it becomes the first match.
     *
     * @throws Throwable
     */
    public function testSkipNextFromMiddlewareSkipsTheFirstMatchingRoute(): void
    {
        $this->klein_app->respond(null, '*', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'mw|';
            $klein->skipNext();
        });
        $this->klein_app->respond('GET', '/x', function (): void {
            echo 'first|';
        });
        $this->klein_app->respond('GET', '/[:any]', function (): void {
            echo 'second|';
        });

        $this->assertDispatch('mw|second|', 200, '/x');
    }

    /**
     * skipNext() counts a route that would not have run: here the skip is used on the second
     * route, so the middleware registered after it still runs.
     *
     * @throws Throwable
     */
    public function testSkipNextFromTheRouteCountsALaterRouteThatWouldNotRun(): void
    {
        $this->klein_app->respond('GET', '/x', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'first|';
            $klein->skipNext();
        });
        $this->klein_app->respond('GET', '/[:any]', function (): void {
            echo 'second|';
        });
        $this->klein_app->respond(null, '*', function (): void {
            echo 'after';
        });

        $this->assertDispatch('first|after', 200, '/x');
    }

    /**
     * Only the route that runs sets its named params on the request.
     *
     * @throws Throwable
     */
    public function testARouteThatDoesNotRunSetsNoParams(): void
    {
        $this->klein_app->respond('GET', '/a/[:x]', function (Request $request): void {
            echo 'x=' . $request->param('x') . ' y=' . var_export($request->param('y'), true);
        });
        $this->klein_app->respond('GET', '/a/[:y]', function (): void {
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
        $this->klein_app->respond('GET', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'get');
        });
        $this->klein_app->respond('HEAD', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'head');
        });

        $this->assertDispatch('', 200, '/x', 'HEAD');
        $this->assertSame('get', $this->klein_app->response()->headers()->get('X-Which'));
    }

    /**
     * Registered first, the HEAD route answers HEAD and the GET route still answers GET.
     *
     * @throws Throwable
     */
    public function testAHeadRouteRegisteredFirstAnswersHead(): void
    {
        $this->klein_app->respond('HEAD', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'head');
        });
        $this->klein_app->respond('GET', '/x', function ($rq, Response $response): void {
            $response->header('X-Which', 'get');
        });

        $this->assertDispatch('', 200, '/x', 'HEAD');
        $this->assertSame('head', $this->klein_app->response()->headers()->get('X-Which'));
        $this->assertDispatch('', 200, '/x', 'GET');
        $this->assertSame('get', $this->klein_app->response()->headers()->get('X-Which'));
    }

    /**
     * skipThis() in the last plain route still lets the middleware registered after it run.
     *
     * @throws Throwable
     */
    public function testSkipThisInTheLastRouteStillRunsTheLaterMiddleware(): void
    {
        $this->klein_app->respond('GET', '/x', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'first|';
            $klein->skipThis();
        });
        $this->klein_app->respond(null, '*', function (): void {
            echo 'after';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('first|after404', 404, '/x');
    }

    /**
     * skipNext() from middleware can skip the only plain route, which leaves a 404.
     *
     * @throws Throwable
     */
    public function testSkipNextFromMiddlewareCanSkipTheOnlyRoute(): void
    {
        $this->klein_app->respond(null, '*', function ($rq, $rs, $service, $app, Klein $klein): void {
            echo 'mw|';
            $klein->skipNext();
        });
        $this->klein_app->respond('GET', '/x', function (): void {
            echo 'route';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('mw|404', 404, '/x');
    }
}
