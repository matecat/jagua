# Route cache design

Date: 2026-12-16. Target: Jagua 4.0.0-alpha3, unreleased. Backward-compatibility breaks are listed in the CHANGELOG.

## Why

In PHP-FPM every request builds a new Router and registers every route. With 1000 routes that costs about 2.3 ms per
request; with 351 routes about 1.3 ms. The cost is the Route objects, not the index: registering 1000 routes takes
0.63-0.67 ms of `new Route`, `RouteCollection` and index work, while the index build on the first dispatch takes about
75 us. A registration breakdown (500 routes) gives `new Route` 51%, `RouteCollection::add` 24%, index `addRoute` 12%,
the rest of `respond()` 13%.

A prototype loaded the index from a `var_export` file and built a Route only on its first hit: a full FPM request fell
from 2314 to 24 us with 1000 routes and from 1269 to 36 us with 351. Worker mode does not need the cache (on par either
way).

## Goals

- An FPM request with a warm cache and no closure routes costs at most 30 us for 1000 routes (prototype: 24 us).
- One route file. The app does not split its routes by callback kind.
- Closure routes keep working and keep their registration order.
- A custom `AbstractRouteFactory` keeps working, cached or not.
- Named routes and `getPathFor()` work from the cache.
- A stale cache, when the route file runs, fails loudly with a message that says what to do.

## Non-goals

- Caching closures (no `laravel/serializable-closure`, no `eval`).
- Detecting route changes on a live server, or rebuilding the cache by itself. The cache file name carries the
  application build id, so a deploy reads a new file; any other change requires deleting the file (README).
- Worker mode (RoadRunner, Swoole, FrankenPHP): the cache brings nothing there.
- A deploy hook or a `filemtime` check of the route files on every request (both rejected earlier).

## Anti-goals

- A cache that changes behavior: same routes, same order, same params, same names as without the cache.
- A silent failure: a closure route dropped, or a route skipped as "already known" while the cache does not have it.
- A cache that takes production down: an unwritable cache directory slows the site, it does not break it.

## Approaches considered

Custom route factory with a cache:

- (a) Disable the cache when a custom factory is set. Simple, but those users get no cache.
- (b) Re-run the factory on every cached route at import. Keeps the factory, but builds every Route: about 90% of
  the cost stays.
- (c) Cache the built Route objects, subclass included. No router does it; a Route holds a Closure.
- (d) Cache only the match data and build every Route at boot (Slim, league/route, Mezzio). Same 90% cost as (b).
- **(e) chosen**: cache the original `respond()` inputs; build a cached route through the factory on its first hit.

Closure routes with a cache:

- Two route files, cacheable and closure-only (rejected: the app must split its routes).
- Reserved slots for closures in the cache (more code, a fixed registration order to respect).
- **Chosen**: one route file, re-run when the cache holds closure routes; a `respond()` call counter skips the cached
  calls and registers the closure calls live at their original position. When the cache holds no closure route,
  the app skips the route file entirely.

Named routes:

- `respond()` returns `?Route`, `null` for a skipped cached call; the app writes `?->setName()`. Rejected: a trap
  with no parallel in other routers (`->setName()` without `?` works without the cache, fatal with it).
- A placeholder object returned for a skipped route. Rejected: a fake Route subclass.
- **Chosen**: a `name:` argument of `respond()` and of the method helpers (Symfony, FastRoute,
  Mezzio, AltoRouter style). `Route::setName()` is removed: a name is fixed when the Route is built. `respond()`
  and the helpers return `void`: with `setName()` gone the returned Route had no practical use, and a value that
  exists without the cache and is missing with it is the same trap. Any future per-route option (per-route
  middleware, constraints) must be an argument too, never a fluent setter, because a cached route is not built.

What other routers do (read from their source, 2026-12-16): no router among Laravel 13, Symfony, FastRoute, Slim 4,
league/route, Mezzio caches factory-built Route objects or disables its cache for a custom factory; 4 of 7 (with
AltoRouter) take the route name as an argument, Laravel, Slim and league/route use a fluent setter.

## Design

### Usage

```php
$router = new Router();
if (!$router->useRouteCache('/var/cache/app/jagua-routes-' . BUILD_ID . '.php')) {
    require __DIR__ . '/routes.php';
}
$router->dispatch();
```

