# Jagua: Routing Architecture

## Overview

**Package**: `matecat/jagua` (MIT, fork of `klein/klein.php`)
**Authors**: Chris O'Hara (original), Trevor Suarez (v2 refactorer), Domenico Lupinetti (v3 refactorer & Matecat fork maintainer)
**Requires**: PHP ≥8.3, ext-ctype, ext-fileinfo
**Namespace**: `Matecat\Jagua\` (PSR-4 → `src/Jagua/`)

The original `klein/klein.php` is abandoned. Matecat maintains its own fork with PHP 8.3+ compatibility and, crucially, a **completely rewritten routing engine**.

---

## The New Routing: Route Indexes

The original Klein (v1/v2) dispatched by **linear scan**: every request iterated through every registered route, compiling regex and testing each one. With ~365 routes in Matecat, that's expensive.

The fork splits dispatch in two. A **route index** keeps the routes that can match the URI, before any route regex runs. `RouteMatcher::match()` then tests those candidates. The index is **`FilterRefineRouteIndex`**. One `preg_grep()` keeps the candidates: over every route path on the first search, over the prefix groups of the URI after it (see "Route FRP Algorithm" below). Dispatch then runs every middleware whose path and method match, then the first route whose path and method match.

Until 3.x the index was `RadixRouteIndex`, a radix tree by longest literal prefix that ran only the routes of the deepest bucket with a path match. It was deprecated in 3.4.0 and removed in 4.0.0-alpha1.

### Architecture

```
src/Jagua/
├── Router.php                    ← Main router (registration + dispatch)
├── AbstractRouteFactory.php      ← Factory pattern for Route creation
├── Routes/
│   ├── Route.php                 ← Route definition (readonly props, lazy regex, hash identity)
│   ├── RouteFactory.php          ← Default factory (namespace-aware)
│   ├── RouteRegexCompiler.php    ← Extracted regex compilation logic
│   ├── FilterRefineRouteIndex.php ← The route index: one preg_grep over the route paths
│   ├── RouteMatcher.php          ← Internal: the routes whose path matches, with their params
│   └── MatchResult.php           ← What Router::match() returns: middleware, routes, params
```

### The Dispatch Pipeline (`Router::dispatch()` → `Router::match()` → `RouteMatcher::match()`)

```
Request URI ─┐
             ├─ index->getMiddleware() ────────── "*" (global or namespaced) and negated routes
             │     └─ kept when the method matches and, for a namespaced "*" or a negated route, the path
             │
             ├─ index->findPossibleRoutes(uri) ── every route whose path can match
             ├─ index->getRegexRoutes() ──────── custom-regex routes ("@...")
             │
             └─ For each candidate, in registration order:
                  ├─ Static route? → direct string comparison (NO regex)
                  ├─ Dynamic or custom-regex route? → compile regex (lazy, cached) → preg_match
                  ├─ Method match? → RouteMatcher::matchesMethod(): exact, case-sensitive, HEAD matches GET
                  └─ Record params, mark matched

             MatchResult(middleware, routes, params) → run every middleware, then the first route with params
