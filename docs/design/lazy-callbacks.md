# Lazy callbacks and the lazy callback factory: design

Date: 2026-12-14.

## Intent

A route callback can give its class by name, `[UserController::class, 'edit']`, also when `edit` is not
static. Jagua loads and builds the class only when the route runs. This is a lazy callback. The name avoids
"controller", which is not a Jagua term, and `[$object, 'method']` is a class callback too. Two kinds of app
want it:

- Apps that wrap every route in a closure helper, so that a controller is built with the callback args and its
  action is called only when the route runs. With lazy callbacks they can drop the helper.
- New users, who expect `[Controller::class, 'action']` to work as in other PHP routers.

The change goes in before the 4.x API settles.

## Goals

- `respond()` accepts `[class-string, method]` for static and non-static methods.
- The class is not autoloaded and not built when the route is registered, only when it runs.
- An app can decide how the class is built and the method called: `Router::setLazyCallbackFactory()`.
- Without a factory, Jagua builds the class with no constructor args and passes the callback args to the
  method.

## Non-goals

- No DI container in Jagua. A PSR-11 container plugs in through the factory.
- No `'Controller@action'` string syntax.
- No change to the callback args or to how a callback's return value is handled.

## Anti-goals

- Registering a route must not autoload its controller: a large app registers hundreds of routes on every request.
- A callable that works today must keep working the same way (closures, `[$object, 'method']`,
  `'Class::staticMethod'`, first-class callables, invokable objects).

## Approaches

- **A. Callback args to the constructor.** Ties every controller constructor to Jagua's arguments, and an app
  whose controllers pick the action themselves would still need a wrapper around it. Rejected.
- **B. No-arg constructor, callback args to the method.** Simplest for new users; an app whose constructors need
  the args does not fit. Kept as the default of C.
- **C. A configurable lazy callback factory, B as the default.** Chosen: it covers both kinds of app, and a DI
  container uses the same hook.

## Design

### Registration

`Router::respond()` widens its third parameter to `callable|array|null $callback`. The HTTP method helpers
(`get()`, `post()`, `put()`, `delete()`, `patch()`, `head()`, `options()`) and `middleware()` widen theirs the
same way and forward the array to `respond()`. Before `is_callable()`, it checks for a lazy callback: an array
that `is_callable($callback, true)` accepts (only its shape is checked, so nothing is autoloaded) and whose first
element is a string. Such an array is never passed to a full `is_callable()`, because that autoloads the class.
An empty class or method name passes this check and fails when the route runs, like any missing class or method.
`respond()` replaces it with a closure that, when the route runs, calls the lazy callback factory with the class,
the method and the callback args. The route factory (`AbstractRouteFactory::build()`) and `Route` keep their
`callable` signatures: they get the closure.

Every lazy callback goes through the factory, a static method too. Any other array keeps the current path:
`[$object, 'method']` is callable, anything else throws `InvalidCallableException`.

### The factory

```php
public function setLazyCallbackFactory(?callable $factory): static
```

The factory is called as `$factory(string $class, string $method, array $args)`, where `$args` is the list of
the seven callback args (`$request`, `$response`, `$service`, `$app`, `$router`, `$matched`,
`$methodsMatched`). What it returns is handled as a callback's return value: an `AbstractResponse` replaces
the response, anything else is appended to the body. `null` restores the default factory.

The factory is read when the route runs, not when it is registered, so `setLazyCallbackFactory()` can be called
before or after `respond()`.

### The default factory

- A public static method is called statically: `$class::$method(...$args)`.
- A public non-static method is called on `new $class()`, built with no constructor args.
- A method that is missing or not public goes where PHP would send the call from outside the class:
  `__callStatic()`, or `__call()` on a new instance.
- A class that does not exist, or a method that is missing, not public with no magic method to take the call, or
  abstract, throws `InvalidCallableException` naming `Class::method`. It is thrown when the route runs, and it
  reaches the `onError()` handlers like any exception of a callback.

### Example: controllers that take the callback args

```php
$router->setLazyCallbackFactory(function (string $class, string $method, array $args) {
    /** @var BaseController $instance */
    $instance = new $class(...$args);
    $instance->respond($method);
});

$router->respond('GET', '/jobs/[i:id]', [JobController::class, 'show']);
```

No lock check around the action is needed: since 4.0.0-alpha1 only one route runs per request.

## Compatibility

- A subclass of `Router` that overrides `respond()` with `?callable $callback` no longer compiles, because its
  parameter is narrower than the parent's.
- `[UserController::class, 'staticMethod']` keeps working, through the default factory. Its route callback is
  now a closure, so `$route->callback` no longer returns the array.
- Before, `[UserController::class, 'edit']` with a non-static `edit` threw a `TypeError` in `respond()`.