```php
// routes.php: cacheable and closure routes mixed, any order
$router->middleware(fn($rq, $rs) => $rs->header('Access-Control-Allow-Origin', '*'));
$router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
$router->post('/users', [UserController::class, 'create'], name: 'user.create');
$router->with('/admin', __DIR__ . '/admin-routes.php');
```

### `Router::useRouteCache(string $file): bool`

- Must be called before the first `respond()`; otherwise it throws `LogicException`. A relative path or a path with a
  NUL byte throws `InvalidArgumentException`.
- No `is_file()` before the `include`: the stat costs about 1 µs per request, a tenth of a warm request.
  `is_file()` runs only when the `include` fails, so that a missing file is not logged. With
  `opcache.validate_timestamps=0` an `include` of a deleted file still returns the cached script, so dropping the
  cache takes the file deleted and a graceful reload of the web server, or `clearRouteCache()` from a request the
  pool serves (decision of 2026-12-18).
- The `include` runs under an error handler and inside an output buffer, and what it throws is caught: an
  unreadable file raises no PHP error, and a file that lacks `<?php` prints nothing.
- Cache file missing, unreadable, throwing, printing output, not an array, from another cache format version,
  lacking a top-level key or holding a top-level value of the wrong type: the Router enters **record mode** and
  returns `false`. Every `respond()` works as today. An existing file that is ignored is logged as a notice with the
  reason. Only the format and the top-level keys and their types are validated, never each entry (the warm path
  budget).
- A `RouteCacheException` while the eager routes are built leaves the index empty: the routes are built before the
  index state is imported.
- Cache file valid: the Router loads it into the index (see Index) and returns `true` when the cache holds no closure
  route and no setup flag (see Router setup calls), `false` otherwise (**replay mode**: the app must run the route
  file for the closures or the setup calls).

### Record mode: writing the cache

- Every `respond()` works as today and also keeps the cacheable source of its callback (see Cacheable callbacks)
  and the factory namespace at the call, keyed by registration ordinal.
- The cache is written once, on the first `match()` (so on the first `dispatch()`): registration is over by then.
  Routes registered after the first `match()` are not supported with the cache (documented).
- Each entry: method (strings, enum cases turned into their names as today), the `respond()` path (`$path ??
  Route::STAR_PATH`) and the factory namespace at the call (the inputs, used by the replay compare and by the
  rebuild), the built Route's `namespace . originalPath` and `getName()` (the outputs, used by the index, the name
  lookup and the rebuild check), callback source (`null` for a closure route), the `name:` argument, and the
  registration ordinal. Inputs and outputs differ only for a custom factory that rewrites paths or names. The
  entries are keyed arrays (`method`, `path`, `namespace`, `source`, `name`, `output`, `builtName`, `regex`): the
  writer and the reader share the `RouteCache::ENTRY_*` constants, so adding a field never shifts the others.
  `regex` is the compiled regex of the Route, so that a warm request does not compile it again; it is `null` for a
  closure route and for a regex that does not compile.
  The file also holds the index state the prototype exported (paths, paths by literal prefix, next ordinal), the
  `closures` and `setup` flags, the ordinals of the eager routes (see Index), the route names as a name => ordinal
  map (the first route of each name; PHP keys a numeric name as an int, which a lookup by the string still finds),
  the first name two routes share with their two ordinals (`duplicate`, or `null`), the entry count and a format
  version. Everything the warm path needs is precomputed: loading the cache walks no entry.
- Write: `var_export` into a file made by `tempnam(dirname($file), 'jagua')` (unpredictable name, created
  exclusively), `chmod` to `0644 & ~umask()`, `rename()` onto `<file>` (atomic: concurrent FPM workers never read a
  half-written file), then `opcache_invalidate($file, true)` when the function exists, so the workers of the pool
  drop a script they cached from an older file.
- A write that fails (directory not writable, parent path not a directory, disk full) never throws and never raises
  a PHP error: the file calls run under a temporary error handler (PHP calls an app handler that throws even under
  `@`), the temp file is removed, a warning with the path and the reason goes to the logger, and the request goes on
  uncached. The logger is the PSR-3 logger set with `Router::setLogger()`; without one, or when it throws, the line
  goes to `error_log()`. An app error handler that turns warnings into
  exceptions must not turn a cache problem into a 500 on every request.
- No write when a `respond()` threw during the record (the app may have caught it): the table would be partial.
  A warning says why, so an app that records on every request can see it.
- A `respond()` after the write (a route registered after the first `match()`) is not in the cache: the Router
  removes the file, invalidates it in OPcache and logs a notice (a warning with the reason when the file cannot be
  removed). Such an app records on every request (correct, uncached cost) instead of serving a table without that
  route.
