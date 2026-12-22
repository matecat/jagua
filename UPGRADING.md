# Jagua Upgrade Guide

## 4.0.2 to 4.0.3

4.0.1 and 4.0.2 were withdrawn: 4.0.3 is the first stable 4.x release. This whole section also applies when you come
from 3.x, from a 4.0.0 alpha or from 4.0.1. From 4.0.2, the last two parts are already done.

### `json()` prepares the response and does not send it

`dispatch()` sends the response after the routes. Two cases fail without an error. Search for them first.

**1. `exit` or `die` after `json()`.** The script stops before `dispatch()` sends anything, and the client gets an
empty 200.

```php
// Before
$response->code(404)->json(['error' => 'Not found']);
exit;

// 4.0.3
$response->code(404)->json(['error' => 'Not found'])->send();
exit;
```

**2. Middleware that refuses a request with `json()` and returns.** The matching route still runs, as before, but its
answer now replaces the refusal: the client gets the protected data, with the 401 code. Before, the refusal was already
sent. Throw an exception, so that the route does not run:

```php
// Before
$router->respond(callback: function ($request, $response) {
    if (!isLoggedIn($request)) {
        $response->code(401)->json(['error' => 'Log in first']);
    }
});

// 4.0.3: an onHttpError() handler writes the JSON
$router->respond(callback: function ($request, $response) {
    if (!isLoggedIn($request)) {
        throw HttpException::createFromCode(401);
    }
});
```

Then check these cases:

- `json()` followed by `skipRemaining()` or `abort()`: the code can become a 404, as after `body()`. In a route, use
  `return`. In middleware, throw.
- Code that calls `json()` outside `dispatch()`, on the response `handle()` returns, or in a `dispatch()` called with
  `send_response: false`, calls `send()` after it.
- An `onError()` handler that calls `json()` and does not return `true` sends nothing: the exception leaves.
- `isSent()` and `isLocked()` are `false` after `json()`. A check such as `if (!$response->isLocked())` no longer
  tells that something answered already: throw an exception there, or call `send()` or `lock()` after `json()`.
- A second `json()` replaces the first, and the status code stays. With several `onHttpError()` handlers that call
  `json()`, the one added first answers, because it runs last.
- A string a route returns after `json()` is added to the JSON.
- The capture modes treat the JSON as any other body. `DISPATCH_CAPTURE_AND_REPLACE` replaces it with the output, even
  an empty one; `DISPATCH_CAPTURE_AND_APPEND` puts the output after it; `DISPATCH_CAPTURE_AND_RETURN` returns the
  output without it. By default, what a route writes with `echo` goes out before it.
- Under PHP-FPM the client now waits for the code that runs after `json()`. Call `send()` after `json()` to answer
  before that work.

### Exceptions leave without the `UnhandledException` wrapper

An exception that no `onError()` handler handled leaves `dispatch()` or `handle()` with its own type and code. The
class `UnhandledException` is removed.

```php
// Before
try {
    $router->dispatch();
} catch (UnhandledException $e) {
    report($e->getPrevious());
}

// 4.0.3
try {
    $router->dispatch();
} catch (Throwable $e) {
    report($e);
}
```

PHP does not check the class name in a `catch`: a `catch (UnhandledException $e)` left in the code catches nothing.

With a router that runs inside a route of another router, the exceptions of the inner one reach the outer one with
their type: an HTTP exception goes to the outer `onHttpError()` handlers, and a `skipThis()` or `skipRemaining()` called
in an inner `onHttpError()` handler or `afterDispatch()` callback acts on the outer routes. A call in an inner
`onError()` handler already did.

### `onError()` takes a callable only

A string that is not callable throws `TypeError` at registration. Define a function before you give its name to
`onError()`. For a redirect, use a closure:

```php
// Before
$router->onError('/error-page');

// 4.0.3
$router->onError(function ($router, $message) {
    $router->service()->flash($message);
    $router->response()->redirect('/error-page');

    return true;
});
```

### An `onError()` handler returns `true` when it handled the exception

With any other value, or none, the exception leaves `dispatch()` or `handle()` after the handler: a handler that only
logs no longer hides it.

```php
// Before
$router->onError(function ($router, $message) {
    $router->response()->code(503)->json(['error' => $message]);
});

// 4.0.3
$router->onError(function ($router, $message) {
    $router->response()->code(503)->json(['error' => $message]);

    return true;
});
```

- Add `return true;` to each handler that answers the request, also after `back()` or `redirect()`. 4.0.1 and older
  ignore the returned value, so you can do it before the update.
- To let another exception leave, throw it from the handler, as before.
- The after dispatch callbacks run after the handler only when the exception is handled.
- The response code is 500 when the handler starts, unless the response is locked. A handler that sets no code now
  sends a 500, not a 200. To send another code, set it in the handler.

### Route methods take a class name

`respond()`, `get()`, `post()`, `put()`, `delete()`, `patch()`, `options()` and `head()` take a string that is not
callable and has no `::`, such as a class name.

- A `Router` subclass that overrides one of these methods must add `string` to the type of `$callback`. Without it PHP
  stops with a fatal error when it loads the class:

  ```php
  // Before
  public function get(string $path = '*', callable|array|null $callback = null, ?string $name = null): void

  // 4.0.3
  public function get(string $path = '*', callable|array|string|null $callback = null, ?string $name = null): void
  ```

- A mistyped function name no longer fails at registration: the route throws `InvalidCallableException` when it runs.
- A `'Class::method'` string that is not callable throws `InvalidCallableException` at registration, not `TypeError`:
  change a `catch (TypeError)` around these calls.
