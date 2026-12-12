<?php
/**
 * Velo - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/velo
 * @license         MIT
 */

namespace Matecat\Velo\Tests;

use Closure;
use Exception;
use InvalidArgumentException;
use Matecat\Velo\App;
use Matecat\Velo\DataCollection\DataCollection;
use Matecat\Velo\DataCollection\RouteCollection;
use Matecat\Velo\Exceptions\DispatchHaltedException;
use Matecat\Velo\Exceptions\DuplicateRouteNameException;
use Matecat\Velo\Exceptions\HttpExceptionInterface;
use Matecat\Velo\Exceptions\UnhandledException;
use Matecat\Velo\Router;
use Matecat\Velo\Request;
use Matecat\Velo\Response;
use Matecat\Velo\Routes\Route;
use Matecat\Velo\ServiceProvider;
use Matecat\Velo\Tests\Mocks\MockRequestFactory;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Throwable;
use TypeError;
use Matecat\Velo\Exceptions\LockedResponseException;
use RuntimeException;

/**
 * RouterTest
 */
class RouterTest extends \Matecat\Velo\Tests\AbstractVeloTestCase
{
    /**
     * Constants
     */

    const TEST_CALLBACK_MESSAGE = 'yay';


    /**
     * Helpers
     */

    protected function getTestCallable(string $message = self::TEST_CALLBACK_MESSAGE): Closure
    {
        return function () use ($message) {
            return $message;
        };
    }


    /**
     * Tests
     * @throws InvalidArgumentException
     */

    public function testConstructor(): void
    {
        $router = new Router();

        $this->assertInstanceOf(Router::class, $router);
    }

    public function testService(): void
    {
        $service = $this->router->service();

        $this->assertInstanceOf(ServiceProvider::class, $service);
    }

    public function testApp(): void
    {
        $app = $this->router->app();

        $this->assertInstanceOf(App::class, $app);
    }

