<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Closure;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Tests\Mocks\MagicCallRouter;
use Matecat\Jagua\Tests\Mocks\MagicStaticRouter;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Matecat\Jagua\Tests\Mocks\ProtectedStaticRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * Every callback the Router takes is checked as code outside any class would check it, issue #9.
 *
 * PHP checks the visibility of a method from the code that calls it. Code inside Router can call the
 * protected methods of a Router subclass, so a callback such as [$myRouter, 'secret'] ran secret() even
 * when MyRouter has a __call() that code outside the class reaches. Now a method that is not public goes
 * to __call() or __callStatic(), as from outside the class, and without them the registration throws.
 */
class CallbackScopeTest extends AbstractJaguaTestCase
{
    /**
     * Each way to register a callback, as a function of the router and the callback
     *
     * @return array<string, array{0: Closure(Router, mixed): void}>
     */
    public static function registrationProvider(): array
    {
        return [
            'respond()' => [static function (Router $router, mixed $callback): void {
                $router->respond('GET', '/x', $callback);
            }],
            'middleware()' => [static function (Router $router, mixed $callback): void {
                $router->middleware($callback);
            }],
            'with()' => [static function (Router $router, mixed $callback): void {
                $router->with('/ns', $callback);
            }],
            'onError()' => [static function (Router $router, mixed $callback): void {
                $router->onError($callback);
            }],
            'onHttpError()' => [static function (Router $router, mixed $callback): void {
                $router->onHttpError($callback);
            }],
            'afterDispatch()' => [static function (Router $router, mixed $callback): void {
                $router->afterDispatch($callback);
            }],
        ];
    }

    /**
     * A protected static method of a Router subclass with no __callStatic(): only the Router scope can call it
     *
     * @param Closure(Router, mixed): void $register
     *
     * @throws Throwable
     */
    #[DataProvider('registrationProvider')]
    public function testAProtectedStaticMethodAsAStringIsRefused(Closure $register): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage(ProtectedStaticRouter::class . '::protectedStatic (method not public)');

        $register($this->router, ProtectedStaticRouter::class . '::protectedStatic');
    }

    /**
     * The same method given with an instance: [object, 'method']
     *
     * @param Closure(Router, mixed): void $register
     *
     * @throws Throwable
     */
    #[DataProvider('registrationProvider')]
    public function testAProtectedStaticMethodOfAnInstanceIsRefused(Closure $register): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage(ProtectedStaticRouter::class . '::protectedStatic (method not public)');

        $register($this->router, [new ProtectedStaticRouter(), 'protectedStatic']);
    }

    /**
     * @throws Throwable
     */
    public function testAProtectedRouteCallbackGoesToCall(): void
    {
        $this->router->respond('GET', '/x', [new MagicCallRouter(), 'protectedMethod']);

        $this->assertDispatch('call:protectedMethod', 200, '/x');
    }

    /**
     * 'Class::method' is not a lazy callback: only [SomeClass::class, 'method'] is
     *
     * @throws Throwable
     */
    public function testAProtectedStaticRouteCallbackGoesToCallStatic(): void
    {
        $this->router->respond('GET', '/x', MagicStaticRouter::class . '::hidden');

        $this->assertDispatch('callStatic:hidden', 200, '/x');
    }

    /**
     * @throws Throwable
     */
    public function testAProtectedWithCallbackGoesToCall(): void
    {
        $this->expectOutputString('call:protectedMethod');

        $this->router->with('/ns', [new MagicCallRouter(), 'protectedMethod']);
    }

    /**
     * @throws Throwable
     */
    public function testAProtectedErrorCallbackGoesToCall(): void
    {
        $this->router->onError([new MagicCallRouter(), 'protectedMethod']);
        $this->router->respond('GET', '/x', function (): void {
            throw new RuntimeException('route failed');
        });

        $this->assertSame('call:protectedMethod', $this->dispatchAndReturnOutput(MockRequestFactory::create('/x')));
    }

    /**
     * @throws Throwable
     */
    public function testAProtectedHttpErrorCallbackGoesToCall(): void
    {
        $this->router->onHttpError([new MagicCallRouter(), 'protectedMethod']);

        $this->assertSame(
            'call:protectedMethod',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/missing'))
        );
    }

    /**
     * @throws Throwable
     */
    public function testAProtectedAfterDispatchCallbackGoesToCall(): void
    {
        $this->router->afterDispatch([new MagicCallRouter(), 'protectedMethod']);
        $this->router->respond('GET', '/x', function (): void {
        });

        $this->assertSame('call:protectedMethod', $this->dispatchAndReturnOutput(MockRequestFactory::create('/x')));
    }

    /**
     * A subclass hands a protected method over with the first-class callable syntax: the closure keeps
     * the scope it was made in
     *
     * @throws Throwable
     */
    public function testAFirstClassCallableOfAProtectedMethodRuns(): void
    {
        $router = new class () extends Router {
            /**
             * @throws InvalidArgumentException
             * @throws InvalidCallableException
             */
            public function register(): void
            {
                $this->respond('GET', '/x', $this->handler(...));
            }

            protected function handler(): void
            {
                echo 'handler ran';
            }
        };
        $router->register();

        $this->assertSame(
            'handler ran',
            $router->dispatch(MockRequestFactory::create('/x'), null, false, Router::DISPATCH_CAPTURE_AND_RETURN)
        );
    }

    /**
     * Any code can call a closure, so the route keeps the closure it was given
     *
     * @throws Throwable
     */
    public function testAClosureCallbackIsKeptAsGiven(): void
    {
        $callback = static fn (): string => 'ok';

        $this->router->respond('GET', '/x', $callback);

        $this->assertSame($callback, $this->lastRoute()->callback);
    }
}