- A function name in the route cache whose function no longer exists fails when the route runs, not in `match()`.

## 4.0.0-alpha2 to 4.0.0

4.0.0 checks every callback as code outside any class would, when it is registered: route callbacks,
middleware, `with()`, `onError()`, `onHttpError()` and `afterDispatch()`. Before, Jagua called them
from inside `Router`, so a protected method of a `Router` subclass ran.

- A `Router` subclass that registers one of its protected or private methods as an array or a
  `'Class::method'` string now gets `InvalidCallableException`. When the class has `__call()` or
  `__callStatic()`, the callback goes there instead. Hand the method over as a closure:

  ```php
  // 4.0.0-alpha2
  $this->onError([$this, 'handleError']);

  // 4.0.0
  $this->onError($this->handleError(...));
  ```

- `$route->callback` is a closure for every callback, not only for lazy callbacks, and a custom
  `AbstractRouteFactory::build()` gets that closure. A closure passed in stays the same object.
- Middleware runs before every other route, wherever it is registered. Before, it ran in
  registration order with the routes, so middleware registered after the routes ran after the
  route. Code that must run after the route moves to `afterDispatch()`:

  ```php
  // 4.0.0-alpha2: the footer is middleware registered after the routes
  $router->middleware(function ($request, $response, $service) { $service->render('footer.phtml'); });

  // 4.0.0
  $router->afterDispatch(function (Router $router) { $router->service()->render('footer.phtml'); });
  ```

  `afterDispatch()` callbacks also run on a 404 or a 405, after the error handlers.

  Two more effects of the new order:

  - Middleware no longer sees the params a route captured, or what the route wrote to the response.
    Code that reads them, such as an output filter or a header that depends on the body, moves to
    `afterDispatch()`.
  - `skipRemaining()` in a route no longer stops middleware registered after it: that middleware has
    already run. `skipRemaining()` in middleware stops every route, wherever the route is registered.

- Route callbacks, middleware, lazy callbacks and a `Route` passed to `onHttpError()` get five args.
  `$matched` and `$methods_matched` are gone. An `onHttpError()` callable gets the exception third,
  and on a 405 it holds the methods the URI allows:

  ```php
  // 4.0.0-alpha2
  $router->onHttpError(function ($code, $router, $matched, $methods_matched, $exception) {
      $router->response()->json(['allowed' => $methods_matched]);
  });

  // 4.0.0
  $router->onHttpError(function ($code, $router, $exception) {
      $router->response()->json(['allowed' => $exception->getAllowedMethods()]);
  });
  ```

  `getAllowedMethods()` is on `HttpExceptionInterface`; it returns `[]` for any HTTP error but a 405
  the router built. The `Allow` header of a 405 is set before the handlers run, as before.
- A negated route no longer answers the request. A URI that only negated routes match answers 404
  after they ran, as with `*` middleware. Before, it answered 200. To answer such URIs, add a real
  route, such as a catch-all `[*:path]` registered last.
- `count_match` is gone. Drop the `$count_match` param from a custom `AbstractRouteFactory::build()`
  and from every `new Route(...)` call: `$name` is now the fifth param. Read `!$route->isMiddleware`
  where you read `$route->countMatch`. Middleware is a route whose path is `*` or negated; for
  middleware limited to a path prefix, register `middleware()` inside `with()`:

  ```php
  // 4.0.0-alpha2
  new Route($callback, '/users', 'GET', '', true, 'users');

  // 4.0.0
  new Route($callback, '/users', 'GET', '', 'users');
  ```

- The data a request arrives with is read-only. `paramsGet()`, `paramsPost()`, `paramsNamed()`,
  `cookies()`, `server()`, `headers()` and `files()` return a `ReadOnlyDataCollection`: `get()`,
  `exists()`, `all()`, `keys()`, iteration, `count()` and array or property reads work as before, and
  the public `values` array holds every value. `set()`, `replace()`, `merge()`, `remove()` and `clear()`
  are gone, and an array or property write throws `ReadOnlyCollectionException`. Assigning or unsetting
  a param on the request (`$request->name = 'x'`, `unset($request->name)`) throws it too. A value that
  code computes while it handles the request, such as a flag a middleware sets for a later one, goes
  into the new `attributes()` bag. `param()` and `params()` do not read it:

  ```php
  // 4.0.0-alpha2
  $request->paramsNamed()->set('skip_layout', true);
  if ($request->param('skip_layout')) { /* ... */ }

  // 4.0.0
  $request->attributes()->set('skip_layout', true);
  if ($request->attributes()->get('skip_layout')) { /* ... */ }
  ```

  To build a request with other data, such as in a test, pass the data to the constructor:
  `new Request($get, $post, $cookies, $server, $files, $body)`, and add named params with
  `withParamsNamed()`, which returns a copy:

  ```php
  // 4.0.0-alpha2
  $request->paramsNamed()->set('id', 7);

  // 4.0.0
  $request = $request->withParamsNamed(['id' => 7]);

  // 4.0.0: the array replaces every named param, so pass the ones to keep
  $request = $request->withParamsNamed(['id' => 7] + $request->paramsNamed()->all());
  ```

  The headers of a request come from the server vars (`HTTP_*` and `CONTENT_*`); `userAgent()` reads
  only the `User-Agent` header, so the `USER_AGENT` key that code could set on `headers()` is no
  longer read. A subclass of `Request` that reads its collection properties gets a
  `ReadOnlyDataCollection`, and the private `$headerSource` property is gone. A subclass that
  overrides `__set()` or `__unset()` declares `: void`, and one that declares its
  own `$attributes` property renames it: `Request` now has a protected `$attributes` property. A
  subclass that overrides `__clone()` declares `: void` and calls `parent::__clone()`, which gives the
  clone its own `attributes()` bag.