    /**
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testRoutes(): void
    {
        $routes = $this->router->routes();

        $this->assertInstanceOf(RouteCollection::class, $routes);
    }

    public function testRequest(): void
    {
        $this->router->dispatch();

        $request = $this->router->request();

        $this->assertInstanceOf(Request::class, $request);
    }

    public function testResponse(): void
    {
        $this->router->dispatch();

        $response = $this->router->response();

        $this->assertInstanceOf(Response::class, $response);
    }

    /**
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testRespond(): void
    {
        $route = $this->router->respond(callback: $this->getTestCallable());

        $object_id = spl_object_hash($route);

        $this->assertInstanceOf(Route::class, $route);
        $this->assertTrue($this->router->routes()->exists($object_id));
        $this->assertSame($route, $this->router->routes()->get($object_id));
    }

    /**
     * respond() leaves the route collection alone; routes() adds the registered routes to it.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testRespondFillsTheRouteCollectionOnlyThroughRoutes(): void
    {
        $routes = new RouteCollection();
        $router = new Router(routes: $routes);
        $route = $router->respond('GET', '/users', $this->getTestCallable());

        $this->assertSame([], $routes->all());
        $this->assertSame([spl_object_hash($route) => $route], $router->routes()->all());
    }

    /**
     * A route registered after routes() was called is keyed like the others at the next call.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testRouteRegisteredAfterRoutesIsKeyedByItsHash(): void
    {
        $first = $this->router->respond('GET', '/a', $this->getTestCallable());
        $this->router->routes();
        $second = $this->router->respond('GET', '/b', $this->getTestCallable());

        $this->assertSame(
            [spl_object_hash($first) => $first, spl_object_hash($second) => $second],
            $this->router->routes()->all()
        );
    }

    /**
     * Injected routes, routes added through routes() and respond() routes keep the order they came in.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testRoutesKeepsTheRegistrationOrder(): void
    {
        $injected = new Route($this->getTestCallable(), '/injected');
        $routes = new RouteCollection();
        $routes->addRoute($injected);
        $router = new Router(routes: $routes);

        $a = $router->respond('GET', '/a', $this->getTestCallable());
        $added = new Route($this->getTestCallable(), '/added');
        $router->routes()->addRoute($added);
        $b = $router->respond('GET', '/b', $this->getTestCallable());

        $this->assertSame([$injected, $a, $added, $b], array_values($router->routes()->all()));
    }

    /**
     * Routes named as they are registered between routes() calls are keyed by name, and a later rename is keyed too.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testRoutesNamedBetweenRoutesCallsAreKeyedByName(): void
    {
        $a = $this->router->respond('GET', '/a/[i:id]', $this->getTestCallable())->setName('a');
        $this->router->routes();
        $b = $this->router->respond('GET', '/b/[i:id]', $this->getTestCallable())->setName('b');

        $this->assertSame(['a' => $a, 'b' => $b], $this->router->routes()->all());

        $a->setName('renamed');

        $this->assertSame(['renamed' => $a, 'b' => $b], $this->router->routes()->all());
        $this->assertSame('/a/7', $this->router->getPathFor('renamed', ['id' => '7']));
    }

    /**
     * A name registered again between routes() calls is reported by the next routes() call, and by
     * every later one until the name is changed.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testRoutesReportsANameRegisteredAgainBetweenRoutesCalls(): void
    {
        $this->router->respond('GET', '/a', $this->getTestCallable())->setName('a');
        $this->router->routes();
        $this->router->respond('GET', '/other', $this->getTestCallable())->setName('a');

        try {
            $this->router->routes();
            $this->fail('The first routes() call after the duplicate did not throw');
        } catch (DuplicateRouteNameException) {
        }

        $this->expectException(DuplicateRouteNameException::class);
        $this->router->getPathFor('a');
    }

    /**
     * getPathFor() finds a route by its name only: the object hash that keys an unnamed route is no name.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testGetPathForRefusesTheObjectHashOfAnUnnamedRoute(): void
    {
        $route = $this->router->respond('GET', '/unnamed', $this->getTestCallable());
        $hash = spl_object_hash($route);
        $this->assertSame($route, $this->router->routes()->get($hash));

        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('No such route with name: ' . $hash);
        $this->router->getPathFor($hash);
    }

    public function testWith(): void
    {
        // Test data
        $test_namespace = '/test/namespace';
        $passed_context = null;

        $this->router->with(
            $test_namespace,
            function ($context) use (&$passed_context) {
                $passed_context = $context;
            }
        );

        $this->assertInstanceOf(Router::class, $passed_context);
    }

    public function testWithStringCallable(): void
    {
        // Test data
        $test_namespace = '/test/namespace';

        $this->router->with(
            $test_namespace,
            'test_num_args_wrapper'
        );

        $this->expectOutputString('1');
    }

    /**
     * Weird PHPUnit bug is causing scope errors for the
     * isolated process tests, unless I run this also in an
     * isolated process
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    #[RunInSeparateProcess]
    public function testWithUsingFileInclude(): void
    {
        // Test data
        $test_namespace = '/test/namespace';
        $test_routes_include = static::getTestFilePath('/routes/random.php');

        // Test file include
        $this->assertEmpty($this->router->routes()->all());
        $this->router->with($test_namespace, $test_routes_include);

        $this->assertNotEmpty($this->router->routes()->all());

        $all_routes = array_values($this->router->routes()->all());
        $test_route = $all_routes[0];

        $this->assertInstanceOf(Route::class, $test_route);
        $this->assertSame(ltrim($test_namespace, '/') . '/?', $test_route->path);
    }

    /**
     * @throws LockedResponseException
     */
    public function testDispatch(): void
    {
        $request = new Request();
        $response = new Response();

        $this->router->dispatch($request, $response);

        $this->assertSame($request, $this->router->request());
        $this->assertSame($response, $this->router->response());
    }

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testGetPathFor(): void
    {
        // Test data
        $test_path = '/test';
        $test_name = 'Test Route Thing';

        $route = new Route($this->getTestCallable(), $test_path);
        $route->setName($test_name);

        $this->router->routes()->addRoute($route);

        // getPathFor() builds the name keys itself
        $returned_path = $this->router->getPathFor($test_name);

        $this->assertNotEmpty($returned_path);
        $this->assertSame($test_path, $returned_path);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOnErrorWithStringCallables(): void
    {
        $this->router->onError('test_num_args_wrapper');

        $this->router->respond(
            callback: function ($request, $response, $service) {
                throw new Exception('testing');
            }
        );

        $this->assertSame(
            '4',
            $this->dispatchAndReturnOutput()
        );
    }

    public function out(mixed $a, mixed $b, mixed $c, mixed $d): void
    {
        echo $b;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOnErrorWithBadCallables(): void
    {
        $this->router->onError('this_function_doesnt_exist');

        $this->router->respond(
            callback: function ($request, $response, $service) {
                throw new Exception('testing');
            }
        );

        $this->assertEmpty($this->router->service()->flashes());

        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput()
        );

        $this->assertNotEmpty($this->router->service()->flashes());

        // Clean up
        session_destroy();
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testOnHttpError(): void
    {
        // Create expected arguments
        $num_of_args = 0;
        $expected_arguments = [
            'code' => null,
            'router' => null,
            'matched' => null,
            'methods_matched' => null,
        ];

        $this->router->onHttpError(
            new Route(
                function (
                    Request $request,
                    Response $response,
                    ServiceProvider $serviceProvider,
                    App $app,
                    Router $router,
                    DataCollection $matched,
                    array $methods_matched
                ) use (
                    &$num_of_args,
                    &$expected_arguments
                ) {
                    // Keep track of our arguments
                    $num_of_args = func_num_args();
                    $expected_arguments['code'] = $response->code();
                    $expected_arguments['router'] = $router;
                    $expected_arguments['matched'] = $matched;
                    $expected_arguments['methods_matched'] = $methods_matched;
                    $router->response()->body($expected_arguments['code'] . ' error');
                }
            )
        );

        $this->router->dispatch(null, null, false);

        $this->assertSame(
            '404 error',
            $this->router->response()->body()
        );

        $this->assertEquals(7, $num_of_args);
        $this->assertEquals(4, count($expected_arguments));

        $this->assertTrue(is_int($expected_arguments['code']));
        $this->assertInstanceOf(Router::class, $expected_arguments['router']);
        $this->assertInstanceOf(RouteCollection::class, $expected_arguments['matched']);
        $this->assertTrue(is_array($expected_arguments['methods_matched']));

        $this->assertSame($expected_arguments['router'], $this->router);
    }

    /**
     * @throws LockedResponseException
     */
    public function testOnHttpErrorWithRouteDefined(): void
    {
        // Create expected arguments
        $num_of_args = 0;
        $expected_arguments = [
            'code' => null,
            'router' => null,
            'matched' => null,
            'methods_matched' => null,
            'exception' => null,
        ];

        $this->router->onHttpError(
            function ($code, $router, $matched, $methods_matched, $exception) use (&$num_of_args, &$expected_arguments) {
                // Keep track of our arguments
                $num_of_args = func_num_args();
                $expected_arguments['code'] = $code;
                $expected_arguments['router'] = $router;
                $expected_arguments['matched'] = $matched;
                $expected_arguments['methods_matched'] = $methods_matched;
                $expected_arguments['exception'] = $exception;

                $router->response()->body($code . ' error');
            }
        );

        $this->router->dispatch(null, null, false);

        $this->assertSame(
            '404 error',
            $this->router->response()->body()
        );

        $this->assertSame(count($expected_arguments), $num_of_args);

        $this->assertTrue(is_int($expected_arguments['code']));
        $this->assertInstanceOf(Router::class, $expected_arguments['router']);
        $this->assertInstanceOf(RouteCollection::class, $expected_arguments['matched']);
        $this->assertTrue(is_array($expected_arguments['methods_matched']));
        $this->assertInstanceOf(HttpExceptionInterface::class, $expected_arguments['exception']);

        $this->assertSame($expected_arguments['router'], $this->router);
    }

    public function testOnHttpErrorWithStringCallables(): void
    {
        $this->router->onHttpError('test_num_args_wrapper');

        $this->assertSame(
            '5',
            $this->dispatchAndReturnOutput()
        );
    }

    public function testOnHttpErrorWithBadCallables(): void
    {
        $this->router->onError('this_function_doesnt_exist');

        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput()
        );
    }

    /**
     * @throws LockedResponseException
     */
    public function testAfterDispatch(): void
    {
        $this->router->afterDispatch(
            function ($router) {
                $router->response()->body('after callbacks!');
            }
        );

        $this->router->dispatch(null, null, false);

        $this->assertSame(
            'after callbacks!',
            $this->router->response()->body()
        );
    }

    /**
     * @throws LockedResponseException
     */
    public function testAfterDispatchWithMultipleCallbacks(): void
    {
        $this->router->afterDispatch(
            function (Router $router) {
                $router->response()->body('after callbacks!');
            }
        );

        $this->router->afterDispatch(
            function ($router) {
                $router->response()->body('whatever');
            }
        );

        $this->router->dispatch(null, null, false);

        $this->assertSame(
            'whatever',
            $this->router->response()->body()
        );
    }

    /**
     * @throws LockedResponseException
     */
    public function testAfterDispatchWithStringCallables(): void
    {
        $this->router->afterDispatch('test_response_edit_wrapper');

        $this->router->dispatch(null, null, false);

        $this->assertSame(
            'after callbacks!',
            $this->router->response()->body()
        );
    }

    /**
     * @throws Throwable
     */
    public function testAfterDispatchWithBadCallables(): void
    {
        $this->expectException(TypeError::class);
        $this->router->afterDispatch('this_function_doesnt_exist'); // @phpstan-ignore argument.type
        $this->router->dispatch();
    }

    /**
     * @throws LockedResponseException
     */
    public function testAfterDispatchWithCallableThatThrowsException(): void
    {
        $this->expectException(UnhandledException::class);
        $this->router->afterDispatch(
            function ($router) {
                throw new Exception('testing');
            }
        );

        $this->router->dispatch();

        $this->assertSame(
            500,
            $this->router->response()->code()
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAfterDispatchOutputFollowsTheRouteOutput(): void
    {
        $this->router->respond(callback: function (): void {
            echo 'route;';
        });
        $this->router->afterDispatch(function (): void {
            echo 'after;';
        });

        $this->expectOutputString('route;after;');
        $this->router->dispatch();
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAfterDispatchOutputIsReturnedWithTheRouteOutput(): void
    {
        $this->router->respond(callback: function (): void {
            echo 'route;';
        });
        $this->router->afterDispatch(function (): void {
            echo 'after;';
        });

        $this->expectOutputString('');
        $output = $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('route;after;', $output);
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testDispatchKeepsTheResultOfAnOutputHandlerTheRouteLeftOpen(): void
    {
        $this->router->respond(callback: function (): void {
            ob_start(static fn(string $buffer): string => strtoupper($buffer));
            echo 'hello';
        });

        $this->expectOutputString('HELLO');
        $this->router->dispatch();
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testErrorsWithNoCallbacks(): void
    {
        $this->expectException(UnhandledException::class);
        $this->router->respond(
            callback: function ($request, $response, $service) {
                throw new Exception('testing');
            }
        );

        $this->router->dispatch();

        $this->assertSame(
            500,
            $this->router->response()->code()
        );
    }

    public function testSkipThis(): void
    {
        try {
            $this->router->skipThis();
        } catch (Exception $e) {
            $this->assertInstanceOf(DispatchHaltedException::class, $e);
            $this->assertSame(DispatchHaltedException::SKIP_THIS, $e->getCode());
        }
    }

    public function testSkipRemaining(): void
    {
        try {
            $this->router->skipRemaining();
        } catch (Exception $e) {
            $this->assertInstanceOf(DispatchHaltedException::class, $e);
            $this->assertSame(DispatchHaltedException::SKIP_REMAINING, $e->getCode());
        }
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testAbort(): void
    {
        $test_code = 503;

        $this->router->respond(
            callback: function ($a, $b, $c, $d, Router $router) use ($test_code) {
                $router->abort($test_code);
            }
        );

        $this->router->dispatch();

        $this->assertSame($test_code, $this->router->response()->code());
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * An HTTP error does not lock the response by itself: until it is sent, it stays open.
     *
     * @throws Throwable
     */
    public function testHttpErrorLeavesTheResponseUnlocked(): void
    {
        $this->router->onHttpError(function (): void {
        });

        $this->router->dispatch(MockRequestFactory::create('/missing'), null, false);

        $this->assertSame(404, $this->router->response()->code());
        $this->assertFalse($this->router->response()->isLocked());
    }

    /**
     * A lock set by an HTTP error handler stays: redirect() locks the response, and dispatch
     * no longer unlocks it afterwards.
     *
     * @throws Throwable
     */
    public function testHttpErrorHandlerLockStays(): void
    {
        $this->router->onHttpError(function (int $code, Router $router): void {
            $router->response()->redirect('/login');
        });

        $this->router->dispatch(MockRequestFactory::create('/missing'), null, false);

        $this->assertSame(302, $this->router->response()->code());
        $this->assertSame('/login', $this->router->response()->headers()->get('Location'));
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOptions(): void
    {
        $route = $this->router->options('*', $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('OPTIONS', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHead(): void
    {
        $route = $this->router->head(callback: $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('HEAD', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testGet(): void
    {
        $route = $this->router->get(callback: $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('GET', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPost(): void
    {
        $route = $this->router->post(callback: $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('POST', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPut(): void
    {
        $route = $this->router->put(callback: $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('PUT', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testDelete(): void
    {
        $route = $this->router->delete(callback: $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('DELETE', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPatch(): void
    {
        $route = $this->router->patch(callback: $this->getTestCallable());

        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame('PATCH', $route->method);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPRespondWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->respond();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPatchWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->patch();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOptionsWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->options();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHeadWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->head();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testGetWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->get();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPostWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->post();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPutWithNullCallable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->put();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testDeleteWithNullCallable(): void
    {
        // DELETE
        $this->expectException(InvalidArgumentException::class);
        $this->router->delete();
    }

}