- Closure routes are entries without a source: they are counted and placed, never built from the cache.

### Replay mode: running the route file with a loaded cache

- A counter numbers the `respond()` calls from 0, inside `with()` blocks too (the same order as registration).
- Call n with a cacheable callback: compare with entry n (method, path input, namespace at the call, callback
  source, name). Equal: skip it and return before the callback is wrapped (no autoload, nothing built). Different,
  entry n is a closure entry, or there is no entry n: throw `RouteCacheStaleException`.
- Call n with a closure callback: entry n must be a closure entry with the same method, path input, namespace and
  name, else throw `RouteCacheStaleException`. Then register it live through the factory, as today, at ordinal n;
  its built outputs (path, name) must equal the entry's, else `RouteCacheStaleException`.
- On the first `match()`: the call count must equal the entry count, else throw `RouteCacheStaleException`.
- When `useRouteCache()` returned `true`, the route file is not run: no counter, no stale check (accepted cost).
- Calls to `respond()` after `useRouteCache()` returned `true` follow the replay rules above (one code path).
  So an app that ignores the return value and always runs the route file stays correct and only pays the replay
  cost; a route registered outside the `if` shifts the counter and throws `RouteCacheStaleException`, never a
  silent duplicate. Deleting the cache file does not fix that layout (the next record writes it again), so a
  mismatch after `useRouteCache()` returned `true` has its own message, which says to move the route into the route
  file (see `RouteCacheStaleException`).

### Router setup calls in the route file: an automatic guard

- The setup calls that a skipped route file would lose: `onError()`, `onHttpError()`, `afterDispatch()`,
  `setLazyCallbackFactory()`.
- In record mode, a call to any of them between `useRouteCache()` and the first `match()` sets a `setup` flag in the
  cache. With the flag set, `useRouteCache()` returns `false` even when the cache holds no closure route, so the app
  runs the route file and the calls happen again (replay mode, about 150 us instead of 24 for 1000 routes).
- A setup call after the first `match()`, for example inside a route callback during the dispatch, changes nothing:
  it runs on a warm start too.
- Calls made before `useRouteCache()` are not recorded: the README tells apps to put the handlers there to keep
  the skip.
- The guard covers the four calls above when the route file makes them on every request. It cannot see anything
  else a skipped route file does: functions or classes it declares, `app()->register()`, `service()` validators,
  `define()`, headers, or a setup call made only for some requests (recorded as absent when the first request did
  not make it). README rule: the route file holds route registrations and unconditional setup calls only; everything
  else goes before `useRouteCache()`.
- A setup call after the `if` (outside the route file) also sets the flag: every request then replays, with no
  error. `routeCacheState()` (below) shows it.

### `RouteCacheStaleException`

`Matecat\Jagua\Exceptions\RouteCacheException extends RuntimeException implements JaguaExceptionInterface` is the
base of every route cache error; `RouteCacheStaleException extends RouteCacheException`. A factory whose rebuild
differs (see Building a cached route) throws `RouteCacheException`.