- The router gives the request a new named params collection for each matching route. Code that keeps
  the collection of `paramsNamed()` across routes, such as middleware, reads `paramsNamed()` again to
  see the params of a later route.
- `ReadOnlyDataCollection` is `final`, so a test cannot mock it. A test that stubs `headers()`, or any
  other collection of the request, returns a real collection. A `HeaderDataCollection` no longer fits:
  `headers()` returns a `ReadOnlyDataCollection`, and its keys are header names (`Content-Type`):

  ```php
  // 4.0.0-alpha2
  $headers = $this->createMock(HeaderDataCollection::class);
  $headers->method('get')->willReturn('application/json');
  $request->method('headers')->willReturn($headers);

  // 4.0.0
  $request->method('headers')->willReturn(new ReadOnlyDataCollection(['Content-Type' => 'application/json']));
  ```

- `DataCollection::keys()` with a mask returns a list. Code that read the indexes of the result, which
  were the indexes of `array_keys()`, reads the keys as a list.
- `json_encode()` of a `DataCollection` gives its values as a JSON object, not `{}`. An empty collection still gives
  `{}`, and keys 0 to n give `{"0":"a","1":"b"}`, never a JSON array.
- `ServerDataCollection` is removed. Code that built one to stand for the server vars, such as a test
  that stubs `server()`, builds a `ReadOnlyDataCollection` instead, or passes the vars to the `Request`
  constructor. Replace `ServerDataCollection::hasPrefix($string, $prefix)` with
  `str_starts_with($string, $prefix)`:

  ```php
  // 4.0.0-alpha2
  $request->method('server')->willReturn(new ServerDataCollection(['REQUEST_URI' => '/ping']));

  // 4.0.0
  $request->method('server')->willReturn(new ReadOnlyDataCollection(['REQUEST_URI' => '/ping']));
  ```

- `new HeaderDataCollection($array)` keeps the keys as given. Code that built one from server vars
  passes them through `normalize()` first:

  ```php
  // 4.0.0-alpha2
  $headers = new HeaderDataCollection($_SERVER);

  // 4.0.0
  $headers = new HeaderDataCollection(HeaderDataCollection::normalize($_SERVER));
  ```

- A subclass of `Request` that read the protected `$id` property calls `id()`: the property is gone. One
  that overrides `id()` declares the return type `string`, not `?string`.
  `id(false)` gives the last 13 hex chars of `id()`, so code that calls `id(false)` and later `id()`
  gets 40 chars from the second call; it calls `id(false)` again for the short form.
- `App`, `HttpStatus`, `ResponseCookie`, `ServiceProvider`, `Validator`, `Route`, `RouteFactory`,
  `RouteRegexCompiler`, `HeaderDataCollection`, `ResponseCookieDataCollection`, `RouteCollection` and
  every exception except `HttpException` and `RouteCacheException` are `final`. A class that extended
  one of them wraps it instead. A route factory extends `AbstractRouteFactory`, an `App` subclass that
  held state registers it as a service, and a test that mocked `HttpStatus` passes a real one:

  ```php
  // 4.0.0-alpha2
  class V1RouteFactory extends RouteFactory
  {
      public function build(callable $callback, ?string $path = Route::STAR_PATH,
          string|array|null $method = null, ?string $name = null): Route
      {
          return parent::build($callback, '/v1' . $path, $method, $name);
      }
  }

  $status = $this->createMock(HttpStatus::class);
  $status->expects($this->once())->method('setCode')->with(500);
  $response->method('status')->willReturn($status);

  // 4.0.0
  class V1RouteFactory extends AbstractRouteFactory
  {
      public function build(callable $callback, ?string $path = Route::STAR_PATH,
          string|array|null $method = null, ?string $name = null): Route
      {
          return $this->newRoute($callback, '/v1' . $path, $method, $name);
      }
  }

  $status = new HttpStatus(200);
  $response->method('status')->willReturn($status);
  // ... run the controller ...
  $this->assertSame(500, $status->getCode());
  ```

- `dispatch()` with `DISPATCH_NO_CAPTURE`, the default, opens no output buffer when it sends the
  response and the request is not HEAD: what a route or an `afterDispatch()` callback writes with
  `echo` goes out at once, before the status code, the headers and the body of the response. In
  4.0.0-alpha2 the default kept that output and sent it after the headers, as
  `DISPATCH_CAPTURE_AND_PREPEND` does. What changes when a route echoes:

  - unless the server keeps the output in its buffer (`output_buffering` in `php.ini`), PHP sends
    its own headers with the first byte, and `send()` then skips the status code, the headers and
    the cookies of the response without an error;
  - an exception that leaves `dispatch()` no longer discards the output: the client has it already;
  - a buffer the route leaves open stays open after `dispatch()`; the body goes into it, and PHP
    closes it at the end of the request.

  With `send_response` false, or for a HEAD request, nothing changes. An application whose routes
  echo before they set the status code, a header or a cookie passes
  `DISPATCH_CAPTURE_AND_PREPEND`, which keeps the 4.0.0-alpha2 behavior:

  ```php
  // 4.0.0-alpha2
  $router->dispatch();

  // 4.0.0, for routes that echo before they set the status code, a header or a cookie
  $router->dispatch(capture: Router::DISPATCH_CAPTURE_AND_PREPEND);
  ```

