# Klein Upgrade Guide

## 3.x to 4.0.0

### Behavior Changes

The default route index is now `Klein\Routes\FilterRefineRouteIndex` (Route FRP Algorithm).
Dispatch runs one route per request: the first one, in registration order, whose path and method
match. The middleware runs with it. Before, every route of the deepest radix bucket with a path
match ran.

A route is middleware when its path is `*` or negated (`!/admin`, `!@^/admin`). A `*` route
registered inside `with()` runs only for the URIs under the namespace.
`Klein::middleware($callback, $method = null)` registers it; it is the same as
`respond($method, '*', $callback)`, and `respond(null, '*', ...)` keeps working. Every middleware whose path and method match runs, in
registration order with the route: middleware registered before the routes runs before the route,
and middleware registered after them runs after it. Middleware with path `*` alone is no match:
the request answers 404 after it ran. A negated route that runs counts as a match. A custom regex
route (`@...`) is a route like the others, not middleware.

```php
$klein->middleware(function ($request, $response) {
    $response->header('X-Frame-Options', 'DENY');
});

$klein->with('/admin', function ($klein) {
    $klein->middleware(function ($request, $response, $service, $app, $klein) {
        // runs for every URI under /admin, before the route
    });
    $klein->respond('GET', '/users', $callback);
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
- A route can hand the request to the next matching route with `$klein->skipThis()`. Before, the
  other routes of the bucket ran anyway; now the next route whose path and method match runs in
  its place. `$klein` is the fifth argument of a route callback:

  ```php
  $klein->respond('GET', '/users/[:name]', function ($request, $response, $service, $app, $klein) {
      if ($request->param('name') === 'new') {
          $klein->skipThis();
      }
      // ...
  });
  ```

  The route that calls `skipThis()` is not counted as a match, so a lone match answers 404.
  `skipRemaining()` is unchanged: the route that calls it is not counted as a match either.

The new index changes two more things:

- A route whose path does not compile throws at dispatch on the URIs where the filter keeps it as
  a candidate. Before, it threw on the URIs whose bucket walk reached its bucket.
- `Klein` calls `findPossibleRoutesByPrefix()` on the default index and gets one bucket.
  `findPossibleRoutes()` returns the same candidates, keyed by registration order.

`Request` builds its headers on the first `headers()` call. The protected `Request::$headers` is
now `?HeaderDataCollection` and stays `null` until then. A subclass that reads `$this->headers`
must call `$this->headers()` instead, and the constructor no longer sets it. The headers still
come from the server vars given to the constructor. A clone made before the first `headers()`
call builds its own headers; before, it shared them with the original.

`Route::$hash` and the methods deprecated in 3.4.0, `Route::setRouteMatchedAgainstUri()`,
`getRegexMatchingParams()` and `routeMatchedAgainstUri()`, are removed. Dispatch keeps the
match state per call and never read them. Use `spl_object_id($route)` where a route needs an id.

`dispatch()` no longer keys the named routes by their name; `Klein::routes()` and `getPathFor()`
do it on their first call after a route is added or named. Read named routes through `routes()`,
as before. Code that kept the collection given to the constructor and read a name from it after a
dispatch must call `prepareNamed()` on it first. `routes()` and `getPathFor()` now declare
`DuplicateRouteNameException`, so two routes with one name fail at the first name lookup, often
inside a request. To fail at startup, call `$klein->routes()` once after registering the routes.
A `routes()` call keys only the routes added since the last call, so `routes()` and `getPathFor()`
may run between `respond()` calls at little cost. Renaming a route after a `routes()` call makes the
next call rebuild every key. A `Route` subclass must change the name only through
`parent::setName()`: a direct write to `$name` leaves the route under its old key.

A key given by `RouteCollection::set()`, `replace()`, `merge()` with string keys or a hard
`merge()` now lasts only until the next `routes()` or `prepareNamed()` call, which keys every
route by its name, or by its object hash when unnamed. Before, such a key could survive that
call. Name the route with `setName()` and look it up by that name. `getPathFor()` now finds a
route by its name only and throws `OutOfBoundsException` for the object hash of an unnamed route.
`merge()` and `replace()` now convert a callable into a `Route`, as `set()` does, and throw a
`TypeError` for any other value. A `RouteCollection` subclass that overrides `set()` or
`replace()` is no longer called by `addRoute()` or `prepareNamed()`.

`respond()` no longer adds the route to the route collection; `Klein::routes()` adds the routes
registered since its last call. Read the routes through `routes()`, as before. Code that kept the
collection, given to the constructor or returned by an earlier `routes()` call, and read it
directly must call `$klein->routes()` first. Code that adds routes to a kept collection reference
and relies on their order in `routes()` must call `$klein->routes()->addRoute()` instead, so the
`respond()` routes registered before are merged first. A `RouteCollection` subclass that overrides
`add()` to see every route no longer sees the `respond()` routes: override `merge()` instead, or
read the routes through `routes()`. An `addRoute()` override sees them only when `merge()` adds
them one by one, which it does once the name keys are built.

Route methods are case-sensitive, like the request method since 3.2.0. `respond()` and
`new Route()` accept only the uppercase names: `respond('get', '/posts', $cb)` and
`respond(['GET', 'post'], ...)` throw `InvalidArgumentException` ("Invalid HTTP method: get (methods
are case-sensitive)"). Before, Klein uppercased them. Write `respond('GET', '/posts', $cb)`.

`Route::NULL_PATH_VALUE` is renamed `Route::STAR_PATH`, with no alias. The value is still `'*'`.
Replace `Route::NULL_PATH_VALUE` with `Route::STAR_PATH`.

`Klein::skipNext()` is removed, with `DispatchHaltedException::SKIP_NEXT`, `getNumberOfSkips()` and
`setNumberOfSkips()`. Only the first matching route runs, so it could skip only middleware, by
position, or the route that should answer. Replace it:

- to let the next matching route answer, call `skipThis()`;
- to stop the routes and middleware registered after, call `skipRemaining()`;
- to answer an error, call `abort($code)`;
- to skip one later middleware, set a flag the middleware reads, for example
  `$request->paramsNamed()->set('skip_layout', true)`.

An `onHttpError()` handler that calls `redirect()`, `send()` or `lock()` now leaves the
response locked. Before, `dispatch()` unlocked it after the handlers. Code that runs later,
such as an `afterDispatch()` callback, can no longer call `body()`, `code()`, `append()` or
`prepend()` on it: they throw `LockedResponseException`, which goes to the `onError()`
handlers. `header()` still works. Check `isLocked()` before changing the response.

`Response::chunk()` now streams the response. The first call closes every output buffer and
keeps its content, sends the status code and the headers, locks the response, then writes the
kept content. Every call writes the body, or the string it gets, and flushes it to the client.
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
  `X-Accel-Buffering: no`, and turn off `zlib.output_compression`.

```php
$klein->get('/export', function ($request, $response) {
    $response->header('Content-Type', 'text/plain; charset=UTF-8');
    $response->header('X-Accel-Buffering', 'no');
    foreach (exportRows() as $row) {
        $response->chunk($row . "\n");
    }
});
```

`sendHeaders()` keeps a status code set with `http_response_code()` or `header('HTTP/1.1 ...')`
when the application never chose the code on the response: it sends no status line, and
`code()` reports PHP's status. The application chose the code when it called `code()`, or gave
the constructor a code other than 200. A route that sets a status with `http_response_code()`
and does not `exit` now gets that status even when the server buffers the output; before, it
got 200. Code that relied on Klein resetting such a status to 200 must call `code(200)`.

`dispatch()` without a capture mode (`DISPATCH_NO_CAPTURE`) now puts the output written with
`echo` before the response body, as `DISPATCH_CAPTURE_AND_PREPEND` does, so the status code and
the headers set on the response reach the client. Before, the output left first, and PHP sent
its own headers with it. To migrate:

- a route that echoes and also sets the body gets the output first, then the body, as before;
- code that read the output from its own buffer around `dispatch()`, with `send_response`
  false, now finds it in `$klein->response()->body()`;
- when the response is locked, the output is written after the response is sent;
- `DISPATCH_CAPTURE_AND_RETURN` now runs the `afterDispatch()` callbacks, and returns the
  output of every buffer the route left open, outermost first; `DISPATCH_CAPTURE_AND_REPLACE`
  and `DISPATCH_CAPTURE_AND_APPEND` keep it all too.

`AbstractResponse::body()`, `code()` and `protocolVersion()` now declare `string|static`,
`int|static` and `string|static`, without `AbstractResponse`. A subclass that overrides one of
them must declare the same type, or a narrower one: PHP refuses the old
`AbstractResponse|string|static` with a fatal error. Callers need no change. Code that worked
around the old type for static analysis, with a cast or a `@phpstan-ignore` on `body()` or
`code()`, can drop it.

### Deprecations

- `Klein\Tree\RadixRouteIndex` is deprecated and kept for one release. To get the old behavior
  back:

```php
$klein = new Klein(radixRouteIndex: new \Klein\Tree\RadixRouteIndex());
```

  It runs only the routes of the deepest bucket with a path match: a guard registered with a
  shorter literal prefix (`/admin/[*:rest]`) does not run when a deeper route (`/admin/users`)
  matches. An app that relies on such guards must not switch back, or must move the guard into a
  check that runs for every request.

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
    `GET` route. 4.0.0 refuses it (see "3.x to 4.0.0").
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
