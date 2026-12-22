# CHANGELOG

## 4.0.3 (2026-12-22)

The first stable 4.x release. It breaks code that ran on 4.0.1 and 4.0.2, which a patch release must not do, so both
were withdrawn on the day they came out.

### Breaking

- `Response::json()` no longer sends the response: `dispatch()` sends it after the routes, as it does for `body()`.
  An exception that comes after `json()` can now be answered by the `onError()` handler. Before, the client got the
  first JSON with its code, and the handler could not change the locked response. Code that stops the script after
  `json()`, with `exit` or `die`, now sends an empty 200: call `send()` first. Middleware that refuses a request with
  `json()` and returns no longer protects the route, whose answer replaces the refusal: throw instead. See UPGRADING.md.
- `json()` no longer locks the response, so a second `json()` replaces the first. Before, it threw
  `LockedResponseException`.
- An exception that no `onError()` handler handled leaves `dispatch()` or `handle()` as it is. Before, it left inside
  an `UnhandledException`. That class is removed.
- `onError()` takes a `callable` only. A string that is not callable, such as `onError('/error-page')` or a mistyped
  function name, throws `TypeError` at registration. Before, it was a redirect target, or a function that could be
  defined later.
- The `$callback` parameter of `respond()`, `get()`, `post()`, `put()`, `delete()`, `patch()`, `options()` and `head()`
  is now `callable|array|string|null`. A `Router` subclass that overrides one of them must add `string` to the type:
  until then PHP stops with a fatal error. See UPGRADING.md.
- An `onError()` handler must return `true` when it handled the exception. With any other value the exception leaves
  `dispatch()` or `handle()` after the handler, as it does without a handler. Before, an exception counted as handled
  when the handler did not throw. See UPGRADING.md.
- The response code is 500 when the `onError()` handler starts, unless the response is locked. Before, a handler that
  set no code sent a 200, or the code the route or the HTTP error had set.

### Features

- `respond()` and the HTTP method helpers take a string that is not callable and has no `::`, such as `ShowUser::class`
  alone. `match()` finds the route, the route cache stores it and `routeSource()` gives the string, and no class is
  loaded. It is for `matecat/jagua-psr-http`, which runs the PSR-15 handler the route names. `dispatch()` and
  `handle()` cannot run such a string: the route throws `InvalidCallableException` when it runs.

### Changes

- A mistyped function name given to those methods throws `InvalidCallableException` when the route runs, and
  the `onError()` handlers get it. Before, the registration threw `TypeError`.
- A `'Class::method'` string that is not callable, given to those methods, throws `InvalidCallableException` at
  registration, in place of `TypeError`. When a loaded route cache holds the route, `match()` throws
  `RouteCacheException` instead.
- In a file without `strict_types`, PHP turns a number, a boolean or a `Stringable` object given as the callback into
  a string, so the error comes when the route runs. Before, the registration threw `TypeError`.
- A function name in the route cache whose function no longer exists throws `InvalidCallableException` when the route
  runs. Before, `match()` threw `RouteCacheException`; it still does for a `'Class::method'` string.

### Bug fixes

- A response header set to a list, such as `$response->header('Set-Cookie', ['a=1', 'b=2'])`, is sent as one header
  line per value, also by a chunked response. Before, PHP sent the string `Array` and raised a warning.
- An unhandled exception whose code is a string, such as the SQLSTATE of a `PDOException`, leaves as it is. Before, a
  `TypeError` replaced it.

## 4.0.2 (2026-12-22, withdrawn)

- Withdrawn: install 4.0.3. The 4.0.3 notes above also list what 4.0.2 changed.

## 4.0.1 (2026-12-22, withdrawn)

- Withdrawn: install 4.0.3.
- Same code as 4.0.0. Packagist kept an earlier `v4.0.0` tag that pointed to 4.0.0-alpha1 and refuses to move a
  version to another commit, so 4.0.0 cannot be installed from Packagist. The 4.0.0 notes below describe it.

## 4.0.0 (2026-12-22)

### Security