- `Router` has three new public methods. A `Router` subclass that defines its own `match()`,
  `handle()` or `routeSource()` method must rename it, or match the new signature:

  ```php
  public function match(string $uri, string $method): MatchResult
  public function handle(Request $request, ?AbstractResponse $response = null): AbstractResponse
  public function routeSource(int $ordinal): string|array|null
  ```

- `respond()`, the HTTP method helpers such as `get()` and `post()`, and `middleware()` return `void`.
  Before, they returned the `Route` they built. A route loaded from the route cache is never built, so
  a returned `Route` would exist without the cache and be missing with it. Give the name with the
  `name:` argument, and read the routes through `routes()` or `match()`:

  ```php
  // 4.0.0-alpha2
  $router->get('/posts/[i:id]', $callback)->setName('post');

  // 4.0.0
  $router->get('/posts/[i:id]', $callback, name: 'post');
  ```

  A `Router` subclass that overrides one of these methods declares `: void`, for example
  `middleware(callable|array $callback, HttpMethod|string|array|null $method = null): void`.

## 4.0.0-alpha1 to 4.0.0-alpha2

4.0.0-alpha2 adds lazy callbacks (`[SomeClass::class, 'method']`) and `Router::setLazyCallbackFactory()`.
Two changes can break code that extends or inspects the router:

- `respond()`, `get()`, `post()`, `put()`, `delete()`, `patch()`, `head()` and `options()` declare
  their callback as `callable|array|null`, and `middleware()` as `callable|array`. A subclass of
  `Router` that overrides one of them with `?callable` or `callable` no longer compiles: PHP refuses
  a parameter type narrower than the parent's. Widen the override to the new type:

  ```php
  // 4.0.0-alpha1
  public function get(string $path = Route::STAR_PATH, ?callable $callback = null): Route

  // 4.0.0-alpha2
  public function get(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
  ```

- A route registered with `[SomeClass::class, 'staticMethod']` is a lazy callback, so
  `$route->callback` is a closure, not the array. Code that reads the array back from the route must
  keep its own copy. With the default factory the static method runs as before.

## 3.x to 4.0.0-alpha1

### Rename to Jagua

The project is renamed to Jagua. It is the same router under new names:

| 3.x | 4.0.0-alpha1 |
|---|---|
| Package `matecat/klein` | Package `matecat/jagua` |
| Namespace `Klein\` | Namespace `Matecat\Jagua\` |
| Main class `Klein\Klein` | Main class `Matecat\Jagua\Router` |
| `Klein\Exceptions\KleinExceptionInterface` | `Matecat\Jagua\Exceptions\JaguaExceptionInterface` |

The package `matecat/klein` stays on Packagist with its 3.x versions. It is abandoned in favour of
`matecat/jagua`.

To migrate:

1. Swap the package:

   ```bash
   composer remove matecat/klein && composer require matecat/jagua:^4.0
   ```

2. Rename the main class first, then the namespace prefix. The order matters: `Klein\Klein` must
   become `Matecat\Jagua\Router` before the generic `Klein\` rule runs. The rules rewrite `Klein\`
   only where it starts a name (`use Klein\Request`, `\Klein\Request`), so `Acme\Klein\Foo` stays.
   They also rewrite class names in strings that double the backslash (`'Klein\\Klein'` becomes
   `'Matecat\\Jagua\\Router'`, and `'Acme\\Klein\\Foo'` stays). In a grouped import they change only
   the prefix: rename `Klein` inside the braces to `Router` by hand, and keep its alias, so
   `use Klein\{Klein as K, Request};` becomes `use Matecat\Jagua\{Router as K, Request};`.
   Run this from the project root, and adapt the directories to your layout:

   ```bash
   find src tests -name '*.php' -print0 | xargs -0 perl -pi -e \
     's/(?<!\w)(?<!\w\\)(?<!\w\\\\)Klein(\\\\?)Klein\b/Matecat${1}Jagua${1}Router/g; s/(?<!\w)(?<!\w\\)(?<!\w\\\\)Klein(\\\\?)/Matecat${1}Jagua${1}/g; s/\bKleinExceptionInterface\b/JaguaExceptionInterface/g'
   ```

3. Update the bare class uses that have no namespace prefix, such as `new Klein(`, `Klein::DISPATCH_NO_CAPTURE`,
   `extends Klein` and `Klein $klein` type hints. This one-liner covers the first two; fix the others by hand:

   ```bash
   find src tests -name '*.php' -print0 | xargs -0 perl -pi -e 's/\bnew Klein\(/new Router(/g; s/\bKlein::/Router::/g'
   ```

4. Check that every file that uses `Router` imports `Matecat\Jagua\Router`, then run your tests.

### Behavior Changes

The route index is now `Matecat\Jagua\Routes\FilterRefineRouteIndex` (Route FRP Algorithm), the only one.
Dispatch runs one route per request: the first one, in registration order, whose path and method
match. The middleware runs with it. Before, with `RadixRouteIndex`, every route of the selected
radix bucket with a path match ran; with the 3.4.0 opt-in `FilterRefineRouteIndex`, every route
whose path and method match ran.

A route is middleware when its path is `*` or negated (`!/admin`, `!@^/admin`). A `*` route
registered inside `with()` runs only for the URIs under the namespace.
`Router::middleware($callback, $method = null)` registers it; it is the same as
`respond($method, '*', $callback)`, and `respond(null, '*', ...)` keeps working. Every middleware whose path and method match runs, in
registration order with the route: middleware registered before the routes runs before the route,
and middleware registered after them runs after it. Middleware with path `*` alone is no match:
the request answers 404 after it ran. A negated route that runs counts as a match. A custom regex
route (`@...`) is a route like the others, not middleware, and so is `/*`: as in klein.php, it
matches only the URI `/*`. A route built with `count_match` false by a custom route factory runs
like middleware: it does not take the place of the route that answers.

```php
$router->middleware(function ($request, $response) {
    $response->header('X-Frame-Options', 'DENY');
});

$router->with('/admin', function ($router) {
    $router->middleware(function ($request, $response, $service, $app, $router) {
        // runs for every URI under /admin, before the route
    });
    $router->respond('GET', '/users', $callback);
});
```

What to check in an app:

- Two routes with the same path and method: only the first runs. Before, both ran. Merge the two
  callbacks, or register the shared part as middleware.
- Registration order decides, the literal prefix does not. With `GET /users/[:name]` registered
  before `GET /users/new`, `/users/new` ran the second route; now it runs the first. Register the
  more specific route first.
- A guard written as a route hides the routes registered after it. With `GET /api/[*:rest]` and
  `GET /api/v1/[:what]`, `/api/v1/jobs` ran only the second route; now it runs only the first.
  Write the guard as middleware, as in the `/admin` example above.
- A 405 can become a 200. With `GET /user/[:key]` and `PUT /user/metadata`, `GET /user/metadata`
  answered 405 with `Allow: PUT`; now the first route runs. Where it stays a 405, `Allow` lists
  the methods of every route whose path matches (`GET, PUT`), and so does an `OPTIONS` answer.
- A static route shields a param route only when it is registered first. If `GET /files/secret`
  answers 403 while `GET /files/[:name]` serves files, `/files/secret` ran only the static route;
  now it runs the one registered first. Register `/files/secret` first.
- A GET route answers HEAD too. With `GET /x` registered before `HEAD /x`, a `HEAD /x` request
  ran both routes, and the headers of the HEAD route won; now it runs only the GET route. Register
  the HEAD route first.
- A route can hand the request to the next matching route with `$router->skipThis()`. Before, the
  other routes of the bucket ran anyway; now the next route whose path and method match runs in
  its place. `$router` is the fifth argument of a route callback:

  ```php
  $router->respond('GET', '/users/[:name]', function ($request, $response, $service, $app, $router) {
      if ($request->param('name') === 'new') {
          $router->skipThis();
      }
      // ...
  });
  ```

  The route that calls `skipThis()` is not counted as a match, so a lone match answers 404.
  `skipRemaining()` is unchanged: the route that calls it is not counted as a match either.

The new index changes two more things:

- A route whose path does not compile throws at dispatch on the URIs where the filter keeps it as
  a candidate. Before, it threw on the URIs whose bucket walk reached its bucket.
- `FilterRefineRouteIndex` is `final` and implements no interface. `Router` calls its
  `findPossibleRoutes()` and `getCatchAllRoute()`, both keyed by registration ordinal.

`Request` builds its headers on the first `headers()` call. The protected `Request::$headers` is
now `?HeaderDataCollection` and stays `null` until then. A subclass that reads `$this->headers`
must call `$this->headers()` instead, and the constructor no longer sets it. The headers still
come from the server vars given to the constructor. A clone made before the first `headers()`
call builds its own headers; before, it shared them with the original.

`Route::$hash` and the methods deprecated in 3.4.0, `Route::setRouteMatchedAgainstUri()`,
`getRegexMatchingParams()` and `routeMatchedAgainstUri()`, are removed. Dispatch keeps the
match state per call and never read them. Use `spl_object_id($route)` where a route needs an id.

`dispatch()` no longer keys the named routes by their name; `Router::routes()` and `getPathFor()`
do it on their first call after a route is added or named. Read named routes through `routes()`,
as before. Code that kept the collection given to the constructor and read a name from it after a
dispatch must call `prepareNamed()` on it first. `routes()` and `getPathFor()` now declare
`DuplicateRouteNameException`, so two routes with one name fail at the first name lookup, often
inside a request. To fail at startup, call `$router->routes()` once after registering the routes.
A `routes()` call keys only the routes added since the last call, so `routes()` and `getPathFor()`
may run between `respond()` calls at little cost. Since 4.0.0 a route is named when it is built,
with the `name:` argument of `respond()`, and its name cannot change.

A key given by `RouteCollection::set()`, `replace()`, `merge()` with string keys or a hard
`merge()` now lasts only until the next `routes()` or `prepareNamed()` call, which keys every
route by its name, or by its object hash when unnamed. Before, such a key could survive that
call. Name the route with the `name:` argument of `respond()` and look it up by that name. `getPathFor()` now finds a
route by its name only and throws `OutOfBoundsException` for the object hash of an unnamed route.
`merge()` and `replace()` now convert a callable into a `Route`, as `set()` does, and throw a
`TypeError` for any other value. A `RouteCollection` subclass that overrides `set()` or
`replace()` is no longer called by `addRoute()` or `prepareNamed()`.

`respond()` no longer adds the route to the route collection; `Router::routes()` adds the routes
registered since its last call. Read the routes through `routes()`, as before. Code that kept the
collection, given to the constructor or returned by an earlier `routes()` call, and read it
directly must call `$router->routes()` first. Code that adds routes to a kept collection reference
and relies on their order in `routes()` must call `$router->routes()->addRoute()` instead, so the
`respond()` routes registered before are merged first. A `RouteCollection` subclass that overrides
`add()` to see every route no longer sees the `respond()` routes: override `merge()` to see them
when `routes()` runs, or read the routes through `routes()`. An `addRoute()` override sees them
only when `merge()` adds them one by one, which it does once the name keys are built. The
collection cannot refuse a route: `respond()` gives it to the route index first, and dispatch
reads the index. To check or change each route as it is registered, give the `Router` an
`AbstractRouteFactory` whose `build()` does it.

Route methods are case-sensitive, like the request method since 3.2.0. `respond()` and
`new Route()` accept only the uppercase names: `respond('get', '/posts', $cb)` and
`respond(['GET', 'post'], ...)` throw `InvalidArgumentException` ("Invalid HTTP method: get (methods
are case-sensitive)"). Before, Jagua uppercased them. Write `respond('GET', '/posts', $cb)`.

A `Router` subclass that overrides `respond()` must declare `HttpMethod|string|array|null $method`:
the old `string|array|null` is a fatal error. A subclass that defines its own `middleware()` method
must rename it or match
`middleware(callable $callback, HttpMethod|string|array|null $method = null): Route`.

`Route::NULL_PATH_VALUE` is renamed `Route::STAR_PATH`, with no alias. The value is still `'*'`.
Replace `Route::NULL_PATH_VALUE` with `Route::STAR_PATH`.

`Router::skipNext()` is removed, with `DispatchHaltedException::SKIP_NEXT`, `getNumberOfSkips()` and
`setNumberOfSkips()`. Only the first matching route runs, so it could skip only middleware, by
position, or the route that should answer. Replace it:

- to let the next matching route answer, call `skipThis()`;
- to stop the routes and middleware registered after, call `skipRemaining()`;
- to answer an error, call `abort($code)`;
- to skip one later middleware, set a flag the middleware reads, for example
  `$request->attributes()->set('skip_layout', true)`.

An `onHttpError()` handler that calls `redirect()`, `send()` or `lock()` now leaves the
response locked. Before, `dispatch()` unlocked it after the handlers. Code that runs later,
such as an `afterDispatch()` callback, can no longer call `body()`, `code()`, `append()` or
`prepend()` on it: they throw `LockedResponseException`, which goes to the `onError()`
handlers. `header()` still works. Check `isLocked()` before changing the response.

`Response::chunk()` now streams the response. The first call checks the open output buffers,
sends the status code and the headers, closes the buffers the stream does not keep, writes
their content, then locks the response. Every call writes what is left of the body, then the
string it gets, and flushes.
It writes no chunk framing and no longer sets `Transfer-Encoding: chunked`: the web server
frames the body. To migrate:

- set the status code and the headers before the first `chunk()` call; after it, `code()`,
  `body()`, `append()`, `prepend()` and `file()` throw `LockedResponseException`;
- send each piece with `$response->chunk($piece)`, or `echo` it and call `$response->chunk()`
  to flush;
- end the stream with `$response->send()`, or let `dispatch()` end it;
- read `$response->isChunked()` instead of `$response->chunked`, which is now protected; only
  `chunk()` sets it;
- in a subclass of `AbstractResponse` that overrides `chunk()`, accept `?string $str = null`:
  the string argument moved from `Response::chunk()`, which is removed, to
  `AbstractResponse::chunk()`;
- check that the web server does not buffer the body: with nginx, send the header
  `X-Accel-Buffering: no`;
- to compress the stream, use `zlib.output_compression`, or open `ob_start('ob_gzhandler')`
  before any other buffer: `chunk()` keeps that bottom buffer open and flushes it after every
  piece, so the client gets one gzip stream;
- close any other buffer that has a handler before the first `chunk()` call: a buffer above
  the bottom one whose handler changes the content, or that was opened without
  `PHP_OUTPUT_HANDLER_REMOVABLE`, makes `chunk()` throw `UnstreamableOutputException` before it
  sends anything; an `ob_gzhandler` buffer above the bottom that has compressed nothing yet is
  closed, and the stream goes out uncompressed;
- `chunk()` streams only when `dispatch()` sends the response, the capture mode is
  `DISPATCH_NO_CAPTURE` or `DISPATCH_CAPTURE_AND_PREPEND`, and the request is not HEAD;
  otherwise it locks the response and its pieces are output like any `echo`:
  `DISPATCH_CAPTURE_AND_RETURN` returns them, `DISPATCH_CAPTURE_AND_REPLACE` and
  `DISPATCH_CAPTURE_AND_APPEND` make them the body, which stays locked, as any mode does with
  `send_response` false, and a HEAD request drops them; while `dispatch()` runs, `chunk()` follows
  the same rule on any response, whenever it was created;
- the headers and the cookies sent are the ones the response has at the first `chunk()` call,
  also when it does not stream: later changes are not sent (`code()` throws after it; the
  `HttpStatus` object `status()` returns can still be changed, as on any locked response);
- a middleware that calls `chunk()` opens the stream for the whole request: the routes that run
  after it can no longer change the status code, the headers or the body, a request that no
  route matches gets no 404 or 405, and a route that returns another response gets a
  `LockedResponseException`.

```php
$router->get('/export', function ($request, $response) {
    $response->header('Content-Type', 'text/plain; charset=UTF-8');
    $response->header('X-Accel-Buffering', 'no');
    foreach (exportRows() as $row) {
        $response->chunk($row . "\n");
    }
});
```

`sendHeaders()` keeps a status code set with `http_response_code()` or `header('HTTP/1.1 ...')`
when the application never chose the status on the response: it sends no status line, and from
then on `code()` reports PHP's status. The application chose the status when it called `code()`,
gave the constructor a code other than 200, or changed the object `status()` returns so that it
reads differently (`$response->status()->setCode(500)`). `status()->setCode(200)` on a response
still at 200 is no choice: call `code(200)` to send 200 whatever PHP's status is. A route that sets a status with `http_response_code()`
and does not `exit` now gets that status even when the server buffers the output; before, it
got 200. `sendHeaders()` reads PHP's status each time it runs, so a status set back to 200 with
`http_response_code(200)` is sent as 200. Code that relied on Jagua resetting such a status to 200
must call `code(200)`.

`dispatch()` without a capture mode (`DISPATCH_NO_CAPTURE`) now puts the output written with
`echo` before the response body, as `DISPATCH_CAPTURE_AND_PREPEND` does, so the status code and
the headers set on the response reach the client. Before, the output left first, and PHP sent
its own headers with it. To migrate:

- a route that echoes and also sets the body gets the output first, then the body, as before;
- code that read the output from its own buffer around `dispatch()`, with `send_response`
  false, now finds it in `$router->response()->body()`;
- when the response is locked, it keeps its body and the output goes after it, in the body
  `send()` writes before it ends the request under PHP-FPM, also with `send_response` false
  (`DISPATCH_CAPTURE_AND_RETURN` returns it);
- `DISPATCH_CAPTURE_AND_RETURN` now runs the `afterDispatch()` callbacks, and returns the
  output of every buffer the route left open, outermost first; `DISPATCH_CAPTURE_AND_REPLACE`
  and `DISPATCH_CAPTURE_AND_APPEND` keep it all too;
- a buffer the route left open closes through its handler, as PHP closes it at the end of the
  request: the output of `ob_start('strtoupper')` stays upper case in every capture mode; with
  `DISPATCH_NO_CAPTURE` and `DISPATCH_CAPTURE_AND_PREPEND` the body goes through the handler too,
  so `ob_start('ob_gzhandler')` left open by a route compresses the output and the body as one
  stream;
- a compression buffer the route left open that has compressed nothing yet closes without its
  handler when its output lands next to other bytes: with `DISPATCH_CAPTURE_AND_APPEND`,
  `DISPATCH_CAPTURE_AND_RETURN` and a locked response (an `onError()` page, for example), the
  output stays plain and no `Content-Encoding` header is sent; with
  `DISPATCH_CAPTURE_AND_REPLACE` the output is the whole body and is still compressed;
- when a buffer above the one `dispatch()` opened cannot be removed, or a route replaced that
  buffer with one that has a handler, `dispatch()` leaves the output in the buffers, writes the
  body after it, and PHP ends them;
- the `afterDispatch()` callbacks run before the output is captured, so their output follows the
  route's output and goes where it goes: before the body by default, into the returned string
  with `DISPATCH_CAPTURE_AND_RETURN`, nowhere for a HEAD request. Before, it left first.

`Response::cookie()` and `ResponseCookie` refuse a cookie that PHP's `setcookie()` cannot send.
They throw `InvalidArgumentException` for an empty name, a name with `=`, `,`, `;`, whitespace
or NUL, a path or a domain with `,`, `;`, whitespace or NUL, and an expiry later than
`ResponseCookie::MAX_EXPIRE` (the end of the year 9999). Before, `send()` threw a `ValueError`
for them. Validate or encode a cookie name that comes from input before you set it.

A route that returns another response now binds it to the services, so `back()`, `refresh()`
and `render()` work on the response that is sent. Code that kept using the replaced response
through the services must use the returned one.

`AbstractResponse::body()`, `code()` and `protocolVersion()` now declare `string|static`,
`int|static` and `string|static`, without `AbstractResponse`. A subclass that overrides one of
them must declare the same type, or a narrower one: PHP refuses the old
`AbstractResponse|string|static` with a fatal error. Callers need no change. Code that worked
around the old type for static analysis, with a cast or a `@phpstan-ignore` on `body()` or
`code()`, can drop it.

Some audit fixes change valid behavior; `CHANGELOG.md` gives the details:

- `Request::httpMethod()` overrides a POST only from the `X-HTTP-Method-Override` header or a POST
  or GET `_method` param, and only with a known method (M14).
- `params()` and `param()` give a GET or POST value priority over a cookie of the same name (M15).
- `markdown()` substitutes each `%` specifier on its own; with args, write a literal `%` as `%%`
  (M17).
- Two different routes with the same name throw `DuplicateRouteNameException` at the first
  `routes()` or `getPathFor()` call (L21).
- When an `onError()` handler throws, the response code is 500 unless the response is locked (L22).
- The route path `"!*"` throws `InvalidArgumentException` at registration; use `"*"` (L26).
- Cookies are sent with `SameSite=Lax`; pass `samesite: 'None'` (with `secure: true`) or
  `samesite: ''` (L28).
- `Validator::isLen()` counts UTF-8 characters (L29).
- `ServiceProvider::startSession()` returns the ID of a session already active (L31).
- `$` in a route matches only at the end of the URI: a URI ending with `"\n"` no longer matches a
  route that ends there.
- An optional param absent from the URI sets no named-param key: `param('x')` returns the GET or
  POST value, or the default, instead of `''`.

Coming from 3.3.x, also check: `Response::json()` throws for a JSON-P prefix that is not an
identifier path (H3); a `*` route inside `with()` now runs on the namespace and below it (H5);
`with()` loads a route file with `require`, so a file mounted twice that declares a function or a
class fails with "Cannot redeclare" (M8); an invalid custom regex route makes every dispatch throw
`RoutePathCompilationException` (M10); a negated route such as `!/login` is checked on every URI.

### Removals

`Matecat\Jagua\Tree\RadixRouteIndex`, deprecated in 3.4.0, and `Matecat\Jagua\Tree\IndexInterface` are removed, with
no way back to the radix dispatch. The index is `Matecat\Jagua\Routes\FilterRefineRouteIndex` (it was
`Matecat\Jagua\Tree\FilterRefineRouteIndex` in 3.4.0) and it is `final`. The fifth argument of the `Router`
constructor is now `?FilterRefineRouteIndex $routeIndex`; it was
`?RadixRouteIndex $radixRouteIndex`. Replace
`new Router(radixRouteIndex: new \Matecat\Jagua\Tree\FilterRefineRouteIndex())` with `new Router()`: the
named argument `radixRouteIndex:` fails with `Error: Unknown named parameter $radixRouteIndex`.
Give each `Router` its own index: two routers that share one also share their routes.

## 3.1.0 to 3.2.0

### Behavior Changes

- The request method is matched case-sensitively (RFC 9110, section 9.1). Up to 3.1.0 Klein
  compared it with `strcasecmp()`.
  - A request method `get` (raw `$_SERVER['REQUEST_METHOD']`, or a `Request` built by hand) runs no
    `GET` route and answers 404, or 405 when the path matches. The `OPTIONS` and `HEAD` handling
    reads the uppercase names only.
  - The method override (`X-HTTP-Method-Override` header, `_method` param) runs only when the
    request method is exactly `POST`. The override value itself is uppercased.
  - In 3.x the method given to `respond()` is still uppercased: `respond('get', ...)` registers a
    `GET` route. 4.0.0-alpha1 refuses it (see "3.x to 4.0.0-alpha1").
  - Apache answers 501 and nginx 400 to a lowercase method, so PHP never sees it behind them. A Go
    server such as FrankenPHP or RoadRunner passes it through: uppercase it before `dispatch()`
    if your clients send it, for example
    `$_SERVER['REQUEST_METHOD'] = strtoupper($_SERVER['REQUEST_METHOD']);`.
- The execution order of the route callbacks is no more guaranteed to be the same as the order in which they were registered when mixing catch all routes and routes with specified paths.
  - The `HeaderDataCollection` class now uses `ucwords()` sanitization
     Underscores are not allowed in the header field names since 
     nginx and Apache will silently drop HTTP headers with underscores 
     (which are perfectly valid, according to the HTTP standard). 
     This is done to prevent ambiguities when mapping headers to CGI variables, 
     as both dashes and underscores are mapped to underscores during that process.
  - Fields are now case-sensitive.
      
    Ex: 
```shell
    curl -H 'content-TOP: FooBar' -H 'content-type: application/json' https://localhost
    [
        'Host' => 'localhost',
        'User-Agent' => 'curl/8.5.0',
        'Accept' => '*/*',
        'content-TOP' => 'Fake',
        'content-type' => 'application/json',
    ] => 
    HeaderDataCollection::get('content-TOP') => NULL
    HeaderDataCollection::get('content-type') => NULL
    HeaderDataCollection::get('Content-Top') => 'FooBar'
    HeaderDataCollection::get('Content-Type') => 'application/json'
