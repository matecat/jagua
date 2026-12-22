# How Jagua works: flow diagrams

Five diagrams: how a request finds and runs its routes, how a callback can end, what the route cache
does, and how a lazy callback becomes a call. GitHub renders them; elsewhere, paste them into any Mermaid viewer.

## Routing: finding the routes of a request

`dispatch()` and `handle()` both start with `match()`, which finds the routes and runs none of them.

```mermaid
flowchart TD
    A["dispatch() or handle()"] --> B["Bind the request and the response<br/>to the service provider"]
    B --> C["match(uri, method)"]
    C --> C1{"Route cache in use?"}
    C1 -- yes --> C2["Close it: write the file on the first match,<br/>or check the replayed respond() calls"]
    C1 -- no --> D{"URI holds a NUL byte?"}
    C2 --> D
    D -- yes --> E400["HttpException 400"]
    F1["Split the URI into segments<br/>/api/v3/projects/7 gives api, v3, projects, 7"]
    M["Middleware (path * or negated)<br/>and custom regex routes (@...)<br/>skip the index: tested on every request"]
    F2["Prefix groups: keep only the paths whose<br/>plain leading segments the URI starts with"]
    F2b["Example: /api/v3/projects/[i:id] stays,<br/>/admin/users goes"]
    F3["Filter: one preg_grep() over the kept paths<br/>compares each path with the URI, segment by segment"]
    F3b["It may keep a route that cannot match,<br/>never drops one that can"]
    D -- no --> F1
    D -- no --> M
    F1 --> F2
    F2 -.- F2b
    F2 --> F3
    F3 -.- F3b
    F3 --> G1["Refine each kept route:<br/>static path: === with the URI<br/>dynamic path: its compiled regex"]
    G1 --> G2["Path matched: check the method.<br/>A path that matches with another method<br/>only counts for the 405"]
    M --> G2
    G2 --> H["MatchResult: the matching middleware,<br/>then the matching routes, in registration order"]
```

The index never runs the regex of every route. The prefix groups and the filter cut the list first, so the
refine step tests only a few routes. The first search reads every path and builds the groups for the next
ones; an index loaded from the route cache has the groups from the start.

## Routing: running the routes

The matching routes run in registration order, the middleware first. Every middleware runs. A route
answers the request when its callback ends without calling `skipThis()` or `skipRemaining()`; the value
it returns does not matter. The first route that answers stops the loop. No route answers when none
matched, when every one called `skipThis()`, or when one called `skipRemaining()`. The thick arrows are
the path of a request that a route answers.

```mermaid
flowchart TD
    H["MatchResult"] ==> MW["Run each matching middleware"]
    MW ==> RT["Run the matching routes, one at a time,<br/>until one answers"]
    RT ==> Q{"Did a route answer?<br/>(its callback ended without<br/>skipThis() or skipRemaining())"}
    Q == yes ==> P["After dispatch callbacks"]
    Q -- no --> O{"A path matched with<br/>another method?"}
    O -- yes --> E405["405 with an Allow header<br/>(OPTIONS: no error)"]
    O -- no --> E404["404"]
    E405 --> X["onHttpError() handlers"]
    E404 --> X
    X --> P
    P ==> S{"dispatch() or handle()?"}
    S == "dispatch()" ==> SEND["Capture the output,<br/>send the response"]
    S -- "handle()" --> RET["Return the response"]
```

### How one callback can end

Each route and middleware callback gets the request, the response, the service provider, the app and the
router. Its way out decides what the loop does next.

```mermaid
flowchart LR
    C["A callback runs"] -- "ends, middleware" --> N1["The next route runs"]
    C -- "ends, route" --> N2["It answered: the loop stops"]
    C -- "skipThis()" --> N3["It did not answer:<br/>the next route runs"]
    C -- "skipRemaining()" --> N4["The loop stops,<br/>no route answered"]
    C -- "throws an HttpException" --> N5["onHttpError() handlers,<br/>then after dispatch"]
    C -- "throws anything else" --> N6["onError() handler: true: then after dispatch;<br/>else the exception leaves"]
    N6 -- "no handler, or it rethrows" --> N7["The exception leaves<br/>dispatch() or handle()"]
```

A callback's return value: an `AbstractResponse` replaces the response, anything else is appended to the
body. A 400 from `match()` goes to the `onHttpError()` handlers too.

## Route cache: one file for the whole route table

Three things with similar names:

- the route file: the app's own PHP code with the `respond()` calls (one file, several, or a block of code);
- the cache file: the PHP file Jagua writes on disk (`<?php return [...]`), with the routes it recorded;
- the opcodes: the cache file compiled by PHP, kept in memory by OPcache.

The app calls `useRouteCache($file)` before its first `respond()`, and runs its route file only when the
call returns `false`:

```php
$router->onError($handler);   // before useRouteCache(): runs on every request, not recorded
if (!$router->useRouteCache('/var/cache/app/routes.php')) {
    require 'routes.php';     // the route file: skipped when the cache is Warm
}
$router->dispatch();
```

