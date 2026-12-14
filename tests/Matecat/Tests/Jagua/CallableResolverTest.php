<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Callback\CallableResolver;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Tests\Mocks\UserController;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * CallableResolver turns callables into closures that code outside any class can call.
 * LazyCallbackTest covers callLazy() through Router
 */
class CallableResolverTest extends TestCase
{
    /**
     * @throws Throwable
     */
    public function testAClosureComesBackAsItIs(): void
    {
        $closure = static fn(): string => 'ok';

        $this->assertSame($closure, CallableResolver::closureOrThrow($closure, 'route callback'));
    }

    /**
     * @throws Throwable
     */
    public function testAPublicMethodBecomesAClosure(): void
    {
        $closure = CallableResolver::closureOrThrow([UserController::class, 'doubled'], 'route callback');

        $this->assertSame(42, $closure(21));
    }

    /**
     * @throws Throwable
     */
    public function testAMethodThatIsNotPublicThrows(): void
    {
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage(
            'route callback ' . UserController::class . '::hidden (method not public)'
        );

        CallableResolver::closureOrThrow([new UserController(), 'hidden'], 'route callback');
    }
}
