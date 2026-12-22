# Jagua

**Expressive routes at compiled-router speed.**

[![Tests](https://github.com/matecat/jagua/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/matecat/jagua/actions/workflows/tests.yml)
[![License](https://img.shields.io/packagist/l/matecat/jagua.svg)](https://packagist.org/packages/matecat/jagua)
[![Packagist](https://img.shields.io/packagist/v/matecat/jagua.svg)](https://packagist.org/packages/matecat/jagua)
[![Installs](https://img.shields.io/packagist/dt/matecat/jagua.svg)](https://packagist.org/packages/matecat/jagua/stats)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=matecat_jagua)
[![Coverage](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua&metric=coverage)](https://sonarcloud.io/summary/new_code?id=matecat_jagua)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fmatecat%2Fjagua%2Fmaster)](https://dashboard.stryker-mutator.io/reports/github.com/matecat/jagua/master)
[![Reliability Rating](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=matecat_jagua)
[![Maintainability Rating](https://sonarcloud.io/api/project_badges/measure?project=matecat_jagua&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=matecat_jagua)

```php
$router->get('/posts/[i:id]', [PostController::class, 'show']);
$router->respond(path: '!@^/api', callback: [SessionMiddleware::class, 'start']); // every path except /api
```

With its [route cache](#route-cache), Jagua builds the router and dispatches a PHP-FPM request in about 10 µs,
even with 1,000 routes. Without the cache, the same request takes 805 µs. The route cache is a PHP file that
holds the whole route table. OPcache keeps it in memory, so each request loads the routes and skips the route
file.

On PHP-FPM, this puts Jagua within 0.06 ms of FastRoute's cache, the fastest PHP-FPM router in
[benchmark tests 3 to 7](BENCHMARKS.md#router-dispatch-performance-test-dynamic-routes), measured with
[php-router-benchmark](https://github.com/follestad/php-router-benchmark).

Jagua routes can also match a path by exclusion or by a full regular expression:

- `!@^/api` matches every path except `/api`;
- `@\.(json|csv)$` matches every path that ends in `.json` or `.csv`.

Closures work as callbacks too. One closure route, middleware included, makes the cache run the route file on
every request. A request with 1,000 routes then takes 347 µs, still about 2x faster than without the cache. For
the full speed, give every route a `[Class::class, 'method']` or `'Class::method'` callback.

Jagua runs on its own or inside a PSR-15 middleware stack. PSR-15 is the PHP standard for request handlers and
middleware. The [`matecat/jagua-psr-http`](https://github.com/matecat/jagua-psr-http) package turns Jagua into a
PSR-15 request handler. It takes a PSR-7 request, returns a PSR-7 response, and builds it with any PSR-17
factory. PSR-7 defines the request and response objects; PSR-17 defines the factories that create them. Its
routes point at handler classes by name, so the route cache skips the route file. A route that wraps a closure
loses that: the route file runs again on every request.

Jagua is the maintained successor of [klein/klein](https://github.com/klein/klein.php) for PHP 8.3+, formerly
published as `matecat/klein`. It runs MateCat in production.

## Overview

This repository is a fork of the original project, created to restore active maintenance and modernize the codebase.
We use this library in production and have committed to keeping it up to date and compatible with current PHP versions.
The primary goal of this fork is to enable and support PHP 8.3 while preserving the original project's spirit and API where possible.

## Getting started

1. PHP >= 8.3 is required
2. Install Jagua using [Composer](#composer-installation) (recommended) or manually
3. Setup [URL rewriting](https://gist.github.com/874000) so that all requests are handled by **index.php**
4. (Optional) Enable [OPcache](https://www.php.net/manual/en/book.opcache.php) for good measure
5. (Optional) For the fastest PHP-FPM setup, turn on the [route cache](#route-cache) and give every route a
   [cacheable callback](#cacheable-callbacks). The examples below use closures to stay short.

## Composer Installation

1. Get [Composer](http://getcomposer.org/)
2. Require Jagua with `php composer.phar require matecat/jagua`
3. Add the following to your application's main PHP file: `require 'vendor/autoload.php';`

## Example

*Hello World* - Obligatory hello world example

```php
<?php
require_once __DIR__ . '/vendor/autoload.php';

$router = new \Matecat\Jagua\Router();

$router->respond('GET', '/hello-world', function () {
    return 'Hello World!';
});

$router->dispatch();
```

*Example 1* - Respond to all requests

```php
// A route with no path ('*') runs on every request. It is middleware: when no other
// route matches, the body is still sent, but the status is 404.
$router->respond(callback: function () {
    return 'All the things';
});
```

*Example 2* - Named parameters

```php
$router->respond(path: '/[:name]', callback: function ($request) {
    return 'Hello ' . $request->name;
});
```

*Example 3* - So RESTful!

HTTP methods are case-sensitive (RFC 9110, section 9.1). A route accepts only the uppercase
names: `respond('get', ...)` throws `InvalidArgumentException`, and a request sent with the
method `get` matches no `GET` route. Pass a `Matecat\Jagua\HttpMethod` case as the method: the case
is always right, and the IDE and PHPStan flag a typo such as `HttpMethod::GETT`.

```php
use Matecat\Jagua\HttpMethod;

$router->respond(method: HttpMethod::GET, path: '/posts', callback: $callback);
$router->respond(HttpMethod::POST, '/posts', $callback);
$router->respond(HttpMethod::PUT, '/posts/[i:id]', $callback);
$router->respond(HttpMethod::DELETE, '/posts/[i:id]', $callback);
$router->respond(HttpMethod::OPTIONS, null, $callback); // null path = '*' (middleware)

// To match multiple request methods:
$router->respond([HttpMethod::POST, HttpMethod::GET], $route, $callback);

// A plain uppercase string works too, alone or mixed with cases
$router->respond('GET', '/about', $callback);
$router->respond([HttpMethod::PUT, 'PATCH'], '/posts/[i:id]', $callback);

// Or you might want to handle the requests in the same place
$router->respond(path: '/posts/[create|edit:action]?/[i:id]?', callback: function ($request, $response) {
    switch ($request->action) {
        //
    }
});
```

*Example 4* - Sending objects / files

```php
$router->respond(path: '/report.[xml|csv|json:format]?', callback: function ($request, $response) use ($report) {
    // Get the format or fallback to JSON as the default
    switch ($request->param('format', 'json')) {
        case 'xml':
            $response->header('Content-Type', 'application/xml')->body(toXml($report)); // your own function
            break;
        case 'csv':
            $response->header('Content-Type', 'text/csv')->body(toCsv($report)); // your own function
            break;
        default:
            $response->json($report);
    }
});

$router->respond(path: '/report/latest', callback: function ($request, $response, $service) {
    $response->file('/tmp/cached_report.zip');
});
```

*Example 5* - All together

```php
// Handle exceptions => flash the message and redirect to the referrer
$router->onError(function ($router, $err_msg) {
    $router->service()->flash($err_msg);
    $router->service()->back();
});

// $app stores lazy services, e.g. if you don't want to
// open a database connection on every request
$router->app()->register('db', function () {
    return new PDO($dsn, $user, $password);
});

$router->respond('POST', '/users/[i:id]/edit', function ($request, $response, $service, $app) {
    // Quickly validate input parameters
    $service->validateParam('username', 'Please enter a valid username')->isLen(5, 64)->isChars('a-zA-Z0-9-');
    $service->validateParam('password')->notNull();

    $app->db->query($sql); // etc.

    // Add view properties
    $service->title = 'foo';

    $service->render('myview.phtml');
});

// myview.phtml:
<title><?php echo $this->escape($this->title) ?></title>
```

*Example 6* - HTTP errors

```php
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Router;

// Answer a 404 or a 405 with JSON. On a 405 the Allow header is already set.
$router->onHttpError(function (int $code, Router $router, HttpExceptionInterface $e) {
    $router->response()->json([
        'error' => $code,
        'allowed' => $e->getAllowedMethods(), // e.g. ['GET', 'POST'] on a 405, [] otherwise
    ]);
});
```

## Route namespaces

```php
$router->with('/users', function () use ($router) {

    $router->respond('GET', '/?', function ($request, $response) {
        // Show all users
    });

    $router->respond('GET', '/[:id]', function ($request, $response) {
        // Show a single user
    });

});

foreach(array('projects', 'posts') as $controller) {
    // Include all routes defined in a file under a given namespace
    $router->with("/$controller", "controllers/$controller.php");
}
```

Included files are run in the scope of the router (`$router`) so all Router
methods/properties can be accessed with `$this`

_Example file for: "controllers/projects.php"_
```php
// Routes to "/projects/?"
$this->respond('GET', '/?', function ($request, $response) {
    // Show all projects
});
```

## Lazy services

Services can be stored **lazily**, meaning that they are only instantiated on
first use.

``` php
<?php
$router->app()->register('lazyDb', function () {
    $db = new stdClass();
    $db->name = 'foo';
    return $db;
});

$router->respond('GET', '/posts', function ($request, $response, $service, $app) {
    // $db is initialised on first use
    // all subsequent calls will use the same instance
    return $app->lazyDb->name;
});
```

## Validators

To add a custom validator use `addValidator($method, $callback)`

```php
$service->addValidator('hex', function ($str) {
    return preg_match('/^[0-9a-f]++$/i', $str);
});
```

You can validate parameters using `is<$method>()` or `not<$method>()`, e.g.

```php
$service->validateParam('key')->isHex();
```

Or you can validate any string using the same flow..

```php
$service->validate($username)->isLen(4,16);
```

Validation methods are chainable, and a custom exception message can be specified for if/when validation fails

```php
$service->validateParam('key', 'The key was invalid')->isHex()->isLen(32);
```

## Routing

**[** *match_type* **:** *param_name* **]**

Some examples

    *                    // Match all request URIs
    [i]                  // Match an integer
    [i:id]               // Match an integer as 'id'
    [a:action]           // Match alphanumeric characters as 'action'
    [h:key]              // Match hexadecimal characters as 'key'
    [:action]            // Match anything up to the next / or end of the URI as 'action'
    [create|edit:action] // Match either 'create' or 'edit' as 'action'
    [*]                  // Catch all (lazy)
    [*:trailing]         // Catch all as 'trailing' (lazy)
    [**:trailing]        // Catch all (possessive - will match the rest of the URI)
    .[:format]?          // Match an optional parameter 'format' - a / or . before the block is also optional

Some more complicated examples

    /posts/[*:title][i:id]     // Matches "/posts/this-is-a-title-123"
    /output.[xml|json:format]? // Matches "/output", "output.xml", "output.json"
    /[:controller]?/[:action]? // Matches the typical /controller/action format

**Note** - one route answers a request: the first one, in registration
order, whose path and method match. Register the more specific route first
(`/users/new` before `/users/[:name]`). A route can hand the request to the
next matching route with `$router->skipThis()`.

Middleware is different: it runs on every request it matches, before the
route, wherever it is registered. Among middleware, the registration order
holds. Use it for logic shared by many routes, such as user authentication or
view layouts. A negated route (the `!` operator, described just below) is
middleware too. Middleware never answers the request: a URI that only
middleware matches, `*` or negated, answers 404 after it ran.
To run code after the route, use `afterDispatch()`. As a basic example, the
following code wraps the other routes with a header and a footer:

```php
$router->middleware(function ($request, $response, $service) { $service->render('header.phtml'); });
$router->afterDispatch(function (Router $router) { $router->service()->render('footer.phtml'); });
//other routes
```

`middleware($callback)` is the same as `respond(path: '*', callback: $callback)`.

```php
// A guard for every URI under /admin
$router->with('/admin', function ($router) {
    $router->middleware(function ($request, $response) { /* check the session */ });
    $router->respond('GET', '/users', $callback);
});
```

Routes automatically match the entire request URI. If you need to match
only a part of the request URI or use a custom regular expression, use the `@` operator. If you need to
negate a route, use the `!` operator

```php
// Match all requests that end with '.json' or '.csv'
$router->respond(path: '@\.(json|csv)$', ...

// Match all requests that _don't_ start with /admin
$router->respond(path: '!@^/admin/', ...
```

A custom regex route (`@...`) is a plain route, so it answers only when it is
the first route that matches; a negated route (`!...`) is middleware.

`Router::match()`, `MatchResult` and `Router::routeSource()` are public for
[matecat/jagua-psr-http](https://github.com/matecat/jagua-psr-http) only: they
are marked `@internal` and are not part of the API for Jagua applications,
which get the same information from `dispatch()` and `$request->paramsNamed()`.

## Lazy callbacks

A route callback can give its class by name: `[UserController::class, 'show']`. This is a lazy
callback, and the method can be static or not. Jagua loads and builds the class only when the
route runs, so registering many routes does not load their classes.

By default, a static method (`__callStatic()` included) is called as it is. For any other method
(`__call()` included), Jagua builds the class with no constructor arguments and calls the method
with the callback arguments:

```php
final class UserController
{
    public function show(Request $request, Response $response): void
    {
        $response->json(['id' => $request->id]);
    }
}

$router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
$router->get('/users/[i:id]', [UserController::class, 'show']); // the HTTP method helpers and middleware() take it too
```

A class or a method that does not exist, a method that is not public (unless `__callStatic()` or
`__call()` takes the call), an abstract method, or a non-static method of a class PHP cannot build
(abstract, an enum, a constructor that is not public) throws `InvalidCallableException` when the
route runs, and the `onError()` handlers get it.

Jagua checks visibility as code outside any class would, for every callback it takes: route
callbacks, middleware, `with()`, `onError()`, `onHttpError()`, `afterDispatch()` and the lazy
callback factory. A method that is not public goes to `__call()` or `__callStatic()` when the class
has one. Otherwise the registration throws `InvalidCallableException`; a lazy callback throws when the
route runs. A protected method is not public even when a `Router` subclass registers it:
`[$this, 'handler']` or `[self::class, 'handler']` with a protected `handler()` throws. Hand it over
as a closure from inside the class: `$this->handler(...)`.

`setLazyCallbackFactory()` decides how the lazy callbacks are built and called. The factory gets the
class, the method and the callback arguments (`$request`, `$response`, `$service`, `$app`,
`$router`), and what it returns is handled like the return value of a callback. It is read when the
route runs, so you can set it before or after the routes, and `setLazyCallbackFactory(null)` restores
the default. A factory that is a method must be public, or taken by `__call()` or `__callStatic()`. A method that `Router` code could call, such as a protected
method of a `Router` subclass, throws `InvalidCallableException`; any other method that is not public
fails the `?callable` parameter type, and PHP throws `TypeError`.

```php
// A DI container builds the classes
$router->setLazyCallbackFactory(
    fn(string $class, string $method, array $args) => $container->get($class)->$method(...$args)
);

// The callback arguments go to the constructor, and a base class runs the action
$router->setLazyCallbackFactory(function (string $class, string $method, array $args) {
    $controller = new $class(...$args);
    $controller->respond($method);
});
```

Any other callable works as a callback too, such as an object method, a first-class callable or
an invokable object. These are not lazy: Jagua does not build the object.

```php
$controller = new UserController();
$router->get('/users/[i:id]', [$controller, 'show']);
$router->get('/users/[i:id]/show', $controller->show(...));
$router->get('/users', new ListUsers()); // a class with __invoke()
```

## Route cache

Under PHP-FPM every request builds a new `Router` and registers every route again. The route cache
writes the route table to a PHP file that OPcache keeps in memory. A request that loads the file skips
the route file, and each route is built only when a request hits it.

```php
$router = new Router();
$router->onError($handler); // calls made here run on every request, with or without the cache
if (!$router->useRouteCache('/var/cache/app/jagua-routes-' . BUILD_ID . '.php')) {
    require __DIR__ . '/routes.php';
}
$router->dispatch();
```

```php
// routes.php: route registrations only, cacheable and closure routes in any order
$router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
$router->post('/users', [UserController::class, 'create'], name: 'user.create');
$router->with('/admin', __DIR__ . '/admin-routes.php');
```

`useRouteCache()` must be called before the first `respond()`. It returns:

- `false` when the file is missing or not valid. The route file runs as without the cache, and the
  first `match()` (so the first `dispatch()`) writes the file. A file that exists but is ignored is
  logged as a notice with the reason.
- `true` when the file holds only cacheable routes. The route file does not run.
- `false` when the file holds a closure route or a setup call (see below). The route file runs again:
  each call with a cacheable callback is checked against the file and skipped, and each closure route
  is registered at its original place. This is the replay.

Measured with OPcache on and JIT off, for a full request (new `Router`, routes, one `dispatch()`):

| Routes | Without the cache | Cache, route file skipped | Cache with one closure route (replay) |
|-------:|------------------:|--------------------------:|--------------------------------------:|
|    351 |            288 us |                     10 us |                                130 us |
|   1000 |            805 us |                     10 us |                                347 us |

### Deploys and route changes

Jagua never checks whether the routes changed. Put something in the file name that every deploy
changes, such as the build id or the commit hash: a deploy then writes a new file. Any other route
change needs the cache dropped: delete the file and reload the web server gracefully (PHP-FPM, or
Apache with mod_php), or call `Router::clearRouteCache($file)` from a request that the pool serves.
`useRouteCache()` does not check that the file exists before it loads it, to save a stat on every
request. With `opcache.validate_timestamps=0`, the usual production setting, OPcache keeps serving a
deleted file until the reload. `clearRouteCache()` run from the CLI deletes
the file but drops it only from the CLI's own OPcache: reload the web server after it. A hotfix that
removes a route, and does none of these, keeps serving that route.

`clearRouteCache()` returns `true` when the file is gone, which does not mean the pool dropped its copy.
When `opcache.restrict_api` keeps the calling script out, OPcache keeps its copy: the call logs a
warning to the logger it gets (`error_log()` by default), and only a reload drops the old routes. A
request in flight during a clear can also write the old table again. Prefer a new file name; else
clear again once the old workers have drained.

When a route file runs with a file written for other routes, Jagua throws
`RouteCacheStaleException` at the `respond()` call that differs, or at the first `match()` when the
route file made fewer calls. The message names both routes and says to delete the file. A route file
that registers no route at all, with a file that holds only cacheable routes, looks like a skipped one,
so it is not checked: the old routes stay. Use a new file name, or clear the cache, when a deploy
removes every route. With a file that needs the route file to run (closure routes or setup calls), the
first `match()` throws instead.

### Cacheable callbacks

A route is cacheable when its callback is a lazy callback (`[UserController::class, 'show']`), a
`'Class::method'` string or a function name. A closure, `[$object, 'method']` or an invokable object
cannot be stored in the file. One such route, middleware included, makes every request run the route
file (the replay column above). Use lazy callbacks to keep the skip.

### Route names

Give the name as an argument: `respond(..., name: 'user')`, and the same for `get()`, `post()` and
the other HTTP method helpers. `respond()` returns nothing, because a skipped route is never built.
`getPathFor('user')` builds only that route.

### The route file

- The route file must register the same routes on every request.
- Put every route in the route file. A `respond()` made after `useRouteCache()` returned `true` throws
  `RouteCacheStaleException` with a "Route cache misuse" message, which says to move the route into
  the route file. An app that runs the route file whatever `useRouteCache()` returns stays correct and
  pays the replay cost.
- Keep only route registrations and setup calls made on every request in the route file. Everything
  else goes before `useRouteCache()`, because a skipped route file does not run it: functions or
  classes it declares, `app()->register()`, `service()` validators, `define()`, headers.
- A route registered after the first `match()` is not in the file. Jagua deletes the file and logs a
  notice, so such an app writes the file again on every request and gets no gain from it. Requests that
  run between the first `match()` writing the file and the late `respond()` removing it can load it,
  and for them the late route answers 404. A request that stops in between (a timeout, a fatal error)
  never removes the file: the late route then answers 404 for every request until the cache is cleared.
  Clear it, and move the route into the route file.

### Setup calls

A route file skipped by the cache would lose its `onError()`, `onHttpError()`, `afterDispatch()` and
`setLazyCallbackFactory()` calls. When the route file makes one of them while the routes are recorded,
the file remembers it, and `useRouteCache()` returns `false` so that the route file runs again (the
replay). Make these calls before `useRouteCache()` to keep the skip.

`routeCacheState()` says what the cache did for the request, as a `RouteCacheState` case: `Off` (no
`useRouteCache()`), `Record`, `Warm` (route file skipped), `ReplayClosures` or `ReplaySetup`. Log it or
check it in a health check to see a replay you did not expect.

### Errors

- Every route cache error is a `RouteCacheException` (`RouteCacheStaleException` extends it). It is
  a deploy error to fix, not a condition to catch: `dispatch()` and `handle()` never hand it to the
  `onError()` handlers, and the response code is 500.
- Jagua lists `RouteCacheException` in `exceptions.uncheckedExceptionClasses` of its `phpstan.neon`.
  An app that uses PHPStan's checked exceptions should do the same.
- A file that cannot be written (the directory is missing or not writable, the disk is full) never
  throws. The request is served without the cache, and a warning goes to the PSR-3 logger set with
  `setLogger()`, or to `error_log()` without one.

### A custom route factory

A custom `AbstractRouteFactory` works with the cache when it builds the same path and name for the
same inputs. A factory that adds a `/v1` prefix to every path works. A factory whose output changes
between requests makes the cached route throw `RouteCacheException` when it is built.

### `routes()`

`routes()` builds every cached route, so it costs as much as registering the routes without the
cache. `dispatch()` and `getPathFor()` do not call it.

### The cache file

- The file is PHP code that Jagua includes. Keep it outside the web root, in a directory that only
  the app user can write, never in `/tmp` or `sys_get_temp_dir()`. The path must be absolute.
- **Security:** a route file that registers routes depending on the request (the host, a role, an
  environment value, the URI) is frozen by whoever sends the first request, often a health check.
  The cache may then serve routes meant for others. Use one cache file per variant, with the variant
  taken from an allowlist, never from a raw header such as `Host`.
- The cache needs OPcache to pay off at scale. Without it PHP parses and compiles the cache file on every
  request, and that cost grows with the number of routes faster than registering them does. The gain is
  large with few routes and shrinks as they grow: it disappears at about 500 routes, and past that the
  cache is slower than registering the routes. Measured with OPcache off, for a full request:

  | Routes | Without the cache | With the cache |
  |-------:|------------------:|---------------:|
  |     10 |            150 us |          25 us |
  |    100 |            278 us |         152 us |
  |    500 |            732 us |         729 us |
  |   1000 |           1292 us |        1492 us |
  |   2000 |           2594 us |        3089 us |
- OPcache caches a new file only once it is older than `opcache.file_update_protection` (2 seconds by
  default), so the first requests after a deploy may parse and compile it.
- In worker mode (RoadRunner, Swoole, FrankenPHP) the `Router` is built once, and the cache brings
  nothing.

## Views

You can send properties to the view by assigning them
to the `$service` object, or by using the second arg of `$service->render()`

```php
$service->render('myview.phtml', array('title' => 'My View'));

// Or just: $service->title = 'My View';
```

*myview.phtml*

```html
<title><?php echo $this->escape($this->title) ?></title>
```

Views are compiled and run in the scope of `$service` so all service methods can be accessed with `$this`

```php
$this->render('partial.html')           // Render partials
$this->sharedData()->get('myvar')       // Access stored service variables
echo $this->request->query(array('page' => 2))   // The current URI with a modified query string
```

## API

Below is a list of the public methods in the common classes you will most likely use. For the full signatures and
the exceptions they throw, see the docblocks in `src/Jagua/`.

```php
$router->
    respond($method = null, $path = '*', $callback = null, $name = null)  // Add a route; returns nothing
                                                    // $method: an HttpMethod case, an uppercase name, or a list of them
                                                    // $callback: a callable, or a lazy callback: [SomeClass::class, 'method']
                                                    // $name: the route name, for getPathFor()
    setLazyCallbackFactory($factory)                // Build and call the lazy callbacks: $factory($class, $method, $args); null for the default
    get($path = '*', $callback = null, $name = null) // Same as respond('GET', ...); also post, put, delete, head, options, patch
    middleware($callback, $method = null)           // Add a callback that runs before the route, on every request it matches (respond($method, '*', $callback))
    with($namespace, $routes)                       // Add the routes of a callable or of a file under a namespace
    match($uri, $method)                            // Return the MatchResult of a request: middleware, routes, params; runs nothing
    dispatch($request = null, $response = null, $send_response = true, $capture = Router::DISPATCH_NO_CAPTURE) // Run the matching routes
    handle($request, $response = null)              // Run the matching routes and return the response; sends nothing,
                                                    // unless a callback calls send() or file()
    routes()                                        // Return the route collection, named routes keyed by name
    getPathFor($route_name, $params = null, $flatten_regex = true) // Build the path of a named route
    useRouteCache($file)                            // Load the route cache file; true: skip the route file (see Route cache)
    routeCacheState()                               // What the route cache did: a RouteCacheState case
    Router::clearRouteCache($file, $logger = null)  // Delete the route cache file; false when it is still there
    setLogger($logger)                              // The PSR-3 logger for the route cache warnings and notices
    request()                                       // Return the request
    response()                                      // Return the response
    service()                                       // Return the service provider
    app()                                           // Return the app
    onError($callback)                              // Handle an exception: callback($router, $message, $exception_class, $exception)
    onHttpError($callback)                          // Handle an HTTP error: callback($code, $router, $http_exception)
    afterDispatch($callback)                        // Run a callback after the dispatch: callback($router)
    skipThis()                                      // Hand the request to the next matching route
    skipRemaining()                                 // Run no more routes for this request
    abort($code = null)                             // Stop the dispatch; with $code, answer with that HTTP error

// Route callbacks receive, in order:
//     $request, $response, $service, $app, $router
// A Route passed to onHttpError() gets the same args, and no exception. On a 405 the Allow header is set.
// dispatch() capture modes, for the route output (echo):
//     Router::DISPATCH_NO_CAPTURE (default; no buffer: the output goes out before the headers),
//     DISPATCH_CAPTURE_AND_RETURN, DISPATCH_CAPTURE_AND_REPLACE,
//     DISPATCH_CAPTURE_AND_PREPEND (the output goes out after the headers), DISPATCH_CAPTURE_AND_APPEND

$request->
    Request::createFromGlobals()        // Build a request from $_GET, $_POST, $_COOKIE, $_SERVER and $_FILES
    id($hash = true)                    // Get a unique ID for the request
    paramsGet()                         // Return the GET parameter collection (read-only, like the six below)
    paramsPost()                        // Return the POST parameter collection
    paramsNamed()                       // Return the named parameter collection
    withParamsNamed($params)            // Return a copy of the request whose named params are $params
    cookies()                           // Return the cookies collection
    server()                            // Return the server collection
    headers()                           // Return the headers collection
    files()                             // Return the files collection
    attributes()                        // Return the mutable bag for values computed while handling the request
    body()                              // Get the request body
    params()                            // Return all parameters (cookies, GET, POST, named; the last one wins)
    params($mask = null, $fill_with_nulls = true)   // Return the parameters in the mask array - extract() friendly
    param($key, $default = null)        // Get a request parameter (named, post, get, cookie)
    isSecure()                          // Was the request sent via HTTPS?
    ip()                                // Get the request IP
    userAgent()                         // Get the request user agent
    uri()                               // Get the request URI
    pathname()                          // Get the request pathname
    httpMethod()                        // Get the request method
    httpMethod($is)                     // Check the request method, i.e. httpMethod('post') => true (case-insensitive)
    query($key, $value = null)          // Return the current URI with $key set to $value in its query string
    query($arr)                         // Return the current URI with the entries of $arr set in its query string
    <param>                             // Get a request parameter; assigning one throws ReadOnlyCollectionException

$response->
    protocolVersion($protocol_version = null)       // Get the protocol version, or set it to the passed value
    body($body = null)                              // Get the response body's content, or set it to the passed value
    status()                                        // Get the response's status object
    headers()                                       // Return the headers collection
    cookies()                                       // Return the cookies collection
    code($code = null)                              // Return the HTTP response code, or set it to the passed value
    prepend($content)                               // Prepend a string to the response body
    append($content)                                // Append a string to the response body
    isLocked()                                      // Check if the response is locked
    requireUnlocked()                               // Require that a response is unlocked
    lock()                                          // Lock the response from further modification
    unlock()                                        // Unlock the response
    sendHeaders($cookies_also = true, $override = false)  // Send the HTTP response headers (and the cookies)
    sendCookies($override = false)                  // Send the HTTP response cookies
    sendBody()                                      // Send the response body's content
    send($override = false)                         // Send the response and lock it
    isSent()                                        // Check if the response has been sent
    chunk($str = null)                              // Stream: the first call sends the headers and locks the response; each call sends the body and $str now
    isChunked()                                     // Check if chunk() has started streaming
    header($key, $value)                            // Set a response header
    cookie($key, $value = null, $expiry = 0)        // Set a cookie ($expiry 0: session cookie; null: 30 days); also $path, $domain, $secure, $httponly, $samesite
    cookie($key, '', time() - 3600)                 // Remove a cookie
    noCache()                                       // Tell the browser not to cache the response
    redirect($url, $code = 302)                     // Redirect to the specified URL and lock the response
    dump($obj)                                      // Dump an object
    file($path, $filename = null, $mimetype = null) // Send a file
    json($object, $jsonp_prefix = null)             // Send an object as JSON or JSONP by providing padding prefix

$service->
    sharedData()                                    // Return the shared data collection
    startSession()                                  // Start a session and return its ID
    flash($msg, $type = 'info', $params = array())  // Set a flash message
    flashInfo($msg, $params = array())              // Set an 'info' flash message
    flashes($type = null)                           // Retrieve and clears all flashes of $type
    markdown($str, $args = array())                 // Return a string formatted with markdown (the input is HTML-escaped)
    escape($str, $flags = ENT_QUOTES)               // Escape a string
    refresh()                                       // Redirect to the current URL
    back()                                          // Redirect to the referer
    layout($layout = null)                          // Get the view layout, or set it to the passed value
    yieldView()                                     // Call inside the layout to render the view content
    render($view, $data = array())                  // Render a view or partial (in the scope of $service)
    partial($view, $data = array())                 // Render a partial without a layout (in the scope of $service)
    addValidator($method, $callback)                // Add a custom validator method
    validate($string, $err = null)                  // Validate a string (with a custom error message)
    validateParam($param, $err = null)              // Validate a param
    <property>                                      // Get / Set a shared data value

$app->
    register($name, $closure)                       // Register a lazy service: built on first use, then shared
    <name>                                          // Get a registered service
    <name>($arg1, ...)                              // Same, the first time builds it with the args (passed as one array)

$validator->
    notNull()                           // The string must not be null or empty
    isLen($length)                      // The string must be the exact length
    isLen($min, $max)                   // The string must be between $min and $max length (inclusive)
    isInt()                             // Check for a valid integer
    isFloat()                           // Check for a valid float/decimal
    isEmail()                           // Check for a valid email
    isUrl()                             // Check for a valid URL
    isIp()                              // Check for a valid IP
    isRemoteIp()                        // Check for a valid public IP (no private or reserved range)
    isAlpha()                           // Check for a-z (case insensitive)
    isAlnum()                           // Check for alphanumeric characters
    contains($needle)                   // Check if the string contains $needle
    isChars($chars)                     // Validate against a character list
    isRegex($pattern)                   // Validate against a regular expression, delimiters and modifiers included: isRegex('/^a/i')
    notRegex($pattern)                  // The string must not match the regular expression
    is<Validator>()                     // Validate against a custom validator
    not<Validator>()                    // The validator can't match
    <Validator>()                       // Alias for is<Validator>()
```

## Unit Testing

Unit tests are a crucial part of developing a routing engine such as Jagua.
Added features or bug-fixes can have adverse effects that are hard to find
without a lot of testing, hence the importance of unit testing.

This project uses [PHPUnit](https://github.com/sebastianbergmann/phpunit/) as
its unit testing framework.

The tests all live in `/tests` and each test extends an abstract class
`AbstractJaguaTestCase`

To test the project, simply run `php composer.phar install` to download
a common version of PHPUnit with composer and run the tests from the main
directory with `./vendor/bin/phpunit`

## Contributing

See the [contributing guide](CONTRIBUTING.md) for more info

## More information

See the original project's [wiki](https://github.com/klein/klein.php/wiki) for more information (written for klein 2.x)

## Maintainer

- [Domenico Lupinetti](https://github.com/Ostico)

## Credits

Jagua started as a fork of [klein.php](https://github.com/klein/klein.php), created by
[Chris O'Hara](https://github.com/chriso) and refactored for version 2 by
[Trevor N. Suarez](https://github.com/Rican7). Thanks to them and to every klein.php contributor.

## License

(MIT License)

Copyright (c) 2010 Chris O'Hara <cohara87@gmail.com>

Copyright (c) 2025-2026 Domenico Lupinetti <ostico@gmail.com>

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