```mermaid
flowchart TD
    OC{"include the cache file.<br/>Inside the include, PHP asks OPcache:<br/>opcodes for this path?"}
    A["useRouteCache(file)"] --> OC
    OC -- yes --> OC1["Run the opcodes from shared memory:<br/>no disk read, no parse, no compile"]
    OC2["Read, parse and compile the file;<br/>OPcache keeps the opcodes<br/>for the next requests"]
    OC -- "no: first include, or OPcache<br/>saw a newer file on disk" --> OC2
    OC1 --> B{"Valid cache file?"}
    OC2 --> B
    B -- "no: missing, other format, unreadable" --> R1["State Record: return false"]
    R1 --> R2["The route file runs: each respond()<br/>registers the route and records its entry"]
    R2 --> R3["First match(): write the file<br/>(temp file, then rename)"]
    R4["Drop the old opcodes of this path from OPcache,<br/>so the next include compiles the new file"]
    R4n["A warning when<br/>opcache.restrict_api refuses"]
    R3 --> R4
    R4 -.- R4n
    R4 --> R5{"respond() after the first match()?"}
    R5 -- yes --> R6["Delete the file and log a notice:<br/>the next request records again"]
    R5 -- no --> DONE["Routes ready"]

    L1["Load the routes: middleware and custom regex<br/>routes are built now, the others when a search finds them"]
    B -- yes --> L1
    L1 --> L2{"What does the file hold?"}
    P1["State CacheWithSetup: return false.<br/>The route file runs again,<br/>so its setup calls are made"]
    P2["State CacheWithClosures: return false.<br/>The route file runs again,<br/>so its closures are registered"]
    L2 -- "setup calls: onError() and the like,<br/>after useRouteCache(), before the first match()" --> P1
    L2 -- "closure routes: a file cannot store a closure" --> P2
    L2 -- "only cacheable routes" --> W1["State Warm: return true"]
    W1 --> W2["The app skips its route file"]
    W2 --> DONE
    P1 --> P3["The route file runs again"]
    P2 --> P3
    P3 --> P4{"Each respond() equals the entry<br/>the file holds at its position?"}
    P4 -- no --> STALE["RouteCacheStaleException"]
    P4 -- "yes: cached route" --> P5["Skipped: nothing is built"]
    P4 -- "yes: closure route" --> P6["Built and put at its position"]
    P5 --> P7["First match(): the route file made<br/>one respond() per cached route?"]
    P6 --> P7
    P7 -- no --> STALE
    P7 -- yes --> DONE
```

OPcache comes in at one place: the `include` of the cache file, on every request that calls
`useRouteCache()`. Jagua does not check OPcache itself: `include` hands the path to PHP's compile step,
which OPcache takes over, and OPcache looks for the path before anything is read or parsed. The first
include compiles the file, and OPcache keeps the opcodes in the shared memory
of the PHP process pool (PHP-FPM, for example; the CLI has its own). Every later request runs those
opcodes and never reads the file. The route file itself goes through OPcache the same way, but a warm
request never includes it.

Why the write drops the old opcodes: the new file has the same path as the old one. OPcache would keep
running the old opcodes until it checks the file's timestamp again (every `opcache.revalidate_freq`
seconds), or forever with `opcache.validate_timestamps=0`. Dropping them makes the next include compile
the new file.

With OPcache, a warm request loads the whole table from memory. Without OPcache, PHP parses and compiles
the file on every request, and the gain disappears at about 500 routes.

## Lazy callbacks: the class is loaded only when the route runs

A lazy callback is `[SomeClass::class, 'method']`. Registering it loads no class.

```mermaid
flowchart TD
    A["respond(method, path, callback)"] --> B{"An array with a class name<br/>and a method name?"}
    B -- yes --> C["Wrap it in a closure:<br/>no autoload, no instance"]
    B -- no --> D{"Callable?"}
    D -- yes --> E["Use it as a closure"]
    D -- no --> P{"A string with no ::?"}
    P -- "yes, when the route runs" --> ERR["InvalidCallableException"]
    P -- "no, at registration" --> ERR
    C --> F["The route matches a request"]
    F --> G["The closure gets the five callback args:<br/>request, response, service, app, router"]
    G --> H{"setLazyCallbackFactory() set a factory?"}
    H -- yes --> I["factory(class, method, args)<br/>for example a container"]
    H -- no --> J{"Class exists, method public?"}
    J -- no --> ERR
    J -- "yes, static" --> K["SomeClass::method(...args)"]
    J -- "yes, not static" --> L["new SomeClass(), with no constructor args,<br/>then the method with the args"]
    I --> M{"Returns an AbstractResponse?"}
    K --> M
    L --> M
    M -- yes --> N["It replaces the response"]
    M -- no --> O["Appended to the body"]
```

The route cache stores a lazy callback as the pair of names, so a warm request builds the route from
the cache and still loads the class only when the route runs. A closure cannot be stored: a route file
with closure routes runs again on every request (see the route cache diagram).