- Callbacks no longer run in the `Router` class scope (#9). PHP checks visibility from the calling code, so Jagua, calling from inside `Router`, ran a protected method of a `Router` subclass even when the subclass had a `__call()` for it. Now `respond()`, the HTTP method helpers, `middleware()`, `with()`, `onError()`, `onHttpError()` and `afterDispatch()` check the callback as code outside any class would, when it is registered. A method that is not public goes to `__call()` or `__callStatic()`; without them the registration throws `InvalidCallableException`. Before, `respond()` threw `TypeError` for such a method with no magic method, and the other methods ran it. An `onError()` string that is not callable when it is registered is checked again when an error happens, as before: a function defined since then runs, a method that is not public throws `InvalidCallableException` (before, `Router` ran it), and any other string is a redirect target.

### Features

- `Router::match(string $uri, string $method): MatchResult` finds the routes of a request and runs none of them. The new `Matecat\Jagua\Routes\MatchResult` holds the middleware whose path and method match, the other routes whose path matches, and the params of every route whose path and method match, each keyed by registration ordinal. A URI with a NUL byte throws `HttpException` 400, as in `dispatch()`. Both are `@internal`: public for `matecat/jagua-psr-http`, not part of the API for Jagua applications. They stay backward compatible within 4.x, since that package requires `matecat/jagua` `^4.0`.
- `Router::routeSource(int $ordinal)` gives the callback a route was registered with, in the form the route cache stores: `[class, method]`, a `'Class::method'` or function name string, or `null` for a closure or an object callback. An ordinal no route has throws `InvalidRouteOrdinalException`. With `match()` it lets a PSR-15 request handler find the class a route names. It is `@internal`, as `match()` is.
- `Router::handle(Request $request, ?AbstractResponse $response = null): AbstractResponse` runs the routes of a request as `dispatch()` does and returns the response without sending it. It opens no output buffer, so what a callback writes with `echo` goes out at once, and the response never streams: `chunk()` writes the pieces of the body and sends no header. An exception that leaves it marks the response as a 500, unless a route locked it. A PSR-15 request handler can call it.
- `HttpException::methodNotAllowed(array $allowedMethods)` builds a 405 that carries the methods the URI allows, and `getAllowedMethods()`, on `HttpExceptionInterface`, returns them. On a 405 the router throws such an exception, so an `onHttpError()` callable reads the methods from it. Any other `HttpException` allows no method.
- **Route cache.** `Router::useRouteCache(string $file): bool` stores the route table in a PHP file that OPcache keeps in memory, for PHP-FPM, where every request registers every route again. The first request records the routes and its first `match()` writes the file. A later request loads it: when every route has a cacheable callback (a lazy callback, a `'Class::method'` string or a function name), `useRouteCache()` returns `true`, the app skips its route file, and each route is built on its first hit. A full request with 1000 routes falls from about 805 µs to about 10 µs (OPcache on, JIT off). A file that holds a closure route, or a setup call (`onError()`, `onHttpError()`, `afterDispatch()`, `setLazyCallbackFactory()`) made in the route file, makes `useRouteCache()` return `false`: the route file runs again, its cached calls are checked against the file and skipped, and its closure routes are registered at their original place (about 347 µs with 1000 routes). A route file that no longer matches the file throws `RouteCacheStaleException` with a message that says what to do. To drop the cache, delete the file and reload the web server gracefully: a request does not check that the file exists. See "Route cache" in the README for the rules: a new file name for each deploy, the route file content, security, OPcache.
- `respond()`, `get()`, `post()`, `put()`, `delete()`, `patch()`, `options()` and `head()` take a `?string $name = null` argument: `respond('GET', '/users/[i:id]', $callback, name: 'user')`.
- `Router::routeCacheState(): RouteCacheState` says what the route cache did for the request: `Off`, `Record`, `Warm`, `CacheWithClosures` or `CacheWithSetup` (the new backed enum `Matecat\Jagua\Routes\RouteCacheState`).
- `Router::clearRouteCache(string $file, ?LoggerInterface $logger = null): bool` (static) deletes the cache file and drops it from OPcache, and returns `false` when the file is still there. When `opcache.restrict_api` keeps the script out, OPcache keeps its copy: it returns `true` and logs a warning to `$logger` (`error_log()` by default), since the pool may serve the old routes until PHP-FPM reloads. The route cache logs the same warning when it writes or removes its file.
- `Router` implements `Psr\Log\LoggerAwareInterface`. `setLogger()` takes the PSR-3 logger for the route cache warnings and notices: a file that cannot be written, a file that is ignored and why. Without a logger they go to `error_log()`. Jagua now requires `psr/log` ^3, and suggests `ext-zend-opcache`.
- New exceptions: `RouteCacheException` (a `RuntimeException`, the base of every route cache error), `RouteCacheStaleException` (extends it) and `InvalidRouteOrdinalException` (a `LogicException`, for an ordinal that `FilterRefineRouteIndex::addRoute()` cannot place). Jagua lists `RouteCacheException` and `InvalidRouteOrdinalException` as unchecked in its `phpstan.neon`. `dispatch()` never hands a `RouteCacheException` to the `onError()` handlers: it is a deploy error, so the response code is 500 and the exception leaves `dispatch()`.
- `FilterRefineRouteIndex` exports and imports its state for the route cache: `exportCache()`, `importCache()`, `routeAt()`, `allRoutes()`, `isEmpty()` and the `CACHE_FORMAT` constant.
- `Request::attributes(): DataCollection` is a mutable bag for the values code computes while it handles the request, such as a flag that a middleware sets for a later one. `param()` and `params()` do not read it, and the router never clears it. A PSR-7 bridge maps it, with the named params, to the request attributes.
- New `Matecat\Jagua\DataCollection\ReadOnlyDataCollection`: the read API of `DataCollection` (`get()`, `getOrThrow()`, `exists()`, `all()`, `keys()`, `isEmpty()`, iteration, `count()`, array and property reads) over a public `readonly array $values`. A write through array or property syntax throws the new `ReadOnlyCollectionException` (a `LogicException`, unchecked in Jagua's `phpstan.neon`), whose message names the key. The class is `final`: its values are fixed when it is built, and a subclass could break that. Property syntax cannot read a key named `values`, because `$collection->values` is the property: read it with `get('values')` or `$collection['values']`.
- `Request::withParamsNamed(array $params): static` returns a copy of the request whose named params are the given ones, and leaves the request as it was. The array replaces every named param of the copy: to add one, pass the current ones too (`withParamsNamed(['id' => 7] + $request->paramsNamed()->all())`). Use it to build a request with named params, such as in a test that calls a handler directly. Named params come from the routing, not from the HTTP message, so they are not a constructor argument. The router does not use it, and `dispatch()` replaces the named params for each matching route. A copy of a request (`clone`, `withParamsNamed()`) has its own `attributes()` bag.
- New `Matecat\Jagua\DataCollection\ReadableDataCollectionInterface`: the read API that `DataCollection` and `ReadOnlyDataCollection` share (`keys()`, `all()`, `get()`, `getOrThrow()`, `exists()`, `isEmpty()`, iteration, `count()`, array access). Code that only reads takes this type and accepts both collections. Both classes implement it, in place of their direct `IteratorAggregate`, `ArrayAccess` and `Countable` declarations, which the interface extends.
- `ReadableDataCollectionInterface` extends `JsonSerializable`: `json_encode()` of a `DataCollection` or a `ReadOnlyDataCollection` gives its values as a JSON object, also when it is empty (`{}`) or its keys are 0 to n (`{"0":"a","1":"b"}`). Before, `json_encode()` of a `DataCollection` gave `{}`. A subclass of `DataCollection` that already has a `jsonSerialize()` method must declare it with an `object` return type (or a narrower one, such as `stdClass`).
- `HeaderDataCollection::normalize(array $server): array` (static) turns server vars into headers: `HTTP_FOO_BAR` becomes `Foo-Bar` and `CONTENT_TYPE` becomes `Content-Type`.
- `ReadOnlyDataCollection::of(array $values): ReadOnlyDataCollection` builds a collection, and gives one shared instance for every empty array: the collection cannot change, so an empty one costs no allocation. `Request` builds its collections with it, and a PSR-7 bridge can too.
- `AbstractRouteFactory::newRoute(callable $callback, ?string $path, string|array|null $method, ?string $name): Route` (protected) builds a route in the namespace of the factory. A custom `build()` that changes the path or the name calls it with the changed values, and `RouteFactory::build()` calls it too.

### Behavior changes

- `Router` has three new public methods, `match()`, `handle()` and `routeSource()`. A `Router` subclass that defines a method with one of these names and another signature no longer compiles. See UPGRADING.
- `DataCollection::keys()` with a mask returns every masked key once, as a list: the keys the collection holds, in its order, then, with `$fill_with_nulls`, the ones it lacks, in the order of the mask. Before, a masked key the collection lacked was dropped when a held key used its index in the mask (`keys(['name', 'other'])` on `['id' => 1, 'name' => 2]` returned `[1 => 'name']`), and without `$fill_with_nulls` the result kept the indexes of `array_keys()`.
- Middleware (path `*`, global or inside `with()`, or negated) runs before every other route, wherever it is registered. Among middleware, the registration order holds. Before, middleware ran in registration order with the routes, so middleware registered after the routes ran after the route. To run code after the route, use `afterDispatch()`. See UPGRADING.
- Route callbacks, middleware, lazy callbacks and an `onHttpError()` `Route` get five args: `$request`, `$response`, `$service`, `$app`, `$router`. The `$matched` and `$methods_matched` args are gone. With middleware first, `$matched` was always empty, and `$methods_matched` held only the methods of the routes on the same path registered before the running one, which did not run. A route that read `$methods_matched` reads the routes of the request from `$router->match($uri, $method)`. An `onHttpError()` callable gets `($code, $router, $http_exception)` instead of `($code, $router, $matched, $methods_matched, $http_exception)`; on a 405 read `$http_exception->getAllowedMethods()`. See UPGRADING.
- `Request::params()` keeps integer keys: a query `?12` gives `[12 => '']`, and when GET and POST both hold key `0` the POST value wins, as for a string key. Before, `params()` merged with `array_merge()`, which renumbered them (`?12` gave `[0 => '']`, and the GET and POST values of key `0` became keys `0` and `1`). `param()` reads an integer key the same way: `param('12')` gives the value of the query key `12`.
- `HttpExceptionInterface` declares `getAllowedMethods(): array`. A class that implements it must add the method: return `[]` when the error has no allowed methods.
- A negated route (`!/admin`, `!@^/admin`) no longer answers the request. It still runs as middleware, but a URI that only negated routes match now answers 404, as a URI that only `*` middleware matches does. Before, it answered 200. See UPGRADING.
- The `count_match` option is gone. `Route::__construct()` and `AbstractRouteFactory::build()` lose their `$count_match` param, so `$name` moves up one place in `Route::__construct()`, and `Route::$countMatch` is removed: read `!$route->isMiddleware` instead. Only middleware (path `*` or negated) runs on every request it matches. Before, a custom route factory could build a route with another path that ran like middleware. See UPGRADING.
- A `Router` subclass that registers one of its protected or private methods as `[$this, 'method']` or `'Class::method'` gets `InvalidCallableException`. Pass `$this->method(...)` instead. See UPGRADING.
- `$route->callback` is a closure for every callback, and a custom `AbstractRouteFactory::build()` gets that closure. A closure passed in stays the same object.
- `FilterRefineRouteIndex::getCatchAllRoute()` is replaced by `getMiddleware()` and `getRegexRoutes()`.
- `respond()`, the HTTP method helpers and `middleware()` return `void`. A cached route is not built, so a returned `Route` would exist without the cache and be missing with it. Read the routes through `routes()` or `match()`.
- `Route::setName()`, `Route::nameChanges()` and `Route::markNameIndexed()` are removed: give the name with the `name:` argument. `Route::$name` is `readonly` and `Route` is `final`, because a name is fixed when the route is built. An empty name throws `InvalidArgumentException`. Every later per-route option will be an argument too, never a setter on the returned route.
- `RouteCollection` no longer tracks renames: the protected `$preparedNameChanges` property is removed, because a name cannot change once the route is keyed.
- `getPathFor()` adds the namespace of the `with()` block to the path, and fills its params: a route registered as `with('/api', fn($r) => $r->get('/users/[i:id]', $cb, name: 'user'))` now reverses to `/api/users/7`, not `/users/7`. A custom regex, negated or namespaced `*` route keeps its own path.
- `FilterRefineRouteIndex::addRoute()` takes an optional ordinal, for the route cache, and returns the ordinal of the route (it returned nothing).
- The data a request arrives with is read-only. `paramsGet()`, `paramsPost()`, `paramsNamed()`, `cookies()`, `server()`, `headers()` and `files()` return a `ReadOnlyDataCollection` (they returned `DataCollection`, `ServerDataCollection` and `HeaderDataCollection`), so `set()`, `replace()`, `merge()`, `remove()` and `clear()` are gone and a write throws `ReadOnlyCollectionException`. `Request::__set()` and `Request::__unset()` throw it too: before, they wrote the named params. Put computed values in `attributes()`. See UPGRADING.
- `ServerDataCollection` is removed: since `server()` returns a `ReadOnlyDataCollection`, nothing in Jagua used it. Its only own method, the static `hasPrefix()`, was `str_starts_with()`. See UPGRADING.
- The router gives the request a new named params collection for each matching route, through the internal `Request::setParamsNamed()`. A collection that a callback already holds keeps its values; read `paramsNamed()` again to see the params of a later route. See UPGRADING.
- `Request::__set()` and `Request::__unset()` declare `: void`. A subclass that overrides them must declare `: void` too.
- `Request` has a `__clone(): void` method, which gives a clone its own `attributes()` bag. A subclass that overrides `__clone()` must declare `: void` and call `parent::__clone()`.
- `new HeaderDataCollection($headers)` keeps the header names as given, as `set()` and `replace()` do. Before, the constructor read its array as server vars, as the `Response` bug fix below describes. To build one from server vars, pass them through `HeaderDataCollection::normalize()` first. See UPGRADING.
- `Request::id()` gives a request and its copies the same id: a clone or a `withParamsNamed()` copy has the id of the original, even when `id()` first runs after the copy. `id(false)` gives the last 13 hex chars of `id()`: the form no longer depends on which call comes first. `id()` returns `string`, not `?string`, so a subclass that overrides it must declare `string`. The protected `Request::$id` property is removed: a subclass calls `id()`. See UPGRADING.
- Array syntax takes an int key on a `DataCollection` and a `ReadOnlyDataCollection`: `$collection[7]` reads the key `7`. Before, an int offset threw `TypeError`, because `get()` takes a string. An append (`$collection[] = $value`) on a `DataCollection` still throws `TypeError`, now with a message that says a key is needed.
- `userAgent()` reads only the `User-Agent` header. The fallback to a `USER_AGENT` key, which only code that changed `headers()` could set, is gone. The protected `Request` properties of the request data are typed `ReadOnlyDataCollection`, and the private `$headerSource` property is removed: `headers()` is built from `server()`. The new protected `?DataCollection $attributes` property holds the `attributes()` bag: a subclass that declares its own `$attributes` property must rename it.
- These classes are `final`: `App`, `HttpStatus`, `ResponseCookie`, `ServiceProvider`, `Validator`, `Route`, `RouteFactory`, `RouteRegexCompiler`, `HeaderDataCollection`, `ResponseCookieDataCollection`, `RouteCollection`, and every exception except `HttpException` and `RouteCacheException`. A class that extends one of them no longer compiles, and a test cannot mock one. Their protected members and the calls between their methods are no longer a contract, so a later release can change them. The classes to extend are `AbstractResponse` and `AbstractRouteFactory`; `Request`, `Response`, `Router` and `DataCollection` stay open. See UPGRADING.
- `dispatch()` with `DISPATCH_NO_CAPTURE`, the default, no longer opens an output buffer when it sends the response and the request is not HEAD. What a route or an `afterDispatch()` callback writes with `echo` goes out at once, before the status code, the headers and the body of the response, as in Jagua 3.x. Unless the server keeps the output in its buffer (`output_buffering`), PHP sends its own headers with the first byte, and the response can no longer set its status code, its headers or its cookies. An exception that leaves `dispatch()` finds the output sent already: it is no longer discarded. A buffer a route leaves open stays open after `dispatch()`: the body goes into it, and PHP closes it at the end of the request. With `send_response` false, or for a HEAD request, the default works as `DISPATCH_CAPTURE_AND_PREPEND`, as before. Pass `DISPATCH_CAPTURE_AND_PREPEND` to keep the output after the status code and the headers, as the 4.0.0-alpha2 default did. A dispatch that sends the response runs fewer instructions: one PHP-FPM request with the route cache runs 213,808 instead of 222,142 (3.8%), and a warm dispatch of the 1,000 routes of benchmark suite 8 runs 71.65M instead of 79.84M for the 1,000 dispatches (10.3%) (PHP 8.4, OPcache on, JIT off). See UPGRADING.
- `param()` and `__isset()` read the `values` arrays directly: a `param()` call takes about 20 to 40 ns less than with `exists()` and `get()`, for example 67 ns instead of 95 ns for a named param (PHP 8.4, OPcache on, JIT off).
- A request shares one empty `ReadOnlyDataCollection` for its empty GET, POST, cookie, server, header, file and named data, so `paramsGet()` of two requests with no query string returns the same object. Before, each request built its own empty collections. A warm dispatch of the 1,000 routes of benchmark suite 8, whose callbacks are closures, runs about 4.6% fewer instructions: 79.19M instead of 82.97M for the 1,000 dispatches (PHP 8.4, OPcache on, JIT off).
- The default lazy callback factory checks the class and the method of a lazy callback once, and later calls skip the checks and the reflection. A non-static method still runs on a new instance on every call, and a callback that failed is checked again on the next call. A warm dispatch of a lazy callback route runs about 2,900 fewer instructions for a static method (42,761 instead of 45,687, 6.4%) and about 2,600 fewer for a non-static one (44,558 instead of 47,188, 5.6%) (PHP 8.4, OPcache on, JIT off).
- `param()` and the magic property reads look up the four collections without building an array, and the `HttpStatus` constructor sets its code and message without calling `setCode()` and `getMessageFromCode()`. The router merges the named params of a route without `array_replace()` when the request has none yet. A warm dispatch of the 1,000 routes of benchmark suite 8 runs about 4.1% fewer instructions: 75.58M instead of 78.84M for the 1,000 dispatches; one PHP-FPM request with the route cache runs 217,246 instead of 220,579 (PHP 8.4, OPcache on, JIT off).

### Bug fixes

- `new Response($body, $code, $headers)` keeps the headers it is given. Before, it read them as server vars, so it kept only the keys that start with `HTTP_` or `CONTENT_`, renamed as headers (`CONTENT_TYPE` became `Content-Type`). A header given by its name, such as `X-Foo` or `Content-Type`, was dropped; `header()` never dropped one.
- `Request::body()` keeps a body of `"0"`. Before, it read such a body as an empty string; now only a failed read of `php://input` gives an empty body.
- An `onHttpError()` handler that throws no longer escapes `dispatch()` (#8). The exception goes to the `onError()` handlers, as the exception of a route does, and the `onHttpError()` handlers after it do not run. The dispatch then goes on: the `afterDispatch()` callbacks run and the response is sent. With no `onError()` handler, `dispatch()` throws `UnhandledException`, as for a route, and the response code is 500. The `UnhandledException` keeps the code of the exception it wraps. Before, the exception left `dispatch()` as it was, the `onError()` handlers did not get it, and the `afterDispatch()` callbacks did not run.

### Internal

- `Router` private logic moves into internal collaborator classes (#10). The public API and the behavior do not change. The output buffers of a dispatch, and what each `DISPATCH_*` mode does with them, are in `Matecat\Jagua\Dispatch\DispatchOutput`. The default lazy callback factory, and the check that a callable is public, are in `Matecat\Jagua\Callback\CallableResolver`. The route index, and the search for the routes that match a request, are in `Matecat\Jagua\Routes\RouteMatcher`. The `onError()` and `onHttpError()` callbacks, and what runs them, are in `Matecat\Jagua\Dispatch\ErrorHandlers`.
- `RouteMatcher::match()` returns a `MatchResult` instead of filling an array passed by reference.
- The route cache lives in internal classes: `Routes\RouteCache` (the file, its record, load and replay), `Routes\CachedRouteBuilder` (builds a cached route on its first hit), `Routes\RouteCachePhase` and `Log\ErrorLogLogger` (the default logger). `Router` adds routes to the route index itself: `RouteMatcher::addRoute()` is removed. `dispatch()` runs the matched routes in smaller private methods.

## 4.0.0-alpha2 (2026-12-14)

### Features

- A route callback can be a lazy callback, `[UserController::class, 'show']`: the class is given by name, and the method can be static or not. `respond()`, the HTTP method helpers (`get()`, `post()`, ...) and `middleware()` take it. Jagua does not load the class when the route is registered, only when it runs. The new `Router::setLazyCallbackFactory(?callable $factory)` decides how the class is built and the method called: the factory gets the class, the method and the seven callback args, and what it returns is handled as a callback return value. The default factory calls a static method (or `__callStatic()`) as it is; for any other method, `__call()` included, it builds the class with no constructor args and passes the callback args to the method. A class or a method that does not exist, a method that is not public (unless `__callStatic()` or `__call()` takes the call), an abstract method, or a non-static method of a class PHP cannot build (abstract, an enum, a constructor that is not public) throws `InvalidCallableException` when the route runs, and the `onError()` handlers get it. Visibility is checked as code outside any class would check it, even for a method of a `Router` subclass, and a factory that is a method that is not public makes `setLazyCallbackFactory()` throw `InvalidCallableException` (or `TypeError` from the `?callable` parameter type, when `Router` code could not call it either). Before, `[UserController::class, 'show']` with a non-static `show()` threw a `TypeError` in `respond()`.

### Behavior changes

- `respond()`, the HTTP method helpers and `middleware()` declare their callback as `callable|array|null` (`callable|array` for `middleware()`). A subclass of `Router` that overrides one of them with `?callable` or `callable` no longer compiles: PHP refuses a parameter type narrower than the parent's.
- A route registered with `[Class::class, 'staticMethod']` runs through the lazy callback factory, so `$route->callback` is a closure, not the array. With the default factory it calls the static method as before.

### CI/CD

- Pushes to `master` now require MSI >= 85 on the whole `src/` (was 84). The MSI on `src/` is 88.45%. Pull requests still require MSI >= 80 on the changed lines.
- Pushes to `master` send the mutation report to the Stryker dashboard (`STRYKER_DASHBOARD_API_KEY` secret), and the README shows the mutation score badge.

## 4.0.0-alpha1 (2026-12-12)

Changes since 3.3.1. Part of them shipped in 3.4.0 (branch `release/3.x`), where `RadixRouteIndex` was still the default index.

### Breaking Changes

- **Breaking: renamed the project to Jagua.** Package `matecat/jagua` (was `matecat/klein`), namespace `Matecat\Jagua\` (was `Klein\`), main class `Matecat\Jagua\Router` (was `Klein\Klein`), `JaguaExceptionInterface` (was `KleinExceptionInterface`). See UPGRADING.

### Security

- **Route match state leaked across `dispatch()` calls (H1).** The matched flag and the captured params were stored on the `Route` object, so a second `dispatch()` on the same `Router` instance (long-running workers, tests) skipped the method check: 404, 405 and method-based guards no longer held. The state is now kept per `dispatch()` call.
- **XSS through control characters in `ServiceProvider::markdown()` links (H2).** A URL such as `"\x01javascript:..."` passed the scheme blocklist, and browsers strip the control character before parsing the scheme. Links whose URL contains a C0 control character or DEL are now dropped.
- **Script injection through the JSON-P prefix of `Response::json()` (H3).** A `?callback=` value could inject script. The prefix must now be a JavaScript identifier path (for example `cb` or `app.handlers.cb`), otherwise `json()` throws.
- **XSS through a `markdown()` arg used as a link URL.** The args were substituted after the link conversion, so with `markdown('[click](%s)', ['javascript:alert(1)'])` the URL never went through the scheme check of H2 and the output was a `javascript:` link. Each specifier is now replaced by a placeholder before the Markdown conversions, and the args are put in at the end. A link URL that comes from an arg is resolved inside the link conversion and goes through the same checks, whole: a `)` in the arg no longer ends the URL. An arg never reaches the Markdown patterns, so it cannot start bold, italic or a link, and it cannot add the URL of a template link (`'[click]%s'` with `'(https://...)'` stays text). `%c` is HTML-encoded too: before, `%c` with `60` gave a raw `<`.
- **Negated custom-regex routes (`!@...`) were not negated (H4).** The catch-all filter never rejected them, so a `!@^/admin` route ran on every URI, `/admin` included. They now apply the same negation rule as the other routes: they run only on the URIs that do not match the pattern. A namespaced `!@` pattern is compiled positive, so the negation is applied once.

### Features

- **Breaking.** The route index is now `Matecat\Jagua\Routes\FilterRefineRouteIndex`, the route index of the Route FRP Algorithm (Filter-and-Refine Principle). One `preg_grep()` keeps the routes whose path can match the URI, then each of them is tested as before. Every route whose path matches is found, in registration order; dispatch runs the middleware and the first route whose method matches too (see "Behavior changes"). Registration plus one dispatch of the MateCat route table costs less than with the radix index. `Matecat\Jagua\Tree\RadixRouteIndex` and `Matecat\Jagua\Tree\IndexInterface` are removed (see "Behavior changes").
- `Router::respond()` accepts `Matecat\Jagua\HttpMethod` cases as the method, alone or in a list mixed with names: `respond(HttpMethod::GET, ...)`, `respond([HttpMethod::PUT, 'PATCH'], ...)`. `respond()` turns them into names, so `AbstractRouteFactory::build()` and `Route` keep their string signatures and a custom route factory needs no change. Strings work as before.
- Registering a route costs less. The `Route` constructor settles the common cases itself: a method that is `null` or one valid name, and a plain path (not negated, no custom regex, not a namespaced `*`), which is the namespace followed by the path. It calls `validateMethod()` and `RouteRegexCompiler::processPathString()` only for the other routes. Registering the 362 routes of the MateCat route table takes about 9% less time (about 355 µs to about 322 µs). No route changes its method or its path.
- `Router::middleware($callback, $method = null)` registers a callback that runs on every request it matches. It is the same as `respond($method, '*', $callback)`: inside `with()` it follows the namespace and runs only for the URIs under it. `respond(null, '*', ...)` keeps working. The new public readonly property `Route::$isMiddleware` tells whether a route is middleware (path `*`, also inside `with()`, or negated).

### Fixes

- A `*` route inside `with()` now matches the namespace root and every path below it, as in upstream klein (H5). It is indexed as a catch-all and checked with its compiled regex, so the index lookup of the other routes is unchanged. A trailing `/` of the namespace is ignored: with `with("/api/", ...)` the `*` route runs on `/api`, `/api/` and `/api/foo`, not on `/apifoo`, and with `with("/", ...)` it runs on every path.
- `Request::userAgent()` reads the normalized `User-Agent` header, with the legacy `USER_AGENT` key as fallback, and returns `''` when it is absent instead of throwing a `TypeError` (M6).
- `with()` restores the outer namespace in a `finally` block, so an exception thrown while mounting routes no longer leaves the namespace set for the routes registered after it (M7).
- `with()` loads a route file with `require` instead of `require_once`, so one route file can be mounted under several namespaces (M8).
- A custom regex route (`@...`) is now validated when it is compiled, like the other routes. An invalid pattern such as `@/foo(` throws `RoutePathCompilationException` (M10). Custom regex routes are tested on every dispatch, so every request then fails, whatever the URI. Before, `preg_match()` raised a PHP warning, the route never matched and the other routes kept working; a negated one (`!@/foo(`) made every dispatch fail with an `UnhandledException` wrapping a `TypeError`.
- A literal backslash in a static path is escaped. Before, `/a\b` compiled to a word-boundary assertion and matched `/a`, never `/a\b` (M11). A static path is now escaped with `preg_quote()`, the `` ` `` regex delimiter included, and so are the literal parts of a dynamic path: a path with a `` ` `` gave an invalid regex before.
- `AbstractResponse::sendHeaders()` percent-encodes CR, LF and NUL in each header value (`%0D`, `%0A`, `%00`) and strips them from the header name. PHP refuses a header line with a line break, so a redirect URL built from user input could make the `Location` header disappear (M12). Encoding instead of stripping keeps a value such as `"/\n/evil.example"` a same-site path (`/%0A/evil.example`): stripped, it would become the protocol-relative URL `//evil.example`.
- `Response::file()` builds a safe `Content-Disposition` header: control characters are removed, `"` and `\` are escaped, and a non-ASCII name is sent in `filename*` (RFC 6266), with `_` for the non-ASCII bytes in `filename`. A plain printable ASCII name gives the same header as before (M13).
- `Request::isSecure()` returns `false` when `HTTPS` is `off` (as set by IIS); any other non-empty value still means HTTPS (M16).
- A custom validator may return a value of any type: every non-integer result is cast to `bool`. Before, the negation XOR threw a `TypeError` for a string, an array or an object, and truncated a float (`0.5` failed). Integer, boolean and `null` results behave as before (M18).
- A request whose path contains a NUL byte, raw or as `%00`, answers 400 before any route runs, so a NUL can no longer reach a named param (L19).
- `Request::id()` uses `random_bytes()` instead of `uniqid()`, which could be guessed. The formats are unchanged: 40 hex chars, or 13 with `id(false)` (L20). `id()` now declares `@throws Random\RandomException`, which `random_bytes()` throws only when the system has no secure random source; code analysed with checked exceptions must declare or catch it.
- `ServiceProvider::validateParam()` validates `null` when the param is an array (e.g. `?tags[]=a`), instead of the string `"Array"` with a warning (L23).
- `Request::query()` works when `QUERY_STRING` is not set; it threw a `TypeError` (L24).
- A route declared with the path `/*` matched every URI on its method alone and, as a route that is not middleware, took the place of the routes registered after it (`/health` answered with the `/*` callback). It is now a plain path, as in klein.php: it matches only the URI `/*`.
- A route that does not count as a match (`count_match` false, from a custom route factory) took the place of the route that answers, so the request answered 404 or 405. It now runs like middleware.
- `RouteCollection::addRoute()` no longer overwrites a route named with the object hash of the unnamed route it adds: both stay, and the next `prepareNamed()` throws `DuplicateRouteNameException`.
- The `perl` command of UPGRADING.md that renames the namespace no longer rewrites a `Klein\` inside another namespace (`Acme\Klein\Foo`), also in strings that double the backslash, and renames `'Klein\\Klein'` to `'Matecat\\Jagua\\Router'`. UPGRADING.md explains how to fix grouped imports by hand.
- Two README examples used the positional forms `respond('/path', $cb)` and `respond($cb)`, which throw a `TypeError` in this fork. They now use named arguments (L25).
- A HEAD request dispatched with `DISPATCH_CAPTURE_AND_RETURN` returns an empty string and clears the response body, as it already sends no body in the other modes (L27). When the response is locked (the route or an `onError()` handler locked it) the body is kept, and the return value is still `''`.
- A HEAD request dispatched without capture now discards the output of the route when the route locked the response. Before, clearing the locked body threw first, so the output buffer opened by `dispatch()` stayed open, and PHP sent its content (the body of the GET handler) at the end of the script. The locked body is kept, as with `DISPATCH_CAPTURE_AND_RETURN`, and the after-dispatch callbacks still run.
- `Request::httpMethod()` reads the method override of a POST only from the `X-HTTP-Method-Override` header or from a `_method` POST or GET param, and accepts only a known HTTP method. Before, a cookie or a named route param called `_method` could change the method, and any string was accepted (M14).
- `Request::params()` and `param()` give cookies the lowest priority: a GET or POST param wins over a cookie with the same name. Before, a cookie overrode both (M15).
- `ServiceProvider::markdown()` substitutes its `$args` one specifier at a time. A `%` that is not a specifier (`"50% off"`) stays as text, and a specifier with no matching arg stays as text instead of throwing a `ValueError` (M17).
- When an `onError()` handler throws, the response code is set to 500 before the exception leaves `dispatch()`, unless a route locked the response. Before, a caller that sent the response anyway sent a 200 (L22). The same rule now covers every exception that leaves the error path: a `RoutePathCompilationException` also marks the response as a 500, and an unhandled exception on a locked response gives the `UnhandledException` instead of a `LockedResponseException` thrown while setting the 500. An exception thrown by an `onHttpError()` handler is not covered: it still leaves `dispatch()` with the HTTP error code.
- `Validator::isLen()` counts characters, not bytes: `"é"` has length 1. Before, `strlen()` counted 2 (L29).
- Response cookies carry a `SameSite` attribute, `Lax` by default, as a defense against CSRF. `Response::cookie()` and the `ResponseCookie` constructor take a new last argument (`$samesite`, `$same_site`): `"Lax"`, `"Strict"`, `"None"`, or `""` to send no attribute. `ResponseCookie` gets `getSameSite()` and `setSameSite()`. `sendCookies()` now calls `setcookie()` with its options array (L28).
- Two different routes with the same name throw `DuplicateRouteNameException` (an `OverflowException`) from `RouteCollection::prepareNamed()`, which `Router::routes()` and `getPathFor()` call first. Before, the last route silently took the name, so `getPathFor()` built the path of the other route; both routes still dispatched (L21).
- The route path `"!*"` is refused at registration with an `InvalidArgumentException`. After the `!`, the `*` compiled to a literal asterisk that no URI equals, so the negation made the route run on every request, and it counted as a match, so an unknown URI answered 200 instead of 404. Every other negated path (`!/login`, `!/users/[i:id]`, `!@regex`) is unchanged (L26).
- `ServiceProvider::startSession()` returns the ID of a session that is already active. Before, it returned `false` unless it had started the session itself (L31). A session closed with `session_write_close()` keeps its ID but is not active: `startSession()` starts it again, and gives `""` if it cannot be started (for example after the headers were sent).

- Fixed false 404s of the 3.x radix index. It used only the bucket of the longest indexed literal prefix of the URI, even when none of its routes matched the path, so a route with a deeper literal prefix could hide a valid route with a shorter one. Example: with `GET /users/new` and `GET /users/[:name]/edit`, the URI `/users/new/edit` answered 404. `FilterRefineRouteIndex` tests every route whose path can match the URI, so it now answers 200.
- An optional param that is absent from the URI no longer sets its key in the named params, whatever its position in the route. Before, an absent optional token followed by another token was set to `''`: with `/a/[i:x]?/[i:y]` and `/a/5?x=7`, `param('x')` returned `''` and hid the query value `7`, and in a dispatch where two routes match, it erased the value set by the earlier route. An absent token at the end of the route already set no key; that case is unchanged. The same holds for an optional group of a custom regex route (`@...`). A group that matched the empty string (`(?P<x>[a-z]*)` on `/e//5`) is still set to `''`. Code that read `''` for an absent middle param now gets the GET or POST value, or the default of `param()`, and `paramsNamed()` no longer has the key.

### Behavior changes

- **Breaking: the first matching route answers (index `FilterRefineRouteIndex`).** Dispatch runs one route per request: the first one, in registration order, whose path and method match. Before, with `RadixRouteIndex`, every route of the selected radix bucket with a path match ran; with the 3.4.0 opt-in `FilterRefineRouteIndex`, every matching route ran.
  - Middleware runs with that route, in registration order. A route is middleware when its path is `*` (`Router::middleware()` or `respond(null, '*', ...)`, also inside `with()`) or negated (`!/admin`, `!@^/admin`). A custom regex route (`@...`) is a route like the others.
  - Two routes with the same path and method: only the first runs. Before, both ran. Merge the two callbacks, or register the shared part as middleware.
  - Registration order decides, the literal prefix does not. With `GET /users/[:name]` registered before `GET /users/new`, `/users/new` ran the second route; now it runs the first. Register the more specific route first.
  - A guard written as a route hides the routes registered after it. With `GET /api/[*:rest]` and `GET /api/v1/[:what]`, `/api/v1/jobs` ran only the second route; now it runs only the first. Write the guard as middleware: `$router->with('/api', function ($router) { $router->middleware($guard); });`.
  - A 405 can become a 200. With `GET /user/[:key]` and `PUT /user/metadata`, `GET /user/metadata` answered 405 with `Allow: PUT`; now the first route runs. Where it stays a 405, `Allow` lists the methods of every route whose path matches (`GET, PUT`), and so does an `OPTIONS` answer.
  - A static route shields a param route only when it is registered first. With `GET /files/secret` answering 403 and `GET /files/[:name]` serving files, register `/files/secret` first.
  - A GET route answers HEAD too, so a HEAD route registered after the GET route of the same path no longer runs. Before, both ran and the HEAD route's headers won. Register the HEAD route first.
  - A route can hand the request to the next matching route: `$router->skipThis()`, where `$router` is the fifth argument of the route callback. The route that calls it is not counted as a match. `skipRemaining()` is unchanged: the route that calls it is not counted as a match, so a lone match answers 404.
  - A route whose path does not compile throws at dispatch on the URIs where the filter keeps it as a candidate. Before, it threw on the URIs whose bucket walk reached its bucket. The two sets of URIs differ. MateCat: all 362 routes compile, no change.
  - `FilterRefineRouteIndex` is `final` and implements no interface. `Router` calls its `findPossibleRoutes()` and `getCatchAllRoute()`; both key the routes by registration ordinal, not by route hash as `RadixRouteIndex` did. MateCat uses neither index directly.
  - MateCat: with the MateCat route fixture (`tests/fixtures/matecat`), 34 dispatch lines change against the 3.x dump (commit `34462cb`, `tests/fixtures/matecat/dispatch.expected.txt`). 19 of them are on four URIs:
    - `/api/v2/payable_rate/schema`: PUT and DELETE answer 200 through the `[:id]` routes instead of 405; POST stays 405 with `Allow: GET, DELETE, PUT`, and OPTIONS lists the same methods.
    - `/api/v2/payable_rate/validate`: GET, PUT, DELETE and HEAD answer 200 through the `[:id]` routes; OPTIONS answers `Allow: POST, GET, DELETE, PUT`.
    - `/api/v2/user/metadata` and `/api/v3/user/metadata`: GET and HEAD answer 200 through `GET /api/v2/user/[:user_api_key]` and `GET /api/v3/user/[:user_api_key]` instead of 405; POST and DELETE stay 405 with `Allow: GET, PUT`, and OPTIONS lists the same methods.
    - These URIs are covered by MateCat route changes that are already on MateCat `develop`, so the bump changes nothing there. A MateCat branch without those route changes still shows the four changes above.
    - The other 15 lines are on 11 URIs where two routes match the same URI and method: a typed and an untyped twin, such as `GET /api/v3/jobs/[i:id_job]/[:password]` and `GET /api/v3/jobs/[:id_job]/[:password]`, or one route registered twice (`GET /api/v3/lara/[i:engineId]/glossaries`). Both ran; now only the first runs. In MateCat the second was a no-op, because `route()` skips a locked response, so the answer is the same.
- URIs that answered 404 only because of the radix bug (see Fixes) now reach the route with the shorter prefix: they answer 200, or 405 when that route has another method.
- Plain negated routes such as `!/login` are now indexed as catch-all routes, like the negated custom-regex routes (`!@...`), so they are always checked: they fire on every URI except their own path, as in upstream klein. Before, a negated route was indexed under its literal path, so it was tested only when the radix lookup happened to pick a bucket containing it. It was skipped when another route matched in a deeper bucket, and it could itself stop the lookup and hide a valid shorter route: with `!/users/new` and `/users/[:name]/edit`, the URI `/users/new/edit` ran only the negated route. Review negated routes used as guards. Inside `with()` the negated path includes the namespace, so `!/admin` mounted on `/api` fires on every URI except `/api/admin`, outside `/api` too, as the namespaced `!@` routes already did. Before, it fired outside `/api` only on the URIs whose radix lookup reached its bucket: with a route such as `GET /other/x` registered, it did not fire on `/other/x`.
- A negated route that accepts the request method now turns a 405 into a 200 on the URIs where it fires (the request has a matching route), and `OPTIONS` then answers without the `Allow` header. A negated route restricted to other methods does not change the 405, because negated routes never add methods to `Allow`.
- The hardening fixes M10 to L27 change mostly malformed input. Valid input changes in three places: a non-ASCII or quoted `file()` name gets the new `Content-Disposition` (M13), `HTTPS=off` is no longer secure (M16), and `id()` values are no longer time-ordered (L20). A path with a NUL byte answers 400 (before: the matching route, or 404), and no route runs, `*` routes included. An invalid custom regex route makes every dispatch throw `RoutePathCompilationException`; before, `@/foo(` raised a PHP warning and never matched, and `!@/foo(` threw an `UnhandledException` wrapping a `TypeError`. HEAD with `DISPATCH_CAPTURE_AND_RETURN` returns `''` instead of the captured output.
- The fixes M14, M15, M17, L21, L22, L26, L28, L29 and L31 change valid behavior. Review the code that depends on them:
  - **Method override (M14).** The override still applies only to POST, and only when `httpMethod()` is called with `$allow_override = true`. The real header (`HTTP_X_HTTP_METHOD_OVERRIDE`) is now read; before, only the legacy `X_HTTP_METHOD_OVERRIDE` server key was. The header wins over `_method`, and a POST `_method` wins over a GET one. A `_method` cookie or named route param is ignored. A value that is not a known HTTP method (`PURGE`, `<script>`) keeps the request a POST; an invalid header does not fall back to `_method`. The value is still upper-cased, so `put` gives `PUT`.
  - **Param priority (M15).** The merge order of `params()` is now cookies, GET, POST, named params (the last one wins); it was GET, POST, cookies, named params. `param('x')` returns the GET or POST value when a cookie `x` also exists. A cookie alone is still returned. Read a cookie that must win with `$request->cookies()->get()`.
  - **`markdown()` args (M17).** Supported specifiers: `%s %d %u %f %F %e %E %g %G %x %X %o %b %c`, with an optional `n$` position, flags `-`, `+`, `0`, a width and a precision. `%%` still gives `%`. Custom padding (`%'*10s`) is not supported, because the template is HTML-escaped first; it stays as text. Args with string keys are used in order. With no args the string is not touched, as before. A template such as `**%s**` or `[%s](https://...)` renders as before. Each arg is formatted raw and HTML-encoded afterwards, so a width counts the characters of the arg: `%5s` with `&` gives `    &amp;` (before: `&amp;`). A link URL that comes from an arg is checked whole (see Security), so an arg URL with a quote or a space now gives the plain link text. When a template has args, write a literal `%` as `%%`, percent-encoded URLs included: in `https://a.com/a%20b`, `%20b` is a valid specifier and takes an arg.
  - **`onError()` rethrow (L22).** The exception thrown by the handler still leaves `dispatch()` unchanged, so an outer handler can render it. Only the response code changes, to 500, when the response is not locked. A `RoutePathCompilationException` now leaves a 500 response too.
  - **Duplicate route names (L21).** An app that gives the same name to two different routes now fails on the first `routes()` or `getPathFor()` call (or `prepareNamed()`) with `DuplicateRouteNameException`, whose message names both paths. `dispatch()` never reads the names, so it does not check them. Rename one of the routes. Routes without a name are not affected, and adding the same `Route` instance twice is still allowed. A route file mounted with `with()` under two namespaces now runs once per mount (M8), so a fixed name in it gives two routes with that name and the first `getPathFor()` throws. Before, the second mount registered no route at all. Give each mount its own names, for example by building the name from the namespace.
  - **`"!*"` route (L26).** Registering it now throws. It ran on every request; use `"*"` for that.
  - **Cookie `SameSite` (L28).** Every cookie set through `Response::cookie()` or `cookies()->set()` is now sent with `SameSite=Lax`: the browser no longer sends it on cross-site subrequests and cross-site POSTs, only on top-level navigations. Pass `samesite: 'None'` (with `secure: true`, which browsers require) for a cookie that must be sent cross-site, or `samesite: ''` to send no attribute as before.
  - **`startSession()` (L31).** With a session already active it returns the session ID instead of `false`. A session closed for writing is started again before its ID is returned. Code that read `false` as "no session" now gets the ID.
  - **`isLen()` (L29).** Length is counted in UTF-8 characters with `mb_strlen()`. A multibyte string that passed a byte limit can now be shorter than the minimum, and one that failed the maximum can now pass.
- **`$` in a route now means the end of the URI.** Every compiled route regex carries the PCRE `D` modifier, custom `@regex` and `!@regex` routes included. Before, `$` also matched before one trailing newline, so `/users/[i:id]` matched `"/users/42\n"`. Jagua matches the raw `REQUEST_URI`, where an encoded newline stays `%0A`, so only a raw `"\n"` is affected, as in a request built by code. Effects:
  - A URI that ends with a newline no longer matches a route that ends there: it answers 404, or reaches another route that matches it. Static routes already rejected it.
  - A negated route (`!/login`, `!@^/admin$`) now fires on such a URI (`"/login\n"`), as the URI no longer matches its pattern.
  - A namespace `*` route (`with('/ns', ...)`) no longer matches `"/ns\n"`.
  - Unchanged: `[:name]` accepts a newline, so `"/users/abc\n"` still matches `/users/[:name]` with `name` set to `"abc\n"`. A custom regex without `$` (`@/contains`) is not affected.
  - To keep the old behavior in a custom regex, write `\n?$` or `\Z` instead of `$`, or add `(?m)`.
  - `Route::getCompiledRegex()` and `RouteRegexCompiler::compileRouteRegexp()` return the regex with the `D` modifier after the closing delimiter. Code that cuts or extends that string must allow for it.

- **`Request` builds its headers on the first `headers()` call.** The constructor no longer walks every server var: `Request::createFromGlobals()` costs about 0.3 µs instead of about 4.6 µs with 53 server vars, and a request that never reads a header never builds them: the method override of a POST reads only the `X-HTTP-Method-Override` server var. The headers still come from the server vars given to the constructor: a var set later with `server()->set()` is not a header. The protected `Request::$headers` is now `?HeaderDataCollection` and stays `null` until `headers()` runs: a subclass must call `headers()` instead of reading the property. A clone made before the first `headers()` call builds its own headers; before, it shared them with the original.

- **Removed `Route::$hash`, `Route::setRouteMatchedAgainstUri()`, `Route::getRegexMatchingParams()` and `Route::routeMatchedAgainstUri()`.** The three methods were deprecated in 3.4.0, and dispatch no longer called them. `Router::dispatch()` keys the captured params by the ordinal the route index gives every route, so the hash had no reader left. Building a route no longer computes `hrtime(true) . '.' . spl_object_hash($route)`: registering 500 routes costs about 15% less. Use `spl_object_id($route)` where a route needs an id.
- **`dispatch()` no longer builds the route name keys.** It called `RouteCollection::prepareNamed()` on its first run, which rebuilt the whole route collection even though dispatch never reads a name: about 106 µs on the first dispatch of each `Router` instance (every request under PHP-FPM) with 500 routes. `Router::routes()` and `getPathFor()` now call it, so only an app that calls one of them pays for it. `routes()` and `getPathFor()` declare `DuplicateRouteNameException`, and the duplicate-name check of L21 runs there instead of in `dispatch()`. `routes()` keys the named routes by name before any dispatch too. `Route::setName()` now marks the name keys stale, so a route named or renamed after a `routes()` or `getPathFor()` call is keyed and checked at the next call; before, such a name was missed until another route was added. A `RouteCollection` given to the `Router` constructor and read directly is no longer keyed by name after a dispatch: call `prepareNamed()` on it first.
- **`respond()` no longer adds the route to the route collection.** `RouteCollection::add()` keyed every route by `spl_object_hash()` at registration, though dispatch never reads the collection: about 80 µs for 500 routes, on every request under PHP-FPM. `respond()` now keeps the route in a list, and `Router::routes()` merges the list into the collection on its next call. Registering 500 routes drops from about 400 µs to about 310 µs. The collection keeps the registration order, routes added through `$router->routes()->addRoute()` included. A route added to a collection reference kept from an earlier call goes ahead of the `respond()` routes not yet merged; dispatch order is not affected. A `RouteCollection` given to the `Router` constructor or kept from an earlier `routes()` call, and read directly, holds the `respond()` routes registered since only after the next `routes()` call, and a subclass `add()` override is no longer called for them.
- **A `routes()` or `getPathFor()` call between `respond()` calls no longer rebuilds every name key.** Each call after a new route rebuilt the keys of all the routes, so an app that looked up a path while it registered its routes paid O(N²): 28.2 ms for 500 routes, 19.7 ms when each route was named. When the keys of the last build are still valid, `RouteCollection::merge()` (with a list of routes) and `addRoute()` now key the new routes themselves, each by its name or its object hash, and the same 500 routes take about 0.75 ms. The full build is faster too: one `routes()` call after 500 routes drops from about 100 µs to about 75 µs. `Route::nameChanges()` now counts only the `setName()` calls on a route that a `RouteCollection` holds in its name keys (by its name, or by its object hash when unnamed), so naming a route right after `respond()` no longer forces a full build; the collection reads that name when it keys the route. `Route::markNameIndexed()` is new and internal: `RouteCollection` calls it when it keys a route in its name keys. A route whose name another route holds is keyed by its object hash, and the next `routes()` call reports it with `DuplicateRouteNameException`, as before. A collection read directly now shows a route merged or added after a build under its name at once, instead of under a numeric key or its object hash until the next `prepareNamed()`. Code that calls `RouteCollection::merge()` itself on a built collection now gets its routes keyed by name, so the next `prepareNamed()` reports a duplicate name that it missed before.
- **A key given by `RouteCollection::set()`, `replace()` or `merge()` lasts only until the next `routes()` or `prepareNamed()` call.** These calls now mark the name keys stale, so the next build keys every route by its name, or by its object hash when unnamed, as upstream klein did. Before, a key such as `set('k', $route)` survived `prepareNamed()` until some later route or rename forced a build, so `getPathFor('k')` worked or failed depending on what came next. `merge()` and `replace()` now convert a callable into a `Route`, as `set()` does, and throw a `TypeError` for any other value; before, such a value stayed in the collection and broke the next build. `addRoute()` and `prepareNamed()` no longer call `set()` or `replace()`, so a subclass override of those is not called on these paths.
- **`getPathFor()` finds a route by its name only.** The name keys hold an unnamed route under its object hash, and `getPathFor()` returned that route when given the hash, as upstream klein did. It now throws `OutOfBoundsException` ("No such route with name: ...") unless the route has that name. `routes()->get($hash)` still returns the route.
- **Breaking: route methods are case-sensitive.** `respond()` and `new Route()` accept only the uppercase method names, as the request method has been matched since 3.2.0 (RFC 9110, section 9.1). `respond('get', ...)` and `respond(['GET', 'post'], ...)` throw `InvalidArgumentException`; before, the method was uppercased. Write `'GET'`. MateCat and MyMemory already use uppercase names.
- **Breaking: `Route::NULL_PATH_VALUE` is renamed `Route::STAR_PATH`.** The value is still `'*'`, the path that matches every request (or the namespace root inside `with()`). The old name is removed, with no alias. Write `Route::STAR_PATH`. MateCat and MyMemory do not use the constant.
- **Breaking: `Router::skipNext()` is removed**, with `DispatchHaltedException::SKIP_NEXT`, `getNumberOfSkips()` and `setNumberOfSkips()`. It skipped the next N entries of the candidate list, a list that also holds the routes whose path matches with another method. Now that only the first matching route runs, it could skip only middleware, counted by position, or the route that should answer: from middleware, `skipNext()` on `GET /users/bob` with a GET and a POST route for `/users/[:name]` answered 405 with `Allow: POST`. Use `skipThis()` to hand the request to the next route, `skipRemaining()` to stop, `abort()` to answer an error, or a flag read by the middleware to skip it. A `DispatchHaltedException` with code 2 is now an unknown code, rethrown as an error. MateCat and MyMemory do not call `skipNext()`.
- **A lock set by an `onHttpError()` handler now stays.** `dispatch()` saved the response lock before the HTTP error handlers and unlocked the response after them, and `httpError()` locked it as its last step, after the handlers. The two undid each other, except that the unlock also removed a lock set by a handler: a handler that called `redirect()` left an unlocked 302. Both are removed. A handler that locks the response (`redirect()`, `send()`, `lock()`) now leaves it locked, so later middleware, `afterDispatch()` callbacks and the HEAD handling keep its code and body. A response the handlers do not lock stays unlocked, as before.
- **Breaking: `chunk()` streams the response.** Inside `dispatch()`, the old `chunk()` wrote chunk framing (`<size>\r\n...\r\n`) into the output buffer, which held it until the end of dispatch. PHP then sent its default headers first, so Jagua lost its status code and headers (a 404 went out as 200) and the framing ended up in the body. The first `chunk()` call now checks the open output buffers, sends the status code and the headers, closes the buffers the stream does not keep, writes their content, then locks the response. Every call writes what is left of the body, then the string it gets, and flushes. The web server frames the body, so `chunk()` writes no framing and no longer sets `Transfer-Encoding: chunked`. After the first call, `code()`, `body()`, `append()`, `prepend()` and `file()` throw `LockedResponseException`. `AbstractResponse::$chunked` is now protected: read it with the new `isChunked()`. Only `chunk()` sets it, so `$response->chunked = true` no longer works. `AbstractResponse::chunk()` now takes the optional string and `Response::chunk()` is removed, so `$router->response()->chunk('...')` works on any response; a subclass that overrides `chunk()` must accept `?string $str = null`. A middleware that calls `chunk()` opens the stream for the whole request, so the routes after it can no longer change the status code, the headers or the body. MateCat and MyMemory do not call `chunk()` or read `$chunked`. The details:
  - The stream reaches the client as PHP would write it: a buffer that stays open runs its handler on every piece. Only the bottom buffer (level 1) can stay open, because PHP flushes only the top buffer. A bottom buffer with a handler, such as `ob_gzhandler` or `zlib.output_compression`, stays open and is flushed after every piece, so the client gets one compressed stream it can decode. A buffer without a handler, or whose handler PHP disabled after it failed, is closed and its content is written on. Above the bottom, a compression buffer that has compressed nothing yet is closed without running it: its content goes out uncompressed, and it has sent no `Content-Encoding` header. Any other buffer above the bottom (a handler that changes the content, or a buffer opened without `PHP_OUTPUT_HANDLER_REMOVABLE`) makes the first call throw the new `UnstreamableOutputException`, a `LogicException`, before it sends or changes anything. So does a bottom buffer that must stay open but cannot be flushed.
  - `dispatch()` lets `chunk()` stream only when it sends the response (`$send_response` true), keeps no copy of the output (`DISPATCH_NO_CAPTURE` or `DISPATCH_CAPTURE_AND_PREPEND`), and the request is not HEAD. Otherwise `chunk()` locks the response and writes the body and the pieces into the output buffers, and `dispatch()` handles them like the output of a locked response: `DISPATCH_CAPTURE_AND_RETURN` returns them, `DISPATCH_CAPTURE_AND_REPLACE` and `DISPATCH_CAPTURE_AND_APPEND` make them the body (in the order a stream would send them; the response stays locked), a HEAD request drops them, and with `$send_response` false and any other mode they become the body as well, so a later `send()` writes them. In 3.x the capture modes captured the framed pieces.
  - While `dispatch()` runs, `chunk()` follows its streaming rule on any response, whenever the response was created (`AbstractResponse::allowStreamingInDispatch()`, internal): a response the route returns does not stream under HEAD or a capture mode, even when it calls `chunk()` before the route returns it. A response keeps the rule of its first `chunk()` call.
  - The headers and the cookies sent are the ones the response had at the first `chunk()` call, also when it does not stream: a HEAD request gets the headers of the streamed GET, not the ones a later route set. `code()` throws after that call. As on any locked response, the `HttpStatus` object `status()` returns can still be changed, and the status line sent follows it.
  - A chunked response gets no 404 or 405. A middleware that streams has answered the request, so when no route matches, `dispatch()` ends the stream as it is.
  - A route cannot replace a chunked response: when it returns another `AbstractResponse` after `chunk()`, `dispatch()` hands a `LockedResponseException` to the `onError()` handlers.
  - A cookie that PHP cannot send is refused when it is set (see below), so sending the headers no longer throws halfway through the first call.
- **`sendHeaders()` keeps a status code set with PHP's own functions.** When the application never chose the status of the response, and PHP's status is not 200, `sendHeaders()` sends no status line, and from then on `code()` reports PHP's status. It reads PHP's status each time it runs, so a status set back to 200 with `http_response_code(200)` is sent as 200. The application chose the status when it called `code()`, gave the constructor a code other than 200, or changed the object `status()` returns so that it reads differently, as with `$response->status()->setCode(500)` or `setMessage('All Fine')`. MateCat sets its codes with `status()->setCode()`, so they are kept. A `status()->setCode(200)` on a response still at its default 200 changes nothing, and PHP's status still wins: call `code(200)` to send 200 whatever PHP's status is. Before, `sendHeaders()` always sent the response code, 200 by default, over the code set with `http_response_code()` or `header('HTTP/1.1 ...')`. Example: a route that calls `http_response_code(404)` and echoes a JSON body, without `exit`, answered 200 when the server buffered the output (`output_buffering = 4096`, the setting of the MateCat and MyMemory images), because Jagua sent its headers before PHP sent any. It now answers 404. MyMemory routes such as `NewStatus` work this way. A code set with `code()` or through `status()` still wins over PHP's status.
- **Breaking: `dispatch()` puts the output of the routes before the response body by default.** `DISPATCH_NO_CAPTURE`, the default, now works as `DISPATCH_CAPTURE_AND_PREPEND`: the output written with `echo` joins the body, and leaves with the status code and the headers of the response. Before, `dispatch()` sent the output first. Without a server buffer (`output_buffering = 0`), PHP then sent its own headers, so a route that echoed and called `code(201)` and `header('X-Route', ...)` answered 200 without the header; with `output_buffering = 4096` the same route lost them once its output passed 4 KB. An unknown capture mode also works as `DISPATCH_CAPTURE_AND_PREPEND`. When the response is locked, it keeps its body and `dispatch()` adds the output after it, also when `$send_response` is false: under PHP-FPM the output leaves with `send()`, before `fastcgi_finish_request()` ends the request, and a caller that sends the response later finds it in the body. `DISPATCH_CAPTURE_AND_RETURN` returns it, as before. Before, `DISPATCH_NO_CAPTURE` wrote it first, and `DISPATCH_CAPTURE_AND_REPLACE`, `DISPATCH_CAPTURE_AND_PREPEND` and `DISPATCH_CAPTURE_AND_APPEND` lost it. Two fixes come with it:
  - Every capture mode keeps the output of every buffer, in the order it was written. A route that leaves its own `ob_start()` open no longer loses part of it: `DISPATCH_CAPTURE_AND_RETURN` and `DISPATCH_CAPTURE_AND_REPLACE` kept only the outermost buffer, and `DISPATCH_CAPTURE_AND_APPEND` put the inner buffer before the outer one.
  - `DISPATCH_CAPTURE_AND_RETURN` runs the `afterDispatch()` callbacks before it returns the output. It still sends nothing.
  - A buffer the route left open closes through its handler, as PHP closes it at the end of the request, in every capture mode: the output of `ob_start('strtoupper')` stays upper case. With `DISPATCH_NO_CAPTURE` and `DISPATCH_CAPTURE_AND_PREPEND`, the response body is written into that buffer after the output, so the handler runs on both: `ob_start('ob_gzhandler')` left open by a route compresses the output and the body as one stream, which matches the `Content-Encoding` header it sets. A compression buffer (`ob_gzhandler`, `zlib.output_compression`) that has compressed nothing yet is the exception when its output lands next to other bytes: with `DISPATCH_CAPTURE_AND_APPEND`, with `DISPATCH_CAPTURE_AND_RETURN`, and with a locked response such as an `onError()` page, whose output is written after its body, `dispatch()` closes it without its handler. The output stays plain and no `Content-Encoding` header is sent: gzip bytes after a plain body made the whole response undecodable. With `DISPATCH_CAPTURE_AND_REPLACE` the output is the whole body, so it is still compressed. A compression buffer that has already compressed something has sent its header, and closes through its handler.
  - When a buffer above the one `dispatch()` opened cannot be removed (it was opened without `PHP_OUTPUT_HANDLER_REMOVABLE`), `dispatch()` leaves every buffer open: the output stays in them, the body is written after it, and PHP ends them at the end of the request. When the route closed the buffer `dispatch()` opened, its output has gone out already, and `DISPATCH_CAPTURE_AND_RETURN` returns an empty string. In both cases `DISPATCH_CAPTURE_AND_REPLACE` keeps the body, since there is no output to put in its place. A buffer that the route opened in place of the one `dispatch()` opened, at the same level, counts as one above it when it cannot be removed or has a handler: capturing it would skip the handler, so PHP closes it.
  - The `afterDispatch()` callbacks run before the output is captured, so their output follows the route's output and goes where it goes: before the body by default, into the returned string with `DISPATCH_CAPTURE_AND_RETURN`, nowhere for a HEAD request. On a streamed response they run after the rest of the body is sent.

  MateCat and MyMemory call `dispatch()` with no arguments, so they get the new default. Their routes that end with `exit` never reach the end of `dispatch()` and are unchanged; MyMemory routes that echo without `exit` now get Jagua's headers too.
- **Breaking: a cookie that PHP cannot send is refused when it is set.** `Response::cookie()`, the `ResponseCookie` constructor and `ResponseCookie::setName()`, `setExpire()`, `setPath()` and `setDomain()` throw `InvalidArgumentException` for a name that is empty or holds `=`, `,`, `;`, whitespace or NUL, a path or a domain that holds `,`, `;`, whitespace or NUL, or an expiry later than `ResponseCookie::MAX_EXPIRE` (253402300799, the last second of the year 9999). A setter that throws leaves the cookie unchanged. Before, the response kept such a cookie, and `setcookie()` threw a `ValueError` later, from `sendHeaders()` inside `send()` or `chunk()`; a name with NUL was dropped by PHP with only a warning. MateCat and MyMemory do not set cookies through Jagua.
- **A response returned by a route is bound to the services.** When a route returns another `AbstractResponse`, `dispatch()` sends it, as before, and now also binds it to the `ServiceProvider`, so `back()`, `refresh()` and `render()` work on the response that is sent. Before, they kept the replaced response: `refresh()` set its `Location` header on a response that never left. The returned response follows the streaming rules of the current dispatch. After `chunk()`, a route cannot return another response (see `chunk()` above).
- **Breaking: `AbstractResponse::body()`, `code()` and `protocolVersion()` declare narrower return types.** They return `string|static`, `int|static` and `string|static`; before, each union also held `AbstractResponse`, which `static` already covers. Each method also declares a conditional return type for static analysis, such as `@return ($body is null ? string : static)`: called with no argument it returns the value, with an argument it returns the response. PHPStan now accepts `$response->code(201)->header(...)`, and reads `$response->body()` as a `string`. A subclass that overrides one of the three methods with the old union no longer compiles: PHP refuses a return type wider than the parent's. MateCat and MyMemory do not extend a response class.
- **Breaking: `Matecat\Jagua\Tree\RadixRouteIndex` and `Matecat\Jagua\Tree\IndexInterface` are removed.** `RadixRouteIndex` was deprecated in 3.4.0. There is no way back to the radix dispatch. The fifth argument of the `Router` constructor is now `?FilterRefineRouteIndex $routeIndex`; it was `?RadixRouteIndex $radixRouteIndex` (`FilterRefineRouteIndex|RadixRouteIndex|null $radixRouteIndex` in 3.4.0), so `new Router(radixRouteIndex: ...)` fails with `Error: Unknown named parameter $radixRouteIndex`. The 3.4.0 opt-in `new Router(radixRouteIndex: new \Matecat\Jagua\Tree\FilterRefineRouteIndex())` becomes `new Router()`.

### CI/CD

- Added Infection mutation testing as a `mutation` job after the tests (PHP 8.3, Xdebug). Pull requests mutate only the changed lines and require MSI >= 80; pushes to `master` mutate the whole `src/` and require MSI >= 84. The report is uploaded as the `mutation-report` artifact. Run it locally with `XDEBUG_MODE=coverage ./vendor/bin/infection --threads=max`.
- Added tests that pin the observable behavior exposed by escaped mutants (dispatch, errors, request, response, `markdown()`, validator). MSI on `src/` went from 79.39% to 85.24%.

### Dependencies

- Raised `squizlabs/php_codesniffer` to `^4.0.4`: 4.0.1 is affected by CVE-2026-67434 (GHSA-hmqg-cxww-wqhq, OS command injection, fixed in 4.0.2).
- Added `ext-mbstring` to `require`: `Validator::isLen()` uses `mb_strlen()` (L29).

## 3.3.1

### Fixes

- Restored the original klein.php route dispatch order: matched routes now execute in **registration order**, so a catch-all route (`respond()` with no method/path, or `'*'`) registered before concrete routes runs first again. The radix index surfaced concrete (tree) routes before catch-all routes, which inverted the classic middleware / before-hook contract (a first-registered handler no longer ran first). Fixed by sorting the matched routes by their insertion sequence (`routeRegistrationOrder`) in `Klein::filterMatchingRoutes()`; radix pruning is preserved, so the sort is `O(k log k)` over the matched routes only.
- Added regression tests covering a catch-all route registered both **before** and **after** a concrete route, and reverted two HEAD-method tests whose expected output had been altered to mask the ordering change.

## 3.3.0

### Security

- Hardened `ServiceProvider::markdown()` against XSS injection: input strings are now HTML-escaped before Markdown conversion, dangerous URL schemes (`javascript:`, `data:`, `vbscript:`) are blocked in links, and `rel="noopener noreferrer"` is added to all generated anchor tags.

### Features

- Full PHPStan level 8 compliance across the entire codebase (production and tests), including checked exception annotations (`@throws`).
- Migrated CI from Travis CI to GitHub Actions with parallel PHP 8.3/8.4 matrix, SonarCloud integration, and code coverage reporting.

### Fixes

- Removed `ext-xdebug` from `composer.json` `require-dev` to fix CI failures on PHP 8.4 (xdebug is a runtime tool, not a dependency).
- Fixed PHP 8.4 deprecation: explicit nullable type for implicitly nullable parameters.

### CI/CD

- Migrated from Travis CI to GitHub Actions.
- Updated all GitHub Actions to latest Node.js 24-compatible versions (`checkout@v6`, `cache@v5`, `upload-artifact@v7`, `download-artifact@v8`, `sonarqube-scan-action@v8`).
- Added SonarCloud analysis as a dedicated post-test job.

### Refactoring

- Added `@throws` PHPDoc annotations to all production and test methods for PHPStan checked exception compliance.
- Replaced `assertTrue($x instanceof Y)` with `assertInstanceOf()` across all test files.
- Added proper return types, parameter types, and PHPDoc type annotations to all test methods and helpers.

## 3.2.3

### Features

- Added abstract `json()` method to `AbstractResponse` class, enforcing a consistent JSON response contract across all response implementations.
- Added `declare(strict_types=1)` to all source files for improved type safety.
- Resolved all PHPStan static analysis errors across the codebase.

### Refactoring

- Refactored tests and benchmarks with updated namespaces and structural improvements.

### Documentation

- Added routing architecture technical documentation (`docs/routing-architecture.md`).
- Updated Packagist badge link in `README.md`.

## 3.2.0

### Features

- Lightning fast routing! From **100x to 1000x** faster dispatch. Big performance improvements for large route collections with radix Tree routing. [Benchmarks](BENCHMARKS.md)
- 100% Code Coverage
- Breaking changes, see [UPGRADING.md](UPGRADING.md)

### Behavior changes

- **Breaking.** The request method is matched case-sensitively (RFC 9110, section 9.1). Up to 3.1.0 Klein compared it with `strcasecmp()`, so a request method `get` ran the `GET` routes; it now runs no route and answers 404 or 405. In 3.x the method given to `respond()` is still uppercased, so `respond('get', ...)` keeps working; 4.0.0 refuses it. Apache (501) and nginx (400) reject a lowercase method before PHP runs; a Go server such as FrankenPHP or RoadRunner passes it through. This entry was added after the release.

## 3.1.0

### Features

- Support for PHP 8.3
- Dropped support for previous PHP versions
- Updated PHPUnit to version 12

## 3.0.0

### Features

- Support for PHP >= 8.1
- Dropped support for previous PHP versions
- Removed the "magical" way of inputting mask in DataCollections in favor of PHP 8 named arguments.
- Removed use of 404/405 "routes" (deprecated in previous versions). Use `$klein->onHttpError()` instead.
- Removed "magical" callback behavior in favor of PHP 8.3 named arguments. Now the function accepts an optional string path as the first parameter and a NOT optional callback.
- Removed "magical" markdown behavior. Now the function accepts a string and an optional array of values.
- Removed "magical" markdown behavior. Now the function accepts a string and an optional array of values.
- Removed "magical" behavior of `ServiceProvider::flash()` method. Now the function accepts a string and an optional array of values.
- Updated PHPUnit to version 10

## 2.1.2

### Features

- PHP 7 `Throwable`s will now properly be caught and sent up the exception handling chain.
- Expanded compatibility with other exception types in some method signatures

### Bug fixes

- Broad exception catch statements will now properly handle PHP 7 `Throwable` types


## 2.1.1

### Features

- Header keys are now normalized, by default, to their canonical MIME format for consistency
- Header key normalization is now customizable
- Internal callback data-structures were moved from arrays to more appropriate SplQueue and SplStack instances, providing performance and memory footprint improvements
- The PHPUnit version used for tests has been updated for HHVM compatibility
- PHP 7.0 and HHVM compatibility!

### Bug fixes

- A few internal property/attribute names have been updated for consistency
- An iteration bug effecting tests run under certain HHVM runtime versions has been fixed
- The README document has been updated to fix a few errors
- The `file()` method in the `Response` class has been updated to fix an issue found when run under PHP-FPM
- The `file()` method in the `Response` class will no longer send the `Content-Length` header when the response has been chunked, to comply with the HTTP requirements defined in RFC 2616
- References to the old https://github.com/chriso/klein.php repository URL have been updated to the new repository URL home of Klein: https://github.com/klein/klein.php
- Tests were updated to pass under an expanded number of PHP runtime versions and configurations
- A potential output buffer stack miss-handling in the dispatch process has been fixed


## 2.1.0

### Features

- New exception and helper methods to help control the dispatch flow
- New `abort()` method to allow stopping the routing process and returning a response code
- Routes are now instances of a new `Route` class, instead of just being a set of meta properties and a callback
- Routes are now stored in a `RouteCollection` class, which extends the `DataCollection` class
- New `keys()` and `clear()` methods for the `DataCollection` class
- Added the capability of reverse routing!
- Now allowing for route callbacks to change the response object by returning a new ApiResponse instance
- New "slug" type for route param matching
- New `isEmpty()` and `cloneEmpty()` methods for the `DataCollection` class
- The `$matched` route callback parameter is now an instance of a `RouteCollection`, instead of just an integer
- Route callbacks are now passed the Klein instance for easier closure/class-scope use
- Regular expression routing is now more accurate and will match more special characters in a similar way to Sinatra
- Routes are now built with a dependency injected `AbstractRouteFactory` instance, allowing the building of routes to be customized more easily
- New `options()` and `head()` alias methods for matching OPTIONS and HEAD requests respectively
- The `Response` class has been abstracted into an `AbstractResponse` and a separate `Response` class for cleaner 3rd-party extension
- New "after dispatch" callbacks can be registered for firing a series of callbacks after the dispatch loop has completed
- New `patch()` alias method for matching PATCH requests
- New HTTP error handling via exceptions and callback registration for a more direct (and less magical) API for controlling HTTP errors
- The `escape()` method in the `ServiceProvider` class now allows for the passing of entity escaping flags
- Route regular expressions are now validated and provide helpful errors upon a validation failure
- Routes can now contain an empty string path
- The composer autoloader is now compatible with the PSR-4 standard.
- Regular expression compilation performance has been improved
- 100% Code Coverage

### Bug fixes

- The README document has been updated to fix a few typos and inconsistencies
- Route params are now properly URL decoded
- 404/405 routes now properly set the appropriate status code automatically
- Silencing the locked response exceptions as the behavior is designed to be transparent/automatic
- Allow route callables to be an array suitable for `call_user_func()` callable behavior
- More proper handling for 404's that also call the 404 error handlers
- The `file()` and `json()` methods in the `Response` class no longer override system-configured time processing limits
- Now checking if the output buffer is open before attempting to close it
- The methods matched counter (`$methods_matched`) is now much more accurate, not counting methods that shouldn't have been considered matches
- Various PHPdoc inaccuracies and inconsistencies have been fixed
- Regular expressions are now quoted during compilation in a much safer manner
- The PHPdoc tags have been updated to use the more modern syntax
