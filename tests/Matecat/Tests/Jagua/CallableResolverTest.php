<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Callback\CallableResolver;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Tests\Mocks\AbstractController;
use Matecat\Jagua\Tests\Mocks\UserController;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * CallableResolver turns callables into closures that code outside any class can call,
 * and runs the lazy callbacks, [SomeClass::class, 'method'], when no factory is set
 */
class CallableResolverTest extends TestCase
{
    /**
     * @throws Throwable
     */
    public function testAClosureComesBackAsItIs(): void
    {
        $closure = static fn(): string => 'ok';

        $this->assertSame($closure, CallableResolver::findPublicClosure($closure));
    }

    /**
     * @throws Throwable
     */
    public function testAPublicMethodBecomesAClosure(): void
    {
        $closure = CallableResolver::findPublicClosure([UserController::class, 'doubled']);

        $this->assertNotNull($closure);
        $this->assertSame(42, $closure(21));
    }

    /**
     * @throws Throwable
     */
    public function testAMethodThatIsNotPublicGivesNull(): void
    {
        $this->assertNull(CallableResolver::findPublicClosure([new UserController(), 'hidden']));
    }

    /**
     * @throws Throwable
     */
    public function testALazyStaticMethodRunsWithoutAnInstance(): void
    {
        $instances = UserController::$instances;

        $this->assertSame(42, CallableResolver::callLazy(UserController::class, 'doubled', [21]));
        $this->assertSame($instances, UserController::$instances);
    }

    /**
     * @throws Throwable
     */
    public function testALazyMethodThatIsNotStaticRunsOnANewInstance(): void
    {
        $instances = UserController::$instances;

        $this->assertSame('returned', CallableResolver::callLazy(UserController::class, 'named', []));
        $this->assertSame($instances + 1, UserController::$instances);
    }

    /**
     * @throws Throwable
     */
    public function testALazyMethodOfAClassThatCannotBeBuiltThrows(): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage(
            'lazy callback ' . AbstractController::class . '::show (class not instantiable)'
        );

        CallableResolver::callLazy(AbstractController::class, 'show', []);
    }
}