- Unchecked for PHPStan: Jagua lists `RouteCacheException` in `exceptions.uncheckedExceptionClasses` of its
  `phpstan.neon`, and the README tells apps with checked exceptions to do the same. Declaring it checked would add a
  `@throws` to every `respond()` caller (about 194 sites in Jagua's own tests); a stale cache is a deploy error to
  fix, not a condition to catch.
- `dispatch()` and `handle()` never hand it to the `onError()` handlers: `ErrorHandlers::error()` rethrows it
  first (the response is still marked 500, and `dispatch()` discards its buffers), so a redirect handler cannot
  hide it or flash the cache path.

The stale exception is thrown inside the mismatching `respond()` call, so the stack trace points at the changed
line of the route file. Messages:

```
Route cache is stale: respond() call #12 registers GET /users/[i:id] => UserController::show,
but the cache file /var/cache/app/jagua-routes-4f2a9c.php holds GET /user/[i:id] => UserController::show
at that position. The routes changed after the cache was written: delete the cache file and reload.
```

```
Route cache is stale: respond() call #120 registers GET /health => HealthController::ok,
but the cache file /var/cache/app/jagua-routes-4f2a9c.php holds only 120 routes.
The routes changed after the cache was written: delete the cache file and reload.
```

```
Route cache is stale: the route files made 119 respond() calls, but the cache file
/var/cache/app/jagua-routes-4f2a9c.php holds 120 routes. The routes changed after the cache was written:
delete the cache file and reload.
```

After `useRouteCache()` returned `true`:

```
Route cache misuse: respond() call #0 registers GET /health => HealthController::ok after useRouteCache()
returned true, and the cache file /var/cache/app/jagua-routes-4f2a9c.php holds GET /users/[i:id] =>
UserController::show at that position. Register every route in the route file that runs only when
useRouteCache() returns false; deleting the cache file does not fix this.
```

A closure is shown as `{closure}`; a lazy callback as `Class::method`; a name as ` (name: user)` after the
callback; no method as `*`; several methods joined with `|`. The path shown is the namespace followed by the path.

### Cacheable callbacks

Cacheable: `[Class::class, 'method']` (lazy), `'Class::method'`, a function name, a class name. Not cacheable: a
Closure, `[$object, 'method']`, an invokable object. The source is what the app passed to `respond()`, before the
wrap into a Closure; on the first hit `wrapCallback($source)` rebuilds the same Closure `respond()` would have built.

### Index

- `FilterRefineRouteIndex` gains export and import of its state, as in the prototype: the paths, the paths by literal
  prefix, the next ordinal, and per ordinal either a built Route or a spec to build it.
- Filterable routes from the cache are built on their first hit (`findPossibleRoutes()` candidates, and every one when
  it returns all filterable routes).
- Middleware and custom-regex routes are tested on every dispatch: they are built at import. They are few.
- `addRoute()` gains the ordinal for a live closure route in replay mode, so it lands at its original position.
  A placed ordinal must be below the imported next ordinal and free, else `InvalidRouteOrdinalException`
  (internal misuse: a `LogicException`, listed unchecked in phpstan.neon).
- The cache format covers the index algorithm: `FilterRefineRouteIndex::CACHE_FORMAT` (an int) is part of the file's
  format check, and a unit test pins `md5(LITERAL_PREFIX . PIECES)`, so a change to the index regexes fails that test
  until the constant is bumped. A Jagua upgrade with the same cache path then records again instead of misrouting.
  The stored route regexes are covered the same way: a unit test pins the md5 of the regexes a set of routes compiles
  to, so a change to `RouteRegexCompiler` or `Route::compileRegexp()` fails it until `RouteCache::FORMAT` is bumped.
- A URI longer than the index key limit, or one that hits a PCRE limit, builds every filterable route: the same cost
  as without the cache, bounded.

### Building a cached route: the custom factory

On the first hit of a cached entry: `wrapCallback(source)`; save the factory namespace, set it to the entry's
namespace; `routeFactory->build(closure, path input, method, name)`; restore the namespace (in `finally`). Then the
rebuilt Route's `namespace . originalPath` and `getName()` must equal the entry's recorded outputs, else throw
`RouteCacheException` naming the route and saying the route factory must build the same path and name for the same
inputs, or the cache must be off. A closure entry is never rebuilt from the cache: asking for one that the route
file has not registered yet (a `getPathFor()` before the replay is over) throws `RouteCacheException` saying so.

A factory that rewrites paths the same way every time (for example a `/v1` prefix) works, because the
index holds the recorded output and the rebuild gives it again; only a factory whose output changes between
requests throws, and that factory is a bug with or without the cache. The default `RouteFactory` always passes.
A stored `'Class::method'` that is no longer callable (a method a deploy removed while the cache file stayed) throws
`RouteCacheException` too, with the route and the callback in the message. A stored function name whose function is
gone throws `InvalidCallableException` when the route runs.

### Named routes and `routes()`

- The cache holds the name => ordinal map, names taken from the built routes. `getPathFor($name)` builds that
  route if needed. When two routes share a name, `getPathFor()` throws `DuplicateRouteNameException` for any name,
  with the same pair of routes as `RouteCollection::prepareNamed()` reports without the cache (the `duplicate` key,
  computed when the cache is recorded).
- Once `routes()` was called, `getPathFor()` reads the names from the collection, as without the cache: a route
  added through `routes()->addRoute()` is found, and one that reuses a cached name throws
  `DuplicateRouteNameException`.
- `routes()` (the public `RouteCollection`) builds every cached route: correct, but it costs the uncached price. It
  is not on the dispatch path; the docblock says so. With a loaded cache the collection holds exactly the index
  routes in registration order; routes a caller added to an injected collection are replaced: the cache and a
  hand-filled collection do not mix.

### Cache state and clearing

- `Router::routeCacheState(): RouteCacheState`, a backed enum: `Off` (no `useRouteCache()`), `Record`, `Warm`
  (route file skipped), `CacheWithClosures`, `CacheWithSetup` (the setup flag forced the replay). It makes a silent
  replay visible to a health check or a log line.
- `Router::clearRouteCache(string $file): bool` (static): removes the file and calls `opcache_invalidate()`. It
  checks the path as `useRouteCache()` does, and returns `false` when the file is still there. OPcache
  memory belongs to the PHP-FPM pool: from the CLI it clears only the CLI's own OPcache, so the README says to call
  it from a request served by the pool, or to delete the file and reload the web server gracefully.

### Route names and the `respond()` signature

- `respond(HttpMethod|string|array|null $method = null, ?string $path = '*', callable|array|string|null $callback = null,
  ?string $name = null): void`. The name goes to `AbstractRouteFactory::build()`, which already takes `$name`.
- `get()`, `post()`, `put()`, `delete()`, `patch()`, `options()`, `head()` gain `?string $name = null` and return
  `void`. `middleware()` returns `void` and takes no name: a middleware has no URL to generate.
- `Route::setName()` is removed, with what only a name changed after registration needed: the static
  `Route::$nameChanges` counter, `Route::nameChanges()`, `Route::markNameIndexed()` and the stale-name-keys check
  in `DataCollection\RouteCollection` (`$preparedNameChanges`, the `isNamePrepared` compare in `prepareNamed()`).
  `Route::getName()` stays.
- Code and tests that read the returned Route use `routes()` or `match()` instead.
- CHANGELOG 4.0.0-alpha3 (BC breaks, no UPGRADING entry needed): `respond()` and the helpers return `void`; `setName()`
  removed in favour of `name:`.

## Constraints

- PHP 8.3, PHPStan level of the repo, lines at most 120 chars, `declare(strict_types=1)` in new files.
- The cache file is PHP code that Jagua includes: it must live outside the web root, in a directory only the app user
  can write. `var_export` escapes every string, so a route path cannot inject code. README says so.
- opcache caches the file only when it is older than `opcache.file_update_protection` (2 s): the first requests after
  a deploy may compile it; this is expected.
- The cache needs OPcache: without it the `include` compiles the file on every request (about 1.8 ms for 1000
  routes), no gain over registering. README says so.
- Performance bar: warm request at most 30 us for 1000 routes (prototype: 24 us), measured with `opcache.enable_cli=1`,
  `opcache.jit=off` and `opcache.file_update_protection=0`, as soon as the warm path exists.
- The cache path: absolute, in a directory only the app user can write, never `/tmp` or `sys_get_temp_dir()`.
- PHPStan: every new `@throws` follows the repo's checked-exceptions rules; `RouteCacheException` is unchecked.
- CI runs Infection on the changed lines with `--min-msi=80`: the tests must kill the mutants of every compared
  field, every setup hook and every failure branch.

## Documentation

The README gets a "Route cache" section: the usage block; that a deploy needs a new file name (build id from something
every deploy changes) and any other route change needs the file deleted and a graceful reload of the web server (or
`clearRouteCache()` from the pool), in plain words: a hotfix that removes a route without either keeps serving it;
cacheable callbacks and why closures cost every request; route names through `name:`; the route file rule (route
registrations and unconditional setup calls only, every route inside the `if`); the setup calls guard (put handlers
before `useRouteCache()` to keep the skip) and `routeCacheState()`; the stale exceptions and their unchecked status
for PHPStan; the custom factory rule; `routes()` cost; routes registered after the first `match()`; the security
warning on request-dependent route files (below); the file permissions and path note; OPcache required; no benefit
in worker mode; numbers (warm vs 2.3 ms, 1000 routes).

## Out of scope

- The PSR-7 bridge (branch `feat/psr7-bridge`) is not part of this work. When it lands it adapts to this design: a
  handler class name is cacheable, a `RequestHandlerInterface` instance is not.

- Route registration that depends on the request (a route file required only for some URIs, hosts or env values):
  the first request would write a partial cache. A README rule covers it ("the route file must register the same
  routes on every request"), stated as a security
  warning: routes chosen by host, role or environment get frozen by whoever sends the first request (often a health
  check), which can expose routes meant for others. An app that needs that uses one cache file per variant, with the
  variant taken from an allowlist, never from a raw header such as `Host`.
