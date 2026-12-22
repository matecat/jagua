<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\AbstractResponse;
use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Tests\Mocks\AbstractController;
use Matecat\Jagua\Tests\Mocks\AdminUserController;
use Matecat\Jagua\Tests\Mocks\MagicCallController;
use Matecat\Jagua\Tests\Mocks\MagicCallEnum;
use Matecat\Jagua\Tests\Mocks\MagicCallRouter;
use Matecat\Jagua\Tests\Mocks\MagicStaticController;
use Matecat\Jagua\Tests\Mocks\MagicStaticRouter;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Matecat\Jagua\Tests\Mocks\ProtectedStaticRouter;
use Matecat\Jagua\Tests\Mocks\StaticHandlerTrait;
use Matecat\Jagua\Tests\Mocks\UserController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;
use TypeError;
use WeakReference;

/**
 * A lazy callback, [SomeClass::class, 'method'], is a route callback whose class is given by name,
 * for a static or a non-static method. The class is loaded and built only when the route runs, by
 * the factory set with Router::setLazyCallbackFactory(), or by the default one: the static method is called as it is,
 * otherwise the class is built with no constructor args and the method gets the callback args.
 */
class LazyCallbackTest extends AbstractJaguaTestCase
{
    /**
     * Any private, non-static method of Router. The rows that need a private Router method use it.
     * If a refactor moves this method out of Router, pick another one: testThePrivateRouterMethodIsPrivate() fails
     */
    private const string PRIVATE_ROUTER_METHOD = 'error';

    protected function setUp(): void
    {
        parent::setUp();
        UserController::$instances = 0;
    }

    /**
     * @throws Throwable
     */
    public function testThePrivateRouterMethodIsPrivate(): void
    {
        $method = new ReflectionMethod(Router::class, self::PRIVATE_ROUTER_METHOD);

        $this->assertTrue($method->isPrivate());
        $this->assertFalse($method->isStatic());
    }

    /**
     * @var Throwable[] The exceptions the onError() handler got
     */
    private array $caught = [];

    /**
     * Records the exceptions the onError() handlers get in $caught.
     * @throws InvalidCallableException
     */
    private function catchErrors(): void
    {
        $this->caught = [];
        $this->router->onError(function (Router $router, string $message, string $class, Throwable $e): bool {
            $this->caught[] = $e;

            return true;
        });
    }

    /**
     * A factory that records each call and echoes "class::method|".
     *
     * @param array<int, array{0: string, 1: string, 2: array<int, mixed>}> $calls
     *
     * @throws InvalidCallableException
     */
    private function setRecordingFactory(array &$calls): void
    {
        $this->router->setLazyCallbackFactory(
            function (string $class, string $method, array $args) use (&$calls): void {
                $calls[] = [$class, $method, $args];
                echo $class . '::' . $method . '|';
            }
        );
    }

    /**
     * @throws Throwable
     */
    public function testANonStaticMethodRunsOnANewInstance(): void
    {
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);

