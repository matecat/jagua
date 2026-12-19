<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Callback;

use Closure;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Router;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

/**
 * Turns the callables given to Router into closures, and runs the lazy callbacks
 *
 * closureOrThrow() checks a callable as code outside any class sees it. callLazy() is the
 * default lazy callback factory: it runs [SomeClass::class, 'method'] when the route runs.
 *
 * @internal Router uses it; it is not part of the public API
 */
final class CallableResolver
{
    /**
     * The public methods that callLazy() checked, by class and method name: the closure that calls each one
     *
     * The closure of a static method is the method itself; the closure of any other method builds a new
     * instance on every call.
     *
     * @var array<string, array<string, Closure>>
     */
    private static array $publicMethods = [];

    /**
     * The class and the method of a lazy callback, [SomeClass::class, 'method'], or null for any other value
     *
     * Only the shape is checked: a full is_callable() would autoload the class. Router wraps the callback
     * by it, and the route cache stores the callback by it, so the two always agree on what is lazy.
     *
     * @param mixed $callback
     *
     * @return array{string, string}|null
     */
    public static function lazyParts(mixed $callback): ?array
    {
        if (is_array($callback) && is_callable($callback, true) && is_string($callback[0])) {
            return [$callback[0], $callback[1]];
        }

        return null;
    }

    /**
     * Runs a lazy callback: the default factory, used when Router::setLazyCallbackFactory() set none
     *
     * It calls a static method (or __callStatic()) statically, and builds the class with no
     * constructor args for any other method.
     *
     * @param string $class
     * @param string $method
     * @param array<mixed> $args The callback args
     *
     * @return mixed What the method returns
     * @throws InvalidCallableException When there is no such class or public method
     * @throws ReflectionException Declared by ReflectionMethod; not thrown, method_exists() is checked first
     */
    public static function callLazy(string $class, string $method, array $args): mixed
    {
        // A public method that an earlier call checked. A class and its methods never change, so the checks and
        // the reflection run once. A callback that failed is not kept, and the next call checks it again.
        $known = self::$publicMethods[$class][$method] ?? null;
        if ($known !== null) {
            return $known(...$args);
        }

        $lazyCallback = 'lazy callback ' . $class . '::' . $method;
        // PHP calls the static methods of a trait as it calls those of a class. class_exists() already ran
        // the autoloader, which declares a trait too
        if (!class_exists($class) && !trait_exists($class, false)) {
            throw new InvalidCallableException($lazyCallback . ' (class not found)');
        }
        $declared = method_exists($class, $method);
        $reflection = $declared ? new ReflectionMethod($class, $method) : null;
        if ($reflection === null || !$reflection->isPublic()) {
            // __callStatic(), or a scoped name such as 'ParentClass::method': as PHP calls them
            $closure = self::findPublicClosure([$class, $method]);
            if ($closure === null && method_exists($class, '__call') && !str_contains($method, '::')) {
                // __call(): as PHP calls the method on an instance. A scoped name is not a method name
                $closure = self::findPublicClosure([self::newLazyInstance($class, $lazyCallback), $method]);
            }
            if ($closure === null) {
                throw new InvalidCallableException(
                    $lazyCallback . ($declared ? ' (method not public)' : ' (method not found)')
                );
            }

            return $closure(...$args);
        }
        if ($reflection->isAbstract()) {
            throw new InvalidCallableException($lazyCallback . ' (method is abstract)');
        }
        // A call from this file keeps its strict_types; ReflectionMethod::invoke() would coerce the args
        if ($reflection->isStatic()) {
            $closure = self::$publicMethods[$class][$method] = $reflection->getClosure();

            return $closure(...$args);
        }
        // The first call checks that the class can be built. Every call builds its own instance
        $instance = self::newLazyInstance($class, $lazyCallback);
        self::$publicMethods[$class][$method] = static fn(mixed ...$args): mixed => (new $class())->$method(...$args);

        return $instance->$method(...$args);
    }

    /**
     * Returns a closure for a callable that PHP checked from the Router scope, checked again from outside any class
     *
     * A callable param type and is_callable() inside Router accept a protected method of a Router subclass.
     * The closure calls what code outside any class calls: __call() or __callStatic() for a method that is
     * not public. Calling the closure from Router code no longer reaches the protected method.
     *
     * @param callable $callable Checked by the caller in the Router scope; mixed here, where a callable
     *                           param type would check it from this class
     * @param string $kind What the callable is for, in the exception message: 'route callback'
     *
     * @throws InvalidCallableException When the callable is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public static function closureOrThrow(mixed $callable, string $kind): Closure
    {
        $closure = self::findPublicClosure($callable);
        if ($closure === null) {
            // Syntax only, called for $name: fills in 'Class::method' without checking visibility
            is_callable($callable, true, $name);
            throw new InvalidCallableException($kind . ' ' . $name . ' (method not public)');
        }

        return $closure;
    }

    /**
     * Returns whether Router code can call the string, as Router::onError() checks it with is_callable()
     *
     * Router code can call a protected method of a Router subclass, so a caller outside Router that finds
     * such a string callable hands it to closureOrThrow(), which refuses it. Checked from the scope of that
     * caller, the string would not be callable at all.
     *
     * @phpstan-assert-if-true callable-string $callable
     */
    public static function isCallableFromRouter(string $callable): bool
    {
        static $check = Closure::bind(static fn(string $callable): bool => is_callable($callable), null, Router::class);

        return $check($callable);
    }

    /**
     * Returns a closure for the callable, or null when code outside any class cannot call it
     *
     * PHP checks the visibility of a method from the code that calls it. Code inside Router can call the
     * protected methods of a Router subclass. It can also call the private methods of Router. This method
     * checks from outside any class. There, a method that is not public goes to __call() or __callStatic(),
     * when the class has one. Example: [MyRouter::class, 'secret'] gives null when secret() is protected
     * and MyRouter has no __callStatic().
     *
     * @param mixed $callable [class or object, method], 'Class::method', or a closure
     * @noinspection PhpClosureCanBeConvertedToFirstClassCallableInspection
     */
    private static function findPublicClosure(mixed $callable): ?Closure
    {
        // Any code can call a closure: skip the bind below, which every respond() of a closure would pay
        if ($callable instanceof Closure) {
            return $callable;
        }

        $resolve = Closure::bind(
            // Closure::fromCallable(): $callable(...) fails on scoped names such as 'Parent::method'
            static fn (mixed $callable): ?Closure => is_callable($callable) ? Closure::fromCallable($callable) : null,
            null,
            null
        );

        return $resolve($callable);
    }

    /**
     * Builds the class of a lazy callback with no constructor args
     *
     * @param class-string $class
     *
     * @throws InvalidCallableException When PHP cannot build the class: abstract, an enum, a constructor that
     *                                  is not public
     * @throws ReflectionException
     */
    private static function newLazyInstance(string $class, string $lazyCallback): object
    {
        if (!(new ReflectionClass($class))->isInstantiable()) {
            throw new InvalidCallableException($lazyCallback . ' (class not instantiable)');
        }

        return new $class();
    }
}
