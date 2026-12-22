<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/jagua
 * @license         MIT
 */

namespace Matecat\Jagua\Tests;

use Closure;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\App;
use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Exceptions\DispatchHaltedException;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\ServiceProvider;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Throwable;
use TypeError;
use Matecat\Jagua\Exceptions\LockedResponseException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Exceptions\InvalidRouteOrdinalException;
use Matecat\Jagua\Tests\Mocks\UserController;

/**
 * RouterTest
 */
class RouterTest extends \Matecat\Jagua\Tests\AbstractJaguaTestCase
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
     * @throws Throwable
     */
    public function testRespond(): void
    {
        $this->router->respond(callback: $this->getTestCallable());
        $route = $this->lastRoute();

        $object_id = spl_object_hash($route);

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
        $router->respond('GET', '/users', $this->getTestCallable());

        $this->assertCount(0, $routes);
        $router->routes();
        $paths = array_map(fn(Route $route) => $route->originalPath, array_values($routes->all()));
        $this->assertSame(['/users'], $paths);
    }

    /**
     * A route registered after routes() was called is keyed like the others at the next call.
     *
     * @throws Throwable
     */
    public function testRouteRegisteredAfterRoutesIsKeyedByItsHash(): void
    {
        $this->router->respond('GET', '/a', $this->getTestCallable());
        // lastRoute() calls routes(): /b is registered after it
        $first = $this->lastRoute();
        $this->router->respond('GET', '/b', $this->getTestCallable());
        $second = $this->lastRoute();

        $this->assertSame(
            [spl_object_hash($first) => $first, spl_object_hash($second) => $second],
            $this->router->routes()->all()
        );
    }

    /**
     * Injected routes, routes added through routes() and respond() routes keep the order they came in.
     *
     * @throws Throwable
     */
    public function testRoutesKeepsTheRegistrationOrder(): void
    {
        $injected = new Route($this->getTestCallable(), '/injected');
        $routes = new RouteCollection();
        $routes->addRoute($injected);
        $router = new Router(routes: $routes);

        $router->respond('GET', '/a', $this->getTestCallable());
        $a = $this->lastRoute($router);
        $added = new Route($this->getTestCallable(), '/added');
        $router->routes()->addRoute($added);
        $router->respond('GET', '/b', $this->getTestCallable());
        $b = $this->lastRoute($router);

        $this->assertSame([$injected, $a, $added, $b], array_values($router->routes()->all()));
    }

    /**
     * Routes named as they are registered between routes() calls are keyed by name.
     *
     * @throws Throwable
     */
    public function testRoutesNamedBetweenRoutesCallsAreKeyedByName(): void
    {
        $this->router->respond('GET', '/a/[i:id]', $this->getTestCallable(), name: 'a');
        // lastRoute() calls routes(): /b is registered after it
        $a = $this->lastRoute();
        $this->router->respond('GET', '/b/[i:id]', $this->getTestCallable(), name: 'b');
        $b = $this->lastRoute();

        $this->assertSame(['a' => $a, 'b' => $b], $this->router->routes()->all());
        $this->assertSame('/a/7', $this->router->getPathFor('a', ['id' => '7']));
    }

    /**
     * A named route registered after routes() built the name keys is found by its name.
     *
     * @throws Throwable
     */
    public function testRouteNamedAtRegistrationAfterTheNameKeysWereBuiltIsFound(): void
    {
        $this->router->respond('GET', '/a', $this->getTestCallable(), name: 'a');
        $this->router->routes();
        $this->router->respond('GET', '/users/[i:id]', $this->getTestCallable(), name: 'profile');

        $this->assertSame('/users/7', $this->router->getPathFor('profile', ['id' => '7']));
    }

    /**
     * A name registered again between routes() calls is reported by the next routes() call, and by
     * every later one.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testRoutesReportsANameRegisteredAgainBetweenRoutesCalls(): void
    {
        $this->router->respond('GET', '/a', $this->getTestCallable(), name: 'a');
        $this->router->routes();
        $this->router->respond('GET', '/other', $this->getTestCallable(), name: 'a');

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
     * @throws Throwable
     */
    public function testGetPathForRefusesTheObjectHashOfAnUnnamedRoute(): void
    {
        $this->router->respond('GET', '/unnamed', $this->getTestCallable());
        $route = $this->lastRoute();
        $hash = spl_object_hash($route);
        $this->assertSame($route, $this->router->routes()->get($hash));

        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('No such route with name: ' . $hash);
        $this->router->getPathFor($hash);
    }

    /**
     * @throws InvalidCallableException
     */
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

    /**
     * @throws InvalidCallableException
     */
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

        $route = new Route($this->getTestCallable(), $test_path, name: $test_name);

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

    /**
     * A function defined after onError() is still an error callback: onError() cannot tell it from a
     * redirect target, so error() decides when the error happens
     *
     * @throws InvalidArgumentException
     * @throws InvalidCallableException
     */
    public function testAnErrorCallbackDefinedAfterOnErrorRuns(): void
    {
        $this->assertFalse(function_exists('jagua_late_error_handler'));
        $this->router->onError('jagua_late_error_handler');
        require_once __DIR__ . '/../../../fixtures/late-error-handler.php';

        $this->router->respond(
            callback: function (): void {
                throw new Exception('testing');
            }
        );

        $this->assertSame('late:testing', $this->dispatchAndReturnOutput());
        $this->assertEmpty($this->router->service()->flashes());
    }

    /**
     * @throws Throwable
     */
    public function testANonPublicErrorCallbackDefinedAfterOnErrorThrows(): void
    {
        $this->assertFalse(class_exists('JaguaLateProtectedErrorRouter', false));
        $this->router->onError('JaguaLateProtectedErrorRouter::handler');
        require_once __DIR__ . '/../../../fixtures/late-protected-error-handler.php';

        $this->router->respond(
            callback: function (): void {
                throw new Exception('testing');
            }
        );

        try {
            $this->dispatchAndReturnOutput();
            $this->fail('dispatch() should throw');
        } catch (InvalidCallableException $e) {
            $this->assertSame(
                'Expected a callable. Got an uncallable error callback JaguaLateProtectedErrorRouter::handler'
                . ' (method not public)',
                $e->getMessage()
            );
        }
        // Not a redirect target: no flash, no redirect
        $this->assertEmpty($this->router->service()->flashes());
        $this->assertNull($this->router->response()->headers()->get('Location'));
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
        ];

        $this->router->onHttpError(
            new Route(
                function (
                    Request $request,
                    Response $response,
                    ServiceProvider $serviceProvider,
                    App $app,
                    Router $router
                ) use (
                    &$num_of_args,
                    &$expected_arguments
                ) {
                    // Keep track of our arguments
                    $num_of_args = func_num_args();
                    $expected_arguments['code'] = $response->code();
                    $expected_arguments['router'] = $router;
                    $router->response()->body($expected_arguments['code'] . ' error');
                }
            )
        );

        $this->router->dispatch(null, null, false);

        $this->assertSame(
            '404 error',
            $this->router->response()->body()
        );

        // A Route handler gets the route callback args, and no more
        $this->assertSame(5, $num_of_args);

        $this->assertTrue(is_int($expected_arguments['code']));
        $this->assertInstanceOf(Router::class, $expected_arguments['router']);

        $this->assertSame($expected_arguments['router'], $this->router);
    }

    /**
     * @throws LockedResponseException
     * @throws InvalidCallableException
     */
    public function testOnHttpErrorWithRouteDefined(): void
    {
        // Create expected arguments
        $num_of_args = 0;
        $expected_arguments = [
            'code' => null,
            'router' => null,
            'exception' => null,
        ];

        $this->router->onHttpError(
            function ($code, $router, $exception) use (&$num_of_args, &$expected_arguments) {
                // Keep track of our arguments
                $num_of_args = func_num_args();
                $expected_arguments['code'] = $code;
                $expected_arguments['router'] = $router;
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
        $this->assertInstanceOf(HttpExceptionInterface::class, $expected_arguments['exception']);

        $this->assertSame($expected_arguments['router'], $this->router);
    }

    /**
     * @throws InvalidCallableException
     */
    public function testOnHttpErrorWithStringCallables(): void
    {
        $this->router->onHttpError('test_num_args_wrapper');

        // A callable gets ($code, $router, $http_exception)
        $this->assertSame(
            '3',
            $this->dispatchAndReturnOutput()
        );
    }

    /**
     * @throws InvalidCallableException
     */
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
     * @throws InvalidCallableException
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
     * @throws InvalidCallableException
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
     * @throws InvalidCallableException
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
     * @throws InvalidCallableException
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
     * @throws Throwable
     */
    #[DataProvider('waysToRunTheRoutes')]
    public function testAnErrorTheHandlerDoesNotHandleLeavesTheRouter(string $method): void
    {
        $error = new RuntimeException('failed');
        $seen = [];
        $this->router->onError(function (Router $router, string $message, string $class, Throwable $e) use (&$seen) {
            $seen[] = $e;
        });
        $this->router->respond(callback: fn() => throw $error);

        try {
            $this->router->$method(MockRequestFactory::create('/'));
            $this->fail($method . '() did not throw');
        } catch (UnhandledException $e) {
            $this->assertSame($error, $e->getPrevious());
        }

        $this->assertSame([$error], $seen);
        $this->assertSame(500, $this->router->response()->code());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function waysToRunTheRoutes(): array
    {
        return ['dispatch()' => ['dispatch'], 'handle()' => ['handle']];
    }

    /**
     * @throws Throwable
     */
    public function testAnAfterDispatchErrorLeavesUnlessTheHandlerReturnsTrue(): void
    {
        $handled = true;
        $this->router->onError(function () use (&$handled): bool {
            return $handled;
        });
        $this->router->get('/', fn() => 'route');
        $this->router->afterDispatch(fn() => throw new RuntimeException('after failed'));

        $this->assertSame(500, $this->router->handle(MockRequestFactory::create('/'))->code());

        $handled = false;
        $this->expectException(UnhandledException::class);
        $this->expectExceptionMessage('after failed');
        $this->router->handle(MockRequestFactory::create('/'));
    }

    /**
     * json() sends the response at once: the client has the answer when the exception leaves
     *
     * @throws Throwable
     */
    public function testAnAnswerSentByAHandlerThatDoesNotReturnTrueStaysSent(): void
    {
        $this->router->onError(function (Router $router, string $message): void {
            $router->response()->code(503)->json(['error' => $message]);
        });
        $this->router->respond(callback: fn() => throw new RuntimeException('failed'));

        $this->expectOutputString('{"error":"failed"}');
        try {
            $this->router->dispatch(MockRequestFactory::create('/'));
            $this->fail('dispatch() did not throw');
        } catch (UnhandledException $e) {
            $this->assertSame('failed', $e->getMessage());
        }

        $this->assertSame(503, $this->router->response()->code());
        $this->assertTrue($this->router->response()->isSent());
    }

    /**
     * Registers an onError() handler that echoes the message, and an onHttpError() handler that throws.
     * @throws InvalidCallableException
     */
    private function registerAThrowingHttpErrorHandler(): void
    {
        $this->router->onError(function (Router $router, string $message): bool {
            echo 'onError: ' . $message;

            return true;
        });
        $this->router->onHttpError(function (int $code): void {
            throw new RuntimeException('handler failed on ' . $code);
        });
    }

    /**
     * An onHttpError() handler that throws hands the exception to the onError() handlers, as a route does.
     *
     * @throws Throwable
     */
    public function testAnHttpErrorHandlerThatThrowsGoesToTheErrorHandlers(): void
    {
        $this->registerAThrowingHttpErrorHandler();

        $output = $this->dispatchAndReturnOutput(MockRequestFactory::create('/missing'));

        $this->assertSame('onError: handler failed on 404', $output);
        $this->assertSame(500, $this->router->response()->code());
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * The dispatch goes on after the onError() handler: the after dispatch callbacks still run.
     *
     * @throws Throwable
     */
    public function testAfterAnHttpErrorHandlerThrowsTheAfterDispatchCallbacksRun(): void
    {
        $this->registerAThrowingHttpErrorHandler();
        $this->router->afterDispatch(function (): void {
            echo ';after';
        });

        $output = $this->dispatchAndReturnOutput(MockRequestFactory::create('/missing'));

        $this->assertSame('onError: handler failed on 404;after', $output);
    }

    /**
     * An onHttpError() handler that throws stops the handlers after it, as a route that throws stops the
     * routes after it. The stack runs the handler added last first.
     *
     * @throws Throwable
     */
    public function testAnHttpErrorHandlerThatThrowsStopsTheHandlersAfterIt(): void
    {
        $this->router->onHttpError(function (): void {
            echo 'next handler;';
        });
        $this->registerAThrowingHttpErrorHandler();

        $output = $this->dispatchAndReturnOutput(MockRequestFactory::create('/missing'));

        $this->assertSame('onError: handler failed on 404', $output);
    }

    /**
     * With no onError() handler, the exception of an onHttpError() handler leaves dispatch() as an
     * UnhandledException, with a 500 code and the dispatch buffers closed, as the exception of a route does.
     *
     * @throws Throwable
     */
    public function testAnHttpErrorHandlerThatThrowsWithNoErrorHandlerIsUnhandled(): void
    {
        $this->router->onHttpError(function (int $code): void {
            echo 'dropped';
            throw new RuntimeException('handler failed on ' . $code);
        });
        $bufferLevel = ob_get_level();

        $this->expectOutputString('');
        try {
            $this->router->dispatch(MockRequestFactory::create('/missing'), null, false);
            $this->fail('dispatch() did not throw');
        } catch (UnhandledException $e) {
            $this->assertSame('handler failed on 404', $e->getMessage());
            $this->assertInstanceOf(RuntimeException::class, $e->getPrevious());
            // The wrapper keeps the code of the exception it wraps: 500 is the response code only
            $this->assertSame(0, $e->getCode());
        }

        $this->assertSame(500, $this->router->response()->code());
        $this->assertSame($bufferLevel, ob_get_level());
    }

    /**
     * @throws Throwable
     */
    public function testOptions(): void
    {
        $this->router->options('*', $this->getTestCallable());
        $route = $this->lastRoute();

        $this->assertSame('OPTIONS', $route->method);
    }

    /**
     * @throws Throwable
     */
    public function testHead(): void
    {
        $this->router->head(callback: $this->getTestCallable());
        $route = $this->lastRoute();

        $this->assertSame('HEAD', $route->method);
    }

    /**
     * @throws Throwable
     */
    public function testGet(): void
    {
        $this->router->get(callback: $this->getTestCallable());
        $route = $this->lastRoute();

        $this->assertSame('GET', $route->method);
    }

    /**
     * @throws Throwable
     */
    public function testPost(): void
    {
        $this->router->post(callback: $this->getTestCallable());
        $route = $this->lastRoute();

        $this->assertSame('POST', $route->method);
    }

    /**
     * @throws Throwable
     */
    public function testPut(): void
    {
        $this->router->put(callback: $this->getTestCallable());
        $route = $this->lastRoute();

        $this->assertSame('PUT', $route->method);
    }

    /**
     * @throws Throwable
     */
    public function testDelete(): void
    {
        $this->router->delete(callback: $this->getTestCallable());
        $route = $this->lastRoute();

        $this->assertSame('DELETE', $route->method);
    }

    /**
     * @throws Throwable
     */
    public function testPatch(): void
    {
        $this->router->patch(callback: $this->getTestCallable());
        $route = $this->lastRoute();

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

    /**
     * A route that streams its response, with output before, between and after the pieces
     *
     * @throws InvalidArgumentException
     */
    private function respondWithAStream(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            echo 'echo;';
            $response->body('body;');
            $response->chunk('first;');
            echo 'between;';
            $response->chunk('second;');
        });
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testChunkUnderCaptureAndReturnReturnsEveryPieceInOrder(): void
    {
        $this->respondWithAStream();
        $level = ob_get_level();

        $this->expectOutputString('');
        $returned = $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_RETURN);

        // No stream: the pieces stayed in the buffers, so the caller gets them all, and nothing was sent
        $this->assertSame('echo;body;first;between;second;', $returned);
        $this->assertSame($level, ob_get_level());
        $this->assertTrue($this->router->response()->isChunked());
        $this->assertFalse($this->router->response()->isStreamingAllowed());
        $this->assertFalse($this->router->response()->isSent());
    }

    /**
     * The modes and the send_response values under which chunk() cannot stream, except
     * DISPATCH_CAPTURE_AND_RETURN and HEAD
     *
     * @return array<string, array{int, bool}>
     */
    public static function bodyCaptureProvider(): array
    {
        return [
            'replace, sent' => [Router::DISPATCH_CAPTURE_AND_REPLACE, true],
            'replace, not sent' => [Router::DISPATCH_CAPTURE_AND_REPLACE, false],
            'append, sent' => [Router::DISPATCH_CAPTURE_AND_APPEND, true],
            'append, not sent' => [Router::DISPATCH_CAPTURE_AND_APPEND, false],
            'no capture, not sent' => [Router::DISPATCH_NO_CAPTURE, false],
            'prepend, not sent' => [Router::DISPATCH_CAPTURE_AND_PREPEND, false],
        ];
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    #[DataProvider('bodyCaptureProvider')]
    public function testAChunkThatCannotStreamPutsEveryPieceInTheBody(int $capture, bool $send): void
    {
        $this->respondWithAStream();
        $level = ob_get_level();

        $this->expectOutputString($send ? 'echo;body;first;between;second;' : '');
        $this->router->dispatch(null, null, $send, $capture);

        $this->assertSame($level, ob_get_level());

        $this->assertSame($send, $this->router->response()->isSent());
        $this->assertSame('echo;body;first;between;second;', $this->router->response()->body());
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * An error handler that unlocks a chunked response writes its body after the pieces, as a stream would
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testChunkUnderCaptureAndReplaceKeepsTheBodyAnErrorHandlerWritesAfterThePieces(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            $response->chunk('piece;');
            throw new RuntimeException('failed');
        });
        $this->router->onError(function (Router $router): bool {
            $router->response()->unlock()->body('error;');

            return true;
        });

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_REPLACE);

        $this->assertSame('piece;error;', $this->router->response()->body());
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function keepingCaptureProvider(): array
    {
        return ['no capture' => [Router::DISPATCH_NO_CAPTURE], ...self::bufferingCaptureProvider()];
    }

    /**
     * The modes that keep the output in a buffer when dispatch() sends the response
     *
     * @return array<string, array{int}>
     */
    public static function bufferingCaptureProvider(): array
    {
        return [
            'prepend' => [Router::DISPATCH_CAPTURE_AND_PREPEND],
            'replace' => [Router::DISPATCH_CAPTURE_AND_REPLACE],
            'append' => [Router::DISPATCH_CAPTURE_AND_APPEND],
        ];
    }

    /**
     * A locked response keeps its body, and its output goes after it: under PHP-FPM send() ends the
     * request, so the output must leave with send()
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    #[DataProvider('bufferingCaptureProvider')]
    public function testTheOutputOfALockedResponseGoesAfterItsBodyBeforeSendEndsTheRequest(int $capture): void
    {
        $response = new class extends Response {
            public function send(bool $override = false): static
            {
                parent::send($override);
                // Where fastcgi_finish_request() ends the request
                echo '|ended';

                return $this;
            }
        };
        $this->router->respond(callback: function ($request, Response $response): void {
            echo 'echo;';
            $response->body('body;')->lock();
        });

        $this->expectOutputString('body;echo;|ended');
        $this->router->dispatch(null, $response, true, $capture);

        $this->assertSame('body;echo;', $response->body());
        $this->assertTrue($response->isLocked());
    }

    /**
     * Without a capture mode, a dispatch that sends the response has no buffer: the output of a locked
     * response goes out as the route writes it, before the body
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testTheOutputOfALockedResponseGoesOutAtOnceWithoutACaptureMode(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            echo 'echo;';
            $response->body('body;')->lock();
        });

        $this->expectOutputString('echo;body;');
        $this->router->dispatch();

        $this->assertSame('body;', $this->router->response()->body());
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * When dispatch() does not send, the output of a locked response joins its body all the same:
     * an error page an HTTP error handler echoes stays in the response the caller gets
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    #[DataProvider('keepingCaptureProvider')]
    public function testTheOutputOfALockedResponseJoinsItsBodyWhenDispatchDoesNotSend(int $capture): void
    {
        $this->router->onHttpError(function (int $code, Router $router): void {
            echo 'page;';
            $router->response()->body('body;')->lock();
        });

        $this->expectOutputString('');
        $this->router->dispatch(MockRequestFactory::create('/missing'), null, false, $capture);

        $this->assertSame('body;page;', $this->router->response()->body());
        $this->assertFalse($this->router->response()->isSent());
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * An exception an error handler rethrows from an after dispatch callback reaches the caller,
     * a LockedResponseException too
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testALockedResponseExceptionRethrownFromAnAfterDispatchCallbackReachesTheCaller(): void
    {
        $this->router->respond(callback: function (): void {
        });
        $this->router->afterDispatch(function (): void {
            throw new LockedResponseException('after');
        });
        $this->router->onError(function (Router $router, string $message, string $class, Throwable $error): void {
            throw $error;
        });

        $this->expectException(LockedResponseException::class);
        $this->expectExceptionMessage('after');
        $this->router->dispatch(null, null, false);
    }

    /**
     * A route can close the dispatch buffer and open one with a handler in its place: capturing it
     * would skip the handler, so dispatch() leaves it to PHP, which closes it through the handler
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testABufferWithAHandlerInPlaceOfTheDispatchBufferLeavesTheOutputToPhp(): void
    {
        $this->router->respond(callback: function (): void {
            ob_end_clean();
            ob_start(static fn(string $output): string => strtoupper($output));
            echo 'route;';
        });

        $returned = $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('', $returned);
        // Where PHP would close it, at the end of the request
        $this->expectOutputString('ROUTE;');
        ob_end_flush();
    }

    /**
     * When the route closed the dispatch buffer, there is no output to capture: the body stays
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testCaptureAndReplaceKeepsTheBodyWhenTheOutputCannotBeCaptured(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            $response->body('body;');
            ob_end_clean();
        });

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_REPLACE);

        $this->assertSame('body;', $this->router->response()->body());
    }

    /**
     * A response the route creates cannot stream either when dispatch() does not stream: its
     * pieces stay in the buffers, even if it calls chunk() before the route returns it.
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAResponseTheRouteCreatesDoesNotStreamWhenDispatchDoesNot(): void
    {
        $created = null;
        $this->router->respond(callback: function () use (&$created): Response {
            $created = new Response('fresh;');
            $created->chunk('piece;');

            return $created;
        });
        $level = ob_get_level();

        $this->expectOutputString('');
        $returned = $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('fresh;piece;', $returned);
        $this->assertSame($level, ob_get_level());
        $this->assertInstanceOf(Response::class, $created);
        $this->assertFalse($created->isStreamingAllowed());
        $this->assertSame($created, $this->router->response());
        // After dispatch(), a new response streams again
        $this->assertTrue((new Response())->isStreamingAllowed());
    }

    /**
     * A response created before dispatch() follows its rule when a route chunks it; one a route
     * creates without chunking it streams after dispatch() ends
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAResponseCreatedBeforeDispatchDoesNotStreamWhenDispatchDoesNot(): void
    {
        $early = new Response('early;');
        $later = null;
        $this->router->respond(callback: function () use ($early, &$later): Response {
            $later = new Response();
            $early->chunk('piece;');

            return $early;
        });
        $level = ob_get_level();

        $this->expectOutputString('');
        $returned = $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('early;piece;', $returned);
        $this->assertSame($level, ob_get_level());
        $this->assertFalse($early->isStreamingAllowed());
        $this->assertInstanceOf(Response::class, $later);
        $this->assertTrue($later->isStreamingAllowed());
    }

    /**
     * dispatch() restores the streaming rule of new responses when a route throws
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testANewResponseStreamsAgainAfterADispatchThatThrows(): void
    {
        $this->router->respond(callback: function (): void {
            throw new RuntimeException('failed');
        });

        $thrown = null;
        try {
            $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);
        } catch (UnhandledException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(UnhandledException::class, $thrown);
        $this->assertTrue((new Response())->isStreamingAllowed());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testChunkOfAHeadRequestSendsNoBody(): void
    {
        $this->respondWithAStream();

        $this->expectOutputString('');
        $this->router->dispatch(MockRequestFactory::create('/', 'HEAD'));

        $this->assertTrue($this->router->response()->isChunked());
        $this->assertTrue($this->router->response()->isSent());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAChunkedResponseGetsNo404(): void
    {
        $this->router->middleware(function ($request, Response $response): void {
            $response->chunk('streamed;');
        });

        $returned = $this->router->dispatch(
            MockRequestFactory::create('/missing'),
            null,
            false,
            Router::DISPATCH_CAPTURE_AND_RETURN
        );

        $this->assertSame('streamed;', $returned);
        $this->assertSame(200, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAChunkedResponseGetsNo405(): void
    {
        $this->router->middleware(function ($request, Response $response): void {
            $response->chunk('streamed;');
        });
        $this->router->post('/', $this->getTestCallable());

        $returned = $this->router->dispatch(MockRequestFactory::create(), null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('streamed;', $returned);
        $this->assertSame(200, $this->router->response()->code());
        $this->assertNull($this->router->response()->headers()->get('Allow'));
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testARouteCannotReplaceAChunkedResponse(): void
    {
        $replacement = new Response('replacement;');
        $this->router->respond(callback: function ($request, Response $response) use ($replacement): Response {
            $response->chunk('streamed;');

            return $replacement;
        });
        $errors = [];
        $this->router->onError(function (Router $router, string $message, string $class) use (&$errors): bool {
            $errors[] = $class;

            return true;
        });

        $returned = $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame([LockedResponseException::class], $errors);
        $this->assertSame('streamed;', $returned);
        $this->assertNotSame($replacement, $this->router->response());
        $this->assertSame('', $this->router->response()->body());
        $this->assertTrue($this->router->response()->isChunked());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testARouteMayReturnTheChunkedResponseItself(): void
    {
        $this->router->respond(callback: function ($request, Response $response): Response {
            return $response->chunk('streamed;');
        });

        $returned = $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('streamed;', $returned);
        $this->assertTrue($this->router->response()->isChunked());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testAReplacementResponseIsBoundToTheServicesAndTakesTheStreamingMode(): void
    {
        $replacement = new Response('replaced;');
        $this->router->respond(callback: fn(): Response => $replacement);
        // Middleware always runs: refresh() redirects the response the services hold
        $this->router->middleware(function ($request, $response, ServiceProvider $service): void {
            $service->refresh();
        });

        $this->router->dispatch(MockRequestFactory::create('/page'), null, false);

        $this->assertSame($replacement, $this->router->response());
        $this->assertSame('/page', $replacement->headers()->get('Location'));
        $this->assertFalse($replacement->isStreamingAllowed());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testDispatchPassesTheBodyThroughAnOutputHandlerTheRouteLeftOpen(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            ob_start(static fn(string $buffer): string => strtoupper($buffer));
            echo 'echo;';
            $response->body('body;');
        });

        // The handler runs on the output and the body as one stream, as ob_gzhandler must
        $this->expectOutputString('ECHO;BODY;');
        $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_PREPEND);

        $this->assertSame('ECHO;BODY;', $this->router->response()->body());
    }

    /**
     * The CLI never compresses, so StreamingResponseTest checks the encoding over HTTP
     *
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testDispatchAppendsTheContentOfACompressionBufferThatCompressedNothingAsIs(): void
    {
        $level = ob_get_level();
        $this->router->respond(callback: function ($request, Response $response): void {
            $response->body('body;');
            ob_start('ob_gzhandler');
            echo 'echo;';
        });

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_APPEND);

        $this->assertSame('body;echo;', $this->router->response()->body());
        $this->assertSame($level, ob_get_level());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testDispatchLeavesTheOutputAloneWhenTheRouteClosedTheDispatchBuffer(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            ob_end_clean();
            echo 'direct;';
            $response->body('body;');
        });

        $this->expectOutputString('direct;body;');
        $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_PREPEND);

        $this->assertSame('body;', $this->router->response()->body());
    }

    /**
     * @throws InvalidArgumentException
     * @throws Throwable
     */
    public function testCaptureReturnsNothingWhenTheRouteClosedTheDispatchBuffer(): void
    {
        $this->router->respond(callback: function (): void {
            ob_end_clean();
            echo 'direct;';
        });

        $this->expectOutputString('direct;');
        $returned = $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertSame('', $returned);
    }

    /**
     * match() finds the routes of a URI and runs none of them.
     *
     * @throws Throwable
     */
    public function testMatchFindsTheRoutesOfAUriAndRunsNone(): void
    {
        $ran = false;
        $run = function () use (&$ran): void {
            $ran = true;
        };
        $this->router->middleware($run);
        $middleware = $this->lastRoute();
        $this->router->respond('GET', '/users/[i:id]', $run);
        $route = $this->lastRoute();

        $result = $this->router->match('/users/7', 'GET');

        $this->assertSame([0 => $middleware], $result->middleware);
        $this->assertSame([1 => $route], $result->routes);
        $this->assertSame('7', $result->params[1]['id']);
        $this->assertFalse($ran);
    }

    /**
     * match() rejects a NUL byte as dispatch() does: with a 400.
     *
     * @throws Throwable
     */
    public function testMatchRejectsANulByte(): void
    {
        $this->router->respond('GET', '/[:name]', $this->getTestCallable());

        try {
            $this->router->match('/a%00b', 'GET');
            $this->fail('match() accepted a NUL byte');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(400, $e->getCode());
        }
    }

    /**
     * @throws Throwable
     */
    public function testRespondNameArgumentNamesTheRoute(): void
    {
        $this->router->respond('GET', '/users/[i:id]', $this->getTestCallable(), name: 'user');
        $this->assertSame('/users/5', $this->router->getPathFor('user', ['id' => '5']));
    }

    /**
     * @throws Throwable
     */
    public function testMethodHelpersTakeAName(): void
    {
        foreach (['get', 'post', 'put', 'delete', 'patch', 'options', 'head'] as $helper) {
            $this->router->$helper('/' . $helper, $this->getTestCallable(), name: $helper);
            $this->assertSame('/' . $helper, $this->router->getPathFor($helper));
        }
    }

    /**
     * @throws ReflectionException
     */
    public function testRegistrationMethodsReturnVoid(): void
    {
        foreach (['respond', 'middleware', 'get', 'post', 'put', 'delete', 'patch', 'options', 'head'] as $m) {
            $this->assertSame('void', (string)(new ReflectionMethod(Router::class, $m))->getReturnType(), $m);
        }
    }

    /**
     * The name is fixed when the route is built: nothing can change it, so the name keys never go stale.
     *
     * @throws ReflectionException
     */
    public function testRouteHasNoSetName(): void
    {
        $route = new ReflectionClass(Route::class);
        $this->assertFalse($route->hasMethod('setName'));
        $this->assertFalse($route->hasMethod('nameChanges'));
        $this->assertFalse($route->hasMethod('markNameIndexed'));
        $this->assertTrue((new ReflectionProperty(Route::class, 'name'))->isReadOnly());
        $this->assertTrue($route->isFinal());
    }

    /**
     * An empty name would key the route by '' and be reversed by getPathFor(''): it is refused.
     *
     * @throws Throwable
     */
    public function testEmptyRouteNameIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->router->get('/e', $this->getTestCallable(), name: '');
    }

    /**
     * getPathFor() builds the path the route matches: the namespace of its with() block comes first.
     *
     * @throws Throwable
     */
    public function testGetPathForPrefixesTheNamespaceOfTheWithBlock(): void
    {
        $this->router->with('/api', function (Router $router): void {
            $router->get('/users/[i:id]', $this->getTestCallable(), name: 'api_user');
        });

        $this->assertSame('/api/users/7', $this->router->getPathFor('api_user', ['id' => '7']));
        $this->assertCount(1, $this->router->match('/api/users/7', 'GET')->routes);
    }

    /**
     * The params of the namespace are filled like the params of the path.
     *
     * @throws Throwable
     */
    public function testGetPathForFillsTheParamsOfTheNamespace(): void
    {
        $this->router->with('/org/[i:org]', function (Router $router): void {
            $router->get('/users/[i:id]', $this->getTestCallable(), name: 'org_user');
        });

        $this->assertSame('/org/3/users/7', $this->router->getPathFor('org_user', ['org' => '3', 'id' => '7']));
    }

    /**
     * A custom regex route in a namespace has no path to rebuild: it still flattens to "/", and gives
     * back its own regex when not flattened.
     *
     * @throws Throwable
     */
    public function testGetPathForKeepsANamespacedCustomRegexRouteAsItWas(): void
    {
        $this->router->with('/api', function (Router $router): void {
            $router->respond(path: '@/x$', callback: $this->getTestCallable(), name: 'api_regex');
        });

        $this->assertSame('/', $this->router->getPathFor('api_regex'));
        $this->assertSame('@/x$', $this->router->getPathFor('api_regex', null, false));
    }

    /**
     * routeSource() gives the lazy callback a matched route was registered with
     *
     * @throws Throwable
     */
    public function testRouteSourceGivesTheLazyCallbackOfAMatchedRoute(): void
    {
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
        $ordinal = array_key_first($this->router->match('/users/7', 'GET')->routes);

        $this->assertNotNull($ordinal);
        $this->assertSame([UserController::class, 'show'], $this->router->routeSource($ordinal));
    }

    /**
     * routeSource() gives a "Class::method" string as it was registered
     *
     * @throws Throwable
     */
    public function testRouteSourceGivesAStringCallbackAsRegistered(): void
    {
        $this->router->respond('GET', '/a', UserController::class . '::list');
        $ordinal = array_key_first($this->router->match('/a', 'GET')->routes);

        $this->assertNotNull($ordinal);
        $this->assertSame(UserController::class . '::list', $this->router->routeSource($ordinal));
    }

    /**
     * respond() and each HTTP method helper take a string that is not callable, such as a class name, and load no
     * class for it, nor does match(); routeSource() gives the string
     *
     * @throws Throwable
     */
    #[DataProvider('methodsThatRegisterARoute')]
    public function testABareStringCallbackLoadsNoClass(string $helper): void
    {
        $loaded = [];
        $recorder = static function (string $class) use (&$loaded): void {
            $loaded[] = $class;
        };
        spl_autoload_register($recorder, prepend: true);
        try {
            $this->router->$helper(path: '/a', callback: 'App\\NoSuchHandler');
            $method = $helper === 'respond' ? 'GET' : strtoupper($helper);
            $ordinal = array_key_first($this->router->match('/a', $method)->routes);
        } finally {
            spl_autoload_unregister($recorder);
        }

        $this->assertNotNull($ordinal);
        $this->assertSame('App\\NoSuchHandler', $this->router->routeSource($ordinal));
        $this->assertNotContains('App\\NoSuchHandler', $loaded);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function methodsThatRegisterARoute(): array
    {
        return [
            'respond' => ['respond'],
            'get' => ['get'],
            'post' => ['post'],
            'put' => ['put'],
            'delete' => ['delete'],
            'patch' => ['patch'],
            'options' => ['options'],
            'head' => ['head'],
        ];
    }

    /**
     * The Router cannot run a bare string: the onError() handlers get an exception that names it
     *
     * @throws Throwable
     */
    public function testABareStringThrowsWhenTheRouteRuns(): void
    {
        $this->router->get('/a', 'App\\NoSuchHandler');
        $caught = [];
        $this->router->onError(static function (Router $router, string $message, string $class, Throwable $e) use (
            &$caught
        ): bool {
            $caught[] = $e;

            return true;
        });

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/a'));

        $this->assertCount(1, $caught);
        $this->assertInstanceOf(InvalidCallableException::class, $caught[0]);
        $this->assertSame(
            'Expected a callable. Got an uncallable route callback App\NoSuchHandler',
            $caught[0]->getMessage()
        );
    }

    /**
     * Only the route that runs throws: a bare string route for another method leaves a plain 405
     *
     * @throws Throwable
     */
    public function testABareStringOnAnotherMethodGives405(): void
    {
        $this->router->post('/a', 'App\\NoSuchHandler');

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/a'));

        $this->assertSame(405, $this->router->response()->code());
    }

    /**
     * A string that is callable is a function, as before, and not a bare string
     *
     * @throws Throwable
     */
    public function testACallableStringStillRunsAsAFunction(): void
    {
        $this->router->get('/v', 'phpversion');

        $routes = $this->router->match('/v', 'GET')->routes;

        $ordinal = array_key_first($routes);
        $this->assertNotNull($ordinal);
        $this->assertSame(PHP_VERSION, ($routes[$ordinal]->callback)());
    }

    /**
     * A "Class::method" string names no class alone, so it is checked when it is registered
     *
     * @throws Throwable
     */
    public function testAnUncallableMethodStringIsRefusedAtRegistration(): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage(
            'Expected a callable. Got an uncallable route callback App\NoSuchHandler::handle'
        );

        $this->router->get('/a', 'App\\NoSuchHandler::handle');
    }

    /**
     * A closure route has no source the route cache can store, so routeSource() gives null
     *
     * @throws Throwable
     */
    public function testRouteSourceIsNullForAClosureRoute(): void
    {
        $this->router->respond('GET', '/a', fn() => '');
        $ordinal = array_key_first($this->router->match('/a', 'GET')->routes);

        $this->assertNotNull($ordinal);
        $this->assertNull($this->router->routeSource($ordinal));
    }

    /**
     * The namespace of a with() block changes the path, not the source
     *
     * @throws Throwable
     */
    public function testRouteSourceIgnoresTheNamespace(): void
    {
        $this->router->with('/api', function (Router $router): void {
            $router->respond('GET', '/users', [UserController::class, 'show']);
        });
        $ordinal = array_key_first($this->router->match('/api/users', 'GET')->routes);

        $this->assertNotNull($ordinal);
        $this->assertSame([UserController::class, 'show'], $this->router->routeSource($ordinal));
    }

    /**
     * An ordinal no route has throws InvalidRouteOrdinalException
     *
     * @throws Throwable
     */
    public function testRouteSourceRejectsAnUnknownOrdinal(): void
    {
        $this->router->respond('GET', '/a', [UserController::class, 'show']);

        $this->expectException(InvalidRouteOrdinalException::class);
        $this->expectExceptionMessage('No route has the ordinal 5');
        $this->router->routeSource(5);
    }
}