```

### Breaking Changes

- Renamed `Request::method` to `Request::httpMethod` to allow the Klein library to be mocked with PHPUnit >= 12
  - Because of PHPUnit decision to not allow methods named "method" to be mocked (it throws an Exception), we must introduce a big breaking change: https://github.com/sebastianbergmann/phpunit/issues/5415

## 2.1.1 to 2.1.2

### Interface Changes

- The `RoutePathCompilationException::createFromRoute()` method signature has changed to allow both `Exception` and `Throwable` types with dual support for PHP 5 and PHP 7
- The 4th parameter to the callbacks supported by `Klein#onError` will now be able to receive `Throwable` types under PHP 7


## 2.1.0 to 2.1.1

### Deprecations

- The `HeaderDataCollection::normalizeName()` method has been deprecated in favor of using new normalization options (via constant switches) and other more specific methods on the same class

### Interface Changes

- Three of the Klein internal callback attributes have changed both name and data structure. These attributes are protected, so the effect will only be felt by users that have extended and/or overwritten Klein's internal behaviors. The following changes were made:
    - `Klein#errorCallbacks` was renamed to `Klein#error_callbacks` and it's array data-structure was changed to use an `SplStack`
    - `Klein#httpErrorCallbacks` was renamed to `Klein#http_error_callbacks` and it's array data-structure was changed to use an `SplStack`
    - `Klein#afterFilterCallbacks` was renamed to `Klein#after_filter_callbacks` and it's array data-structure was changed to use an `SplQueue`
- `Validator#defaultAdded` was renamed to `Validator#default_added`


## 2.0.x to 2.1.0

### Deprecations

- Handling 404 and 405 errors with a specially registered route callback is now deprecated. It's now suggested to use Klein's new `onHttpError()` method instead.
- Autoloading the library with Composer no longer utilizes the PSR-0 spec. The composer autoloader now uses PSR-4.

### Interface Changes

- Some of the route callback params have changed. This will effect any route definitions with callbacks using the more advanced parameters.
    - The old params were (in order):
        - `Request $request`
        - `Response $response`
        - `Service $service`
        - `App $app`
        - `int $matched`
        - `array $methods_matched`
    - The new params are (in order):
        - `Request $request`
        - `Response $response`
        - `Service $service`
        - `App $app`
        - `Klein $klein`
        - `RouteCollection $matched`
        - `array $methods_matched`
- Non-match routes (routes that are wildcard and shouldn't consider as "matches") will no longer be considered as part of the "methods matched" array, since they aren't supposed to be matches in the first place
    - This may have implications for users that have created "match-all" OPTIONS method routes, as the OPTIONS method will no longer be considered a match.
    - If you'd like to conserve the old match behavior, you can simply mark the route as one that should be counted as a match with `$route->setCountMatch(true)`