```

### Middleware

Terms: a **route** is a `Route` made by `respond()`. **Middleware** is a route whose path is `*` (global, or inside a `with()` namespace) or negated (`!/admin`, `!@^/admin`). A **plain route** is every other route; a custom regex route (`@^/users/\d+$`) is a plain route. `Route::$isMiddleware` flags middleware at construction. `Router::middleware($callback, $method = null)` is `respond($method, '*', $callback)`.

`RouteMatcher::match()` returns a `MatchResult`: the middleware whose path and method match, apart from the plain routes whose path matches. Dispatch runs every middleware first, in registration order, then only the first plain route whose path and method match. Middleware runs before the route wherever it is registered; code that must run after the route goes in `afterDispatch()`. Example with the routes in this order:

```php
$router->middleware(function () { echo 'first|'; });
$router->respond('GET', '/users/[:name]', function () { echo 'profile|'; });
$router->respond('GET', '/users/new', function () { echo 'new-form|'; });
$router->middleware(function () { echo 'second|'; });
```

`GET /users/new` prints `first|second|profile|`. The later plain route does not run and does not set its named params. `skipThis()` in a plain route means "this route does not answer": the next plain route whose path and method match runs. `skipThis()` in middleware does not use up the one plain route of the request. Middleware never answers the request: a URI that only middleware matches, `*` or negated, answers 404 after it ran.

### Key Optimizations in v3

| Optimization | Where | Impact |
|---|---|---|
| **Route FRP filter** | `FilterRefineRouteIndex` | One `preg_grep()` keeps the candidates; no route regex runs on the others |
| **Static route fast-path** | `RouteMatcher::match()` | Non-dynamic routes skip regex entirely, use `===` comparison |
| **Lazy regex compilation** | `Route::getCompiledRegex()` | Regex only compiled on first match attempt, then cached |
| **Hash-based route identity** | `Route::$hash` = `hrtime(true).spl_object_hash` | O(1) keys for the matched params |
| **Readonly properties** | `Route` | PHP 8.1+ immutability, prevents accidental mutation |
| **`RouteRegexCompiler` extraction** | `RouteRegexCompiler` | Static utility class; regex logic separated from Route state |

---

## Route FRP Algorithm

`Matecat\Jagua\Routes\FilterRefineRouteIndex` is the route index since 4.0.0-alpha1. FRP stands for Filter-and-Refine Principle. A dispatch takes three steps:

1. **Filter**: one `preg_grep()` over the route paths keeps the routes whose path can match the URI. The first search reads every path; the searches after it read only the prefix groups of the URI.
2. **Refine**: `RouteMatcher::match()` tests those candidates with their own regex, as before.
3. **Pick**: every middleware whose path and method match runs, then the first route whose path and method match.

The filter never drops a route whose path matches the URI. It may keep a route that does not match: the refine step drops it.

### Registration

`addRoute(Route $route)`:

- Middleware and custom-regex routes are tested on every dispatch. `getMiddleware()` returns the middleware: the path `*` as declared, global or namespaced, and the negated routes. `getRegexRoutes()` returns the custom-regex routes (`@...`); a negated custom regex (`!@...`) is middleware. A declared `/*` is a plain path, which matches only the URI `/*`.
- Every other route: `$route->namespace . $route->originalPath` goes into the list `$paths`, and the `Route` into the list `$filterable`. The two lists share their integer keys, in registration order.

Registration does no other work: no tree, no regex. Once the paths are grouped by prefix (see "Prefix groups"), a new route also goes to its group.

### Lookup

`findPossibleRoutes(string $uri)`, for a URI that starts with `/`:

1. Split the URI on `/`. The depth is the number of segments, at most 12. A URI with more than 12 segments uses the "12 and more" pattern.
2. The key is the first segments joined by `/`, plus a final `/`. Example: `/api/v2/projects/7` gives depth 4 and key `api/v2/projects/7/`.
3. If the key is longer than 1024 bytes, return every filterable route (see "Fallbacks").
4. From the second search on, keep only the paths of the prefix groups of the URI (see "Prefix groups"). The first search keeps every path.
5. Put the key in front of every kept path: `substr_replace($paths, $key, 0, 0)`. Example subject: `api/v2/projects/7//api/v2/projects/[:id_project]`.
6. Run one `preg_grep()` with the pattern of that depth. The pattern captures the key segments as groups 1 to depth. Then it walks the route path one segment at a time: each route segment must equal the URI segment at the same position (a back-reference), or be a plain param such as `[i:id]` or `[:name]`.
7. Return the filterable routes whose keys are in the result: the candidates, in registration order.

There are 13 patterns, one per depth from 1 to 12, plus "12 and more". They are built on first use and kept in a static array. No pattern holds a URI value, so PHP's PCRE cache keeps them all. The class docblock of `FilterRefineRouteIndex` shows the full pattern for a 2-segment URI.

A URI with no leading `/` is not a real request path. One fixed pattern handles it: a route made only of plain segments needs its leading `/`, so it is dropped; every other route is kept.

`RouteMatcher::match()` tests every candidate and keeps every route whose path matches.

### Prefix groups

The literal prefix of a route path is its leading whole literal segments, at most 12, each followed by `/`. Examples: `/api/v3/projects/[i:id]` has the prefix `api/v3/`; `/[:lang]/home` has the prefix `""`. A route can match a URI only if its prefix is also a prefix of the URI segments.

The second search groups the paths by prefix. Each search after it reads the group `""` and the groups of the URI prefixes. Example: `/api/v3/jobs/42` reads the groups `""`, `api/`, `api/v3/`, `api/v3/jobs/` and `api/v3/jobs/42/`. When more than one group gives paths, `ksort()` puts them back in registration order.

A segment is whole and literal when it has none of the special chars of the route syntax, and the next segment does not start with a part that can take the `/` before it. Example: `/ab/?cd` also matches `/abcd`, so its prefix is `""`. A path with a `|` anywhere goes to the group `""`, because a `|` splits the whole route regex into alternatives. These are the `plain` and `loose` rules of `PIECES`.

The groups help only routes that start with literal segments. Routes under a param, such as `/[:lang]/...`, all go to the group `""`, which every search reads: with every route there, each search still scans every path.

In the php-router-benchmark suite 8 (1000 routes registered once, each dispatched once; PHP 8.4, Docker, 2026-12-10), Jagua took 113.6 ms without the groups and 12.7 ms with them. Symfony Router took 54.2 ms in the same run.

The first search does not group: grouping 362 MateCat paths costs about as much as two plain searches, and a request under PHP-FPM dispatches once. A request that dispatches exactly twice pays for the groups and gains little. A long-lived worker, or a router that dispatches many URIs, pays for the groups once.

### When the filter keeps a route without comparing it

A pattern compares a route with the URI only while it can read the route one whole segment at a time. Otherwise it keeps the route, and the refine step decides. These are the rules, with a route that would be lost without each one. The routes are pinned in `FilterRefineRouteIndexTest` and in the fragile table of `DifferentialMatcherTest`.

| Rule in the pattern | Route lost without it, on the URI |
|---|---|
| `[^|]*+\|`: a `|` can split the whole route regex | `/a/x/b|c?` on `/` |
| `(?!/)`: the route has no leading `/` | `[*:r]` on `/`; `.b?` on `/` |
| `loose`, "this segment is not plain" | `/a/[*:r]` on `/a/a`; `/a(/b)?` on `/a`; `/a/[:x].[:y]?` on `/a/a`; `/a/b?` on `/a/`; `/a/[i:x]-?[i:y]?-[:z]` on `/a/7--z`; `/a/[\d{2}:y]` on `/a/42` |
| `loose`, next segment starts with `?` | `/a//?b` on `/a/b`; `/a/b/?` on `/a/b`; `/[:x]/?y` on `/x.y` |
| `loose`, next segment starts with `*` | `/a/*b?` on `/a` |
| `loose`, next segment starts with `{` | `/a/{0}b?` on `/a`; `/a/{0,1}b?` on `/a` |
| `loose`, next segment starts with an optional token | `/a/[i:x]?` on `/a`; `/a/b/[:x]?-c` on `/a/b-c`; `/a/[a/b:n]?` on `/a` |
| `token` accepts only the types `a`, `h`, `i`, `s` and the empty type | `/a/[*:r]` on `/a//`; `/a/[**:r]` on `/a//` |

The walk step is atomic. When a URI segment is the text of a token (`[:a1]`), both branches of the step reach the same `/`, and retrying the other branch could only repeat the same walk. Without the atomic group, a URI made of 12 token texts costs 2^12 backtracking steps.

The patterns mirror the route syntax of `RouteRegexCompiler`. A new token type or a new special character there must be added to the `PIECES` block of the class, or the filter may drop a route. The witnesses in `FilterRefineRouteIndexTest` and the strict differential test in `DifferentialMatcherTest` guard this: keep them in CI. Infection does not mutate the text of a pattern, so the mutation score says nothing about `PIECES`.

### Fallbacks

Both return every filterable route, so the refine step tests them all. That is the cost of an ordinary 404 with the 3.x `RadixRouteIndex`, so neither adds an attack surface.

- **PCRE limit.** With `pcre.jit=0` and a low `pcre.backtrack_limit`, `preg_grep()` stops at the first subject that hits the limit and returns a partial list with no warning. The class checks `preg_last_error()`.
- **Long key.** The key is copied in front of every path, so the cost grows with the key length, not with the URI length. A URI of any length made of short segments stays cheap, because only the first 12 segments enter the key. The cap is 1024 bytes.

### Cost and limits

These are past measurements, taken before 4.0.0-alpha1 removed `RadixRouteIndex` (the 3.x index), to compare the two. MateCat table, 362 routes, `tools/bench/matecat-timing.php`, median of 200 runs, us:

| | `RadixRouteIndex` | `FilterRefineRouteIndex` |
|---|---|---|
| register 362 routes | 678 to 723 | 508 to 524 |
| dispatch a URI that hits a route | 110 to 137 | 134 to 151 |
| dispatch a 404 | 458 to 530 | 126 to 148 |
| register + dispatch, any of the 5 URIs | 788 to 1253 | 634 to 675 |

`tools/bench/scale.php`, register 10000 routes and dispatch 100, median ms: random routes 1875.0 against 99.7; every route under `/[:lang]` 4581.0 against 154.8.

- The filter is linear in the number of routes on the first search: it copies and scans every path. The searches after it scan only the prefix groups of the URI (see "Prefix groups").
- A dispatch that hits a route is up to about 35 us slower than with `RadixRouteIndex` at MateCat size (from 3 us faster to 34 us slower per URI, in the runs above). The request total is lower, because registration is about 150 to 200 us cheaper.
- The long-key copy costs memory and time, and the URI is chosen by the client. A key near the 1024-byte cap adds about 1.25 KB per filterable route to each request: about 0.45 MB at MateCat (362 routes), about 12.5 MB and 5 ms at 10000 routes. An app with tens of thousands of routes should keep this in mind.
- MateCat: with the MateCat route fixture (`tests/fixtures/matecat`), 34 dispatch lines on 15 URIs change against the 3.x dump (see `CHANGELOG.md`, "Behavior changes"). 19 lines are on four URIs where the status or `Allow` changes; they are covered by MateCat route changes already on MateCat `develop`, so the switch changes nothing there, and a MateCat branch without those route changes still shows them. The other 15 lines are on 11 URIs with twin routes, where only the `fired` list changes.

---

## Route Class (v3 Redesign)

The `Route` class was heavily refactored from v2:

- **`readonly` properties**: `$namespace`, `$callback`, `$path`, `$originalPath`, `$method`, `$isNegated`, `$isCustomRegex`, `$isNegatedCustomRegex`, `$isDynamic`, `$isNamespaceCatchAll`, `$isMiddleware`
- **No match state on the route**: `Router::dispatch()` keeps the captured params per dispatch call, keyed by the ordinal the route index gives every route. 4.0.0-alpha1 removed `Route::setRouteMatchedAgainstUri()`, `getRegexMatchingParams()`, `routeMatchedAgainstUri()` and `Route::$hash`: the per-URI state they stored was never reset, so it leaked from one dispatch to the next.
- **Method validation via enum**: `HttpMethod::tryFrom()` validates at construction, not dispatch
- **Construction-time path analysis**: `$isDynamic`, `$isCustomRegex`, `$isNegated` all computed once, checked cheaply at dispatch

---

## Route Syntax

| Token | Meaning | Regex |
|---|---|---|
| `[i:id]` | Integer | `[0-9]++` |
| `[a:name]` | Alphanumeric | `[0-9A-Za-z]++` |
| `[h:hex]` | Hex | `[0-9A-Fa-f]++` |
| `[s:slug]` | Slug | `[0-9A-Za-z-_]++` |
| `[:param]` | Anything to next `/` | `[^/]+?` |
| `[*]` | Catch-all (lazy) | `.+?` |
| `[**]` | Catch-all (possessive) | `.++` |
| `@regex` | Custom regex | Passed through |
| `!` | Negation | Negative match |
| `[create\|edit:action]` | Enumerated values | Inline alternation |

Two rules apply to every route:

- **`$` is the end of the URI.** Every compiled route regex carries the PCRE `D` modifier, custom `@regex` and `!@regex` routes included. `/users/[i:id]` does not match `"/users/42\n"`.
- **An absent optional param sets no key.** With `/a/[i:x]?/[i:y]` and `/a/5?x=7`, `paramsNamed()` has no `x`, so `param('x')` returns the query value `7`. A group that matched the empty string is still `''`.

---

## How Matecat Uses Jagua

**Entry point**: `.htaccess` → `router.php` → `Router::dispatch()`

**Route files** (7 files, ~365 routes total):

- `lib/Routes/view_routes.php`: 7 HTML page routes
- `lib/Routes/api_v1_routes.php`: legacy (proxied to v2/v3)
- `lib/Routes/api_v2_routes.php`: ~50 REST routes
- `lib/Routes/api_v3_routes.php`: ~60 modern routes
- `lib/Routes/app_routes.php`: ~100 user/auth routes
- `lib/Routes/gdrive_routes.php`: 5 GDrive integration routes
- `lib/Routes/oauth_routes.php`: OAuth callbacks

### Controller Hierarchy

```
IController (interface)
└── KleinController (params extraction, validator chain)
    └── AbstractStatefulKleinController (session)
        ├── BaseKleinViewController (PHPTAL views)
        └── AbstractDownloadController (file streaming)
```

### Route Registration Pattern

```php
// router.php defines route() helper wrapping $router->respond()
route('/api/v3/teams', 'GET', ['\Controller\API\V3\TeamsProjectsController', 'getPaginated']);

// Grouping via with()
$router->with('/api/v2/jobs/[:id_job]/[:password]', function () {
    route('', 'GET', ['Controller\API\V2\JobsController', 'show']);
    route('/comments', 'POST', ['Controller\API\V2\CommentsController', 'create']);
});
```

### Validation Middleware

Controllers override `afterConstruct()` to append validators:

```php
protected function afterConstruct(): void
{
    $this->appendValidator(new LoginValidator($this));
}
```

All validators run before the action method. Custom validators extend the `Base` class.

### Error Handling

Central error handling in `router.php`:

- `404` errors → JSON `NotFoundException` or HTML view depending on request type
- Exception mapping to HTTP status codes:
  - `ValidationError` → 400
  - `AuthenticationError` → 401
  - `AuthorizationError` → 403
  - `NotFoundException` → 404
  - `UnprocessableException` → 422
  - `PDOException` → 503
  - Default → 500

### Plugin Routes

`PluginsLoader::loadRoutes($router)` dynamically loads `manifest.php` from each plugin, registering routes under `/plugins/{feature_code}/`.

---

## Key Classes Reference

### `Matecat\Jagua\Router`: Main Router

```php
respond(method, path, callback, name?): void  // Register a route; method: HttpMethod case(s) or uppercase name(s), e.g. HttpMethod::GET
middleware(callback, method?): void      // Register a "*" route: runs before the route, on every request it matches
match(uri, method): MatchResult          // The middleware, routes and params of a request; runs nothing
with(namespace, routes): void            // Group routes under a prefix
dispatch(request?, response?, send?, capture?): void|string  // capture: DISPATCH_*; the default puts echo output before the body
handle(request, response?): AbstractResponse  // Run the routes and return the response; sends nothing (for PSR-15)
onError(callback): void                  // Register error handler: returns true, or the exception leaves
onHttpError(callback): void              // Register HTTP error handler
afterDispatch(callback): void            // Register post-dispatch callback
getPathFor(route_name, params?, flatten?): string  // Reverse routing; reads the name keys routes() builds, or the cache's name map
routes(): RouteCollection                // Every route, named ones keyed by name; respond() routes join the collection here

// Route cache (PHP-FPM): see "Route cache" in the README
useRouteCache(file): bool                // Load the cache file; true when the route file can be skipped
routeCacheState(): RouteCacheState       // Off, Record, Warm, CacheWithClosures or CacheWithSetup
Router::clearRouteCache(file): bool      // Delete the cache file and drop it from OPcache
setLogger(logger): void                  // PSR-3 logger for the route cache warnings and notices

// Convenience aliases (they pass the HttpMethod name, so the case is always right)
get(path, callback, name?): void
post(path, callback, name?): void
put(path, callback, name?): void
delete(path, callback, name?): void
patch(path, callback, name?): void
head(path, callback, name?): void
options(path, callback, name?): void

// Dispatch control
skipThis(): void        // This route does not answer: the next matching route runs
skipRemaining(): void   // Stop dispatching
abort(code?): void      // Halt with HTTP error
```

### `Matecat\Jagua\Request`

```php
paramsGet(): ReadOnlyDataCollection    // $_GET wrapper
paramsPost(): ReadOnlyDataCollection   // $_POST wrapper
paramsNamed(): ReadOnlyDataCollection  // Named route parameters; a new collection for each matching route
withParamsNamed(array): static         // A copy whose named params are the given ones; the original is unchanged
cookies(): ReadOnlyDataCollection      // $_COOKIE wrapper
server(): ReadOnlyDataCollection       // $_SERVER wrapper
headers(): ReadOnlyDataCollection      // Request headers, built from the HTTP_* and CONTENT_* server vars
files(): ReadOnlyDataCollection        // $_FILES wrapper
attributes(): DataCollection           // Mutable bag for values computed while handling the request
body(): string                    // Raw request body
param(key, default?): mixed       // Get any parameter
isSecure(): bool                  // HTTPS check
ip(): string                      // Client IP
uri(): string                     // Request URI
httpMethod(is?, allow_override?): string|bool  // HTTP method as sent, or a case-insensitive check against $is
pathname(): string                // URI path without query string
```

`ReadOnlyDataCollection` and `DataCollection` both implement `ReadableDataCollectionInterface`, so code that
only reads a collection can take that type and accept either one.

### `Matecat\Jagua\Response` (extends `AbstractResponse`)

```php
body(content?): string|static     // Get/set response body
code(code?): int|static           // Get/set HTTP status code
header(key, value?): static       // Set response header
cookie(name, value, ...): static  // Set cookie
redirect(url, code?): static      // HTTP redirect
json(data, ...): static           // Set the JSON body; dispatch() sends it
file(path, ...): static           // Send file
send(): static                    // Send the response
chunk(str?): static               // Stream: check buffers, send headers, lock, flush each piece
noCache(): static                 // Set no-cache headers
append(content): static           // Append to body
prepend(content): static          // Prepend to body
lock(): static                    // Lock response from further modification
unlock(): static                  // Unlock response
isLocked(): bool                  // Check lock state
```

### `Matecat\Jagua\ServiceProvider`

```php
flash(msg?, type?): string|void   // Flash messages
render(view, data?): void         // Render a view template
layout(layout): void              // Set layout template
escape(str): string               // HTML escape
validate(string): Validator       // Create validator for string
validateParam(param): Validator   // Create validator for request param
addValidator(name, callback): void // Register custom validator
```

### `Matecat\Jagua\Validator`

Chainable validation:

```php
notNull(): static
isLen(len): static
isInt(): static
isFloat(): static
isEmail(): static
isUrl(): static
isIp(): static
isAlpha(): static
isAlnum(): static
contains(str): static
isChars(chars): static
isRegex(pattern): static
// Custom validators via is<Method>()
```

### `Matecat\Jagua\App`

```php
register(name, callback): void   // Lazy service registration
// Magic __get/__call for registered services
```

---

## Summary

Jagua replaces linear route scanning with a **route index** + **static route fast-path** + **lazy regex compilation**, so only the candidate routes run their regex. Since 4.0.0-alpha1 the index is `Routes/FilterRefineRouteIndex`: registration only stores the route paths, and one `preg_grep()` per dispatch keeps the routes whose path can match the URI. From the second dispatch on, it reads only the paths of the URI's prefix groups. Dispatch then runs every middleware whose path and method match, then the first route whose path and method match. The 3.x `Tree/RadixRouteIndex`, which indexed literal path prefixes and ran only the deepest bucket with a path match, was removed in 4.0.0-alpha1.