        $this->assertDispatch('show:42', 200, '/users/42');
        $this->assertSame(1, UserController::$instances);
    }

    /**
     * The lazy callback keeps what it learned about the method, never the instance.
     *
     * @throws Throwable
     */
    public function testEveryCallOfANonStaticMethodBuildsANewInstance(): void
    {
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);

        $this->assertDispatch('show:1', 200, '/users/1');
        $this->assertDispatch('show:2', 200, '/users/2');
        $this->assertSame(2, UserController::$instances);
    }

    /**
     * A lazy callback that failed is checked again on the next call, so a class that exists by then runs.
     * In its own process: the alias, once made, stays for the rest of the process.
     *
     * @throws Throwable
     */
    #[RunInSeparateProcess]
    public function testALazyCallbackThatFailedIsCheckedAgain(): void
    {
        $later = __NAMESPACE__ . '\\Mocks\\DefinedLaterController';
        $this->router->respond('GET', '/users', [$later, 'list']);
        $this->catchErrors();

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/users'));
        $this->assertCount(1, $this->caught);

        class_alias(UserController::class, $later);
        $this->assertSame('static:/users', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users')));
    }

    /**
     * @throws Throwable
     */
    public function testAConcreteStaticMethodOfAnAbstractClassRuns(): void
    {
        $this->router->respond('GET', '/abstract', [AbstractController::class, 'concrete']);

        $this->assertDispatch('concrete:/abstract', 200, '/abstract');
    }

    /**
     * @throws Throwable
     */
    public function testAStaticMethodIsCalledWithoutAnInstance(): void
    {
        $this->router->respond('GET', '/users', [UserController::class, 'list']);

        $this->assertDispatch('static:/users', 200, '/users');
        $this->assertSame(0, UserController::$instances);
    }

    /**
     * @throws Throwable
     */
    public function testAMethodFromCallStaticIsCalledStatically(): void
    {
        $this->router->respond('GET', '/facade', [MagicStaticController::class, 'anything']);

        $this->assertDispatch('magic:anything:/facade', 200, '/facade');
    }

    /**
     * @throws Throwable
     */
    public function testAMethodFromCallRunsOnANewInstance(): void
    {
        $this->router->respond('GET', '/magic', [MagicCallController::class, 'show']);

        $this->assertDispatch('call:show:/magic', 200, '/magic');
    }

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string}>
     */
    public static function routerScopeMethodProvider(): array
    {
        return [
            'protected of a Router subclass goes to __call()' => [
                MagicCallRouter::class,
                'protectedMethod',
                'call:protectedMethod',
            ],
            'protected static of a Router subclass goes to __callStatic()' => [
                MagicStaticRouter::class,
                'hidden',
                'callStatic:hidden',
            ],
            'private of Router goes to __call() of the subclass' => [
                MagicCallRouter::class,
                self::PRIVATE_ROUTER_METHOD,
                'call:' . self::PRIVATE_ROUTER_METHOD,
            ],
        ];
    }

    /**
     * The Router scope could call these methods, so they must run as code outside any class calls them
     *
     * @param class-string $class
     *
     * @throws Throwable
     */
    #[DataProvider('routerScopeMethodProvider')]
    public function testAMethodOnlyTheRouterScopeSeesGoesToTheMagicMethod(
        string $class,
        string $method,
        string $expected
    ): void {
        $this->router->respond('GET', '/magic', [$class, $method]);

        $this->assertDispatch($expected, 200, '/magic');
    }

    /**
     * @throws Throwable
     */
    public function testANonPublicMethodGoesToCallStatic(): void
    {
        $this->router->respond('GET', '/facade', [MagicStaticController::class, 'hidden']);

        $this->assertDispatch('magic:hidden:/facade', 200, '/facade');
    }

    /**
     * @throws Throwable
     */
    public function testTheRouteCallbackCanBeCalledWithoutTheRouter(): void
    {
        $this->router->respond('GET', '/named', [UserController::class, 'named']);
        $route = $this->lastRoute();

        $this->assertSame('returned', ($route->callback)());
    }

    /**
     * @throws Throwable
     */
    public function testACallWithoutTheRouterUsesTheFactoryOfTheRegisteringRouter(): void
    {
        $this->router->setLazyCallbackFactory(fn(string $class, string $method, array $args): string => 'registering');
        $this->router->respond('GET', '/named', [UserController::class, 'named']);
        $route = $this->lastRoute();

        $this->assertSame('registering', ($route->callback)());
    }

    /**
     * A Router with a lazy route is freed as soon as the app drops it: the route callback does not hold the
     * Router, so no reference cycle waits for the cycle collector (late, in a long-running worker)
     *
     * @throws Throwable
     */
    public function testARouterWithALazyRouteIsFreedWithoutTheCycleCollector(): void
    {
        $router = new Router();
        $router->respond('GET', '/named', [UserController::class, 'named']);
        $weak = WeakReference::create($router);

        $wasEnabled = gc_enabled();
        gc_disable();
        try {
            unset($router);
            $this->assertNull($weak->get());
        } finally {
            if ($wasEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * A route callback kept after its Router was freed still runs, through the default factory
     *
     * @throws Throwable
     */
    public function testACallbackKeptAfterItsRouterWasFreedStillRuns(): void
    {
        $router = new Router();
        $router->setLazyCallbackFactory(fn(string $class, string $method, array $args): string => 'registering');
        $router->respond('GET', '/named', [UserController::class, 'named']);
        $route = $this->lastRoute($router);
        unset($router);
        gc_collect_cycles();

        $this->assertSame('returned', ($route->callback)());
    }

    /**
     * Router declares strict_types: the method gets its args as from a call written in Router, on the first call,
     * which checks the method, and on a later call, which reuses the check
     *
     * @throws Throwable
     */
    #[DataProvider('typedMethods')]
    public function testALazyCallbackKeepsTheStrictTypesOfTheRouter(string $method, int $expected): void
    {
        $this->router->respond('GET', '/typed', [UserController::class, $method]);
        $route = $this->lastRoute();

        for ($call = 1; $call <= 2; $call++) {
            try {
                ($route->callback)('5');
                $this->fail("Call $call must refuse a string for an int.");
            } catch (TypeError) {
                // The coercion a call from a file without strict_types would make did not happen
            }
            $this->assertSame($expected, ($route->callback)(5));
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function typedMethods(): array
    {
        return [
            'static' => ['doubled', 10],
            'non-static' => ['tripled', 15],
        ];
    }

    /**
     * @throws Throwable
     */
    public function testAStaticMethodOfATraitRuns(): void
    {
        $this->router->respond('GET', '/trait', [StaticHandlerTrait::class, 'run']);

        $this->assertDispatch('trait:run', 200, '/trait');
    }

    /**
     * A scoped method name, 'Parent::method', is deprecated since PHP 8.2 but still callable
     *
     * @throws Throwable
     */
    #[IgnoreDeprecations]
    public function testAScopedMethodNameRunsAsPhpCallsIt(): void
    {
        $this->router->respond('GET', '/admins', [AdminUserController::class, UserController::class . '::list']);

        $this->assertDispatch('static:/admins', 200, '/admins');
    }

    /**
     * @throws Throwable
     */
    public function testTheFactoryOfTheDispatchingRouterIsUsed(): void
    {
        $routes = new RouteCollection();
        $index = new FilterRefineRouteIndex();
        $registering = new Router(routes: $routes, routeIndex: $index);
        $dispatching = new Router(routes: $routes, routeIndex: $index);
        $registering->setLazyCallbackFactory(function (): void {
            echo 'registering';
        });
        $dispatching->setLazyCallbackFactory(function (): void {
            echo 'dispatching';
        });

        $registering->respond('GET', '/shared', [UserController::class, 'named']);

        $this->assertSame('dispatching', $dispatching->dispatch(
            MockRequestFactory::create('/shared'),
            null,
            false,
            Router::DISPATCH_CAPTURE_AND_RETURN
        ));
    }

    /**
     * @throws Throwable
     */
    public function testRespondDoesNotAutoloadTheClass(): void
    {
        $seen = [];
        $spy = function (string $class) use (&$seen): void {
            $seen[] = $class;
        };
        spl_autoload_register($spy);

        try {
            $this->router->respond('GET', '/ghost', ['Ghost\\NeverLoaded', 'run']);
            $this->assertSame([], $seen);

            $this->catchErrors();
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/ghost'));

            $this->assertSame(['Ghost\\NeverLoaded'], $seen);
            $this->assertCount(1, $this->caught);
            $this->assertInstanceOf(InvalidCallableException::class, $this->caught[0]);
        } finally {
            spl_autoload_unregister($spy);
        }
    }

    /**
     * @return array<string, array{0: array{0: string, 1: string}, 1: string}>
     */
    public static function badLazyCallbackProvider(): array
    {
        return [
            'missing class' => [['Ghost\\Missing', 'run'], 'Ghost\\Missing::run (class not found)'],
            'missing method' => [[UserController::class, 'nope'], UserController::class . '::nope (method not found)'],
            'method not public' => [[UserController::class, 'hidden'], UserController::class . '::hidden (method not public)'],
            'empty class' => [['', 'show'], '::show (class not found)'],
            'empty method' => [[UserController::class, ''], UserController::class . ':: (method not found)'],
            'abstract method' => [[AbstractController::class, 'run'], AbstractController::class . '::run (method is abstract)'],
            'abstract class' => [[AbstractController::class, 'show'], AbstractController::class . '::show (class not instantiable)'],
            'enum with __call' => [[MagicCallEnum::class, 'show'], MagicCallEnum::class . '::show (class not instantiable)'],
            'protected static of a Router subclass' => [
                [ProtectedStaticRouter::class, 'protectedStatic'],
                ProtectedStaticRouter::class . '::protectedStatic (method not public)',
            ],
            'private of Router' => [
                [Router::class, self::PRIVATE_ROUTER_METHOD],
                Router::class . '::' . self::PRIVATE_ROUTER_METHOD . ' (method not public)',
            ],
            'scoped name with __call' => [
                [MagicCallController::class, UserController::class . '::show'],
                MagicCallController::class . '::' . UserController::class . '::show (method not found)',
            ],
        ];
    }

    /**
     * @param array{0: string, 1: string} $lazyCallback
     *
     * @throws Throwable
     */
    #[DataProvider('badLazyCallbackProvider')]
    public function testABadLazyCallbackThrowsAtDispatch(array $lazyCallback, string $reason): void
    {
        $this->router->respond('GET', '/bad', $lazyCallback);
        $this->catchErrors();

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/bad'));

        $this->assertCount(1, $this->caught);
        $this->assertInstanceOf(InvalidCallableException::class, $this->caught[0]);
        $this->assertStringEndsWith('lazy callback ' . $reason, $this->caught[0]->getMessage());
        $this->assertSame(0, UserController::$instances);
    }

    /**
     * @throws Throwable
     */
    public function testTheFactoryGetsTheClassTheMethodAndTheFiveCallbackArgs(): void
    {
        $calls = [];
        $this->setRecordingFactory($calls);
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);

        $this->assertDispatch(UserController::class . '::show|', 200, '/users/42');

        $this->assertCount(1, $calls);
        [$class, $method, $args] = $calls[0];
        $this->assertSame(UserController::class, $class);
        $this->assertSame('show', $method);
        $this->assertCount(5, $args);
        $this->assertInstanceOf(Request::class, $args[0]);
        $this->assertSame($this->router->response(), $args[1]);
        $this->assertSame($this->router->service(), $args[2]);
        $this->assertSame($this->router->app(), $args[3]);
        $this->assertSame($this->router, $args[4]);
        $this->assertSame(0, UserController::$instances);
    }

    /**
     * @throws Throwable
     */
    public function testWhatTheFactoryReturnsJoinsTheBody(): void
    {
        $this->router->setLazyCallbackFactory(fn(string $class, string $method, array $args): string => 'from-factory');
        $this->router->respond('GET', '/r', [UserController::class, 'show']);

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/r'));

        $this->assertSame('from-factory', $this->router->response()->body());
    }

    /**
     * @throws Throwable
     */
    public function testAStringTheMethodReturnsJoinsTheBody(): void
    {
        $this->router->respond('GET', '/named', [UserController::class, 'named']);

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/named'));

        $this->assertSame('returned', $this->router->response()->body());
    }

    /**
     * @throws Throwable
     */
    public function testAResponseTheMethodReturnsReplacesTheResponse(): void
    {
        $this->router->respond('GET', '/replace', [UserController::class, 'replace']);

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/replace'));

        $this->assertSame('replaced', $this->router->response()->body());
    }

    /**
     * @throws Throwable
     */
    public function testAFactorySetAfterTheRoutesIsUsed(): void
    {
        $calls = [];
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
        $this->setRecordingFactory($calls);

        $this->assertDispatch(UserController::class . '::show|', 200, '/users/42');
    }

    /**
     * @throws Throwable
     */
    public function testAStaticMethodGoesThroughACustomFactory(): void
    {
        $calls = [];
        $this->setRecordingFactory($calls);
        $this->router->respond('GET', '/users', [UserController::class, 'list']);

        $this->assertDispatch(UserController::class . '::list|', 200, '/users');
    }

    /**
     * @throws Throwable
     */
    public function testAStaticMethodGivenAsAStringNeverGoesThroughTheFactory(): void
    {
        $calls = [];
        $this->setRecordingFactory($calls);
        $this->router->middleware(UserController::class . '::list');
        $this->router->respond('GET', '/users', UserController::class . '::list');

        $this->assertDispatch('static:/usersstatic:/users', 200, '/users');
        $this->assertSame([], $calls);
    }

    /**
     * @throws Throwable
     */
    public function testNullRestoresTheDefaultFactory(): void
    {
        $calls = [];
        $this->setRecordingFactory($calls);
        $this->assertSame($this->router, $this->router->setLazyCallbackFactory(null));
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);

        $this->assertDispatch('show:42', 200, '/users/42');
        $this->assertSame([], $calls);
    }

    /**
     * @return array<string, array{0: callable-array|callable-string, 1: string}>
     * @throws InvalidArgumentException
     */
    public static function nonPublicFactoryProvider(): array
    {
        $protectedStatic = ProtectedStaticRouter::class . '::protectedStatic';

        return [
            'protected static of a Router subclass' => [
                [ProtectedStaticRouter::class, 'protectedStatic'],
                $protectedStatic,
            ],
            'private of Router' => [
                [new Router(), self::PRIVATE_ROUTER_METHOD],
                Router::class . '::' . self::PRIVATE_ROUTER_METHOD,
            ],
            'Class::method string' => [$protectedStatic, $protectedStatic],
            'object and method' => [[new ProtectedStaticRouter(), 'protectedStatic'], $protectedStatic],
        ];
    }

    /**
     * The Router scope could call these methods, code outside any class cannot
     *
     * @param callable-array|callable-string $factory Not callable here: no callable type on the param
     *
     * @throws InvalidCallableException
     */
    #[DataProvider('nonPublicFactoryProvider')]
    public function testANonPublicFactoryIsRefused(array|string $factory, string $name): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage('lazy callback factory ' . $name . ' (method not public)');

        $this->router->setLazyCallbackFactory($factory);
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function malformedArrayProvider(): array
    {
        return [
            'empty' => [[]],
            'one element' => [[UserController::class]],
            'not strings' => [[1, 2]],
            'three elements' => [[UserController::class, 'show', 'extra']],
            'string keys' => [['class' => UserController::class, 'method' => 'show']],
        ];
    }

    /**
     * @param array<mixed> $callback
     *
     * @throws InvalidArgumentException
     */
    #[DataProvider('malformedArrayProvider')]
    public function testAMalformedArrayIsRefusedAtRegistration(array $callback): void
    {
        $this->expectException(InvalidCallableException::class);

        $this->router->respond('GET', '/x', $callback);
    }

    /**
     * @throws Throwable
     */
    public function testAnObjectMethodArrayKeepsWorking(): void
    {
        $controller = new UserController();
        $this->router->respond('GET', '/users/[i:id]', [$controller, 'show']);

        $this->assertDispatch('show:42', 200, '/users/42');
        $this->assertSame(1, UserController::$instances);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function helperProvider(): array
    {
        return [
            'get' => ['get', 'GET'],
            'post' => ['post', 'POST'],
            'put' => ['put', 'PUT'],
            'delete' => ['delete', 'DELETE'],
            'patch' => ['patch', 'PATCH'],
            'head' => ['head', 'HEAD'],
            'options' => ['options', 'OPTIONS'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('helperProvider')]
    public function testTheHttpMethodHelpersAcceptALazyCallback(string $helper, string $method): void
    {
        $calls = [];
        $this->setRecordingFactory($calls);
        $this->router->$helper('/users', [UserController::class, 'list']);

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/users', $method));

        $this->assertSame([[UserController::class, 'list']], array_map(fn(array $call): array => [$call[0], $call[1]], $calls));
    }

    /**
     * @throws Throwable
     */
    public function testMiddlewareAcceptsALazyCallback(): void
    {
        $calls = [];
        $this->setRecordingFactory($calls);
        $this->router->middleware([UserController::class, 'list']);
        $this->router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);

        $this->assertDispatch(UserController::class . '::list|' . UserController::class . '::show|', 200, '/users/42');
    }

    /**
     * @throws Throwable
     */
    public function testALazyCallbackWorksInsideWith(): void
    {
        $this->router->with('/api', function (Router $router): void {
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
        });

        $this->assertDispatch('show:7', 200, '/api/users/7');
    }

    /**
     * The route callback stays a valid callable for code that reads it.
     *
     * @throws InvalidArgumentException
     */
    public function testTheRouteCallbackOfALazyCallbackIsCallable(): void
    {
        $this->router->respond('GET', '/users', [UserController::class, 'list']);
        $route = $this->lastRoute();

        $this->assertIsCallable($route->callback);
        $this->assertNotInstanceOf(AbstractResponse::class, $route->callback);
    }
}
