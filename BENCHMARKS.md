# Router Benchmark Tests

This benchmark suite evaluates the performance of various PHP router packages by testing their initialization, route 
registration, and dispatching efficiency under different conditions. The tests simulate real-world scenarios, 
measuring execution time and memory consumption.

## How the Benchmark Works

1. **Test Execution**  
   - Each router is tested across multiple predefined scenarios.  
   - Tests include both static and dynamic routes, with and without wildcards.  

2. **Performance Measurement**  
   - Each test is executed **20 times per router** to ensure consistent results.  
   - The **median execution time** is used to reduce the impact of outliers.  
   - Peak memory usage is recorded during execution.  

3. **Results and Ranking**  
   - The fastest router is ranked **#1** based on median execution time.  
   - A percentage comparison shows how each router performs relative to the fastest one.  
   - Memory usage is also measured and ranked.

## Test Structure

Each test follows a structured process:

- **Router Initialization** – The router is initialized before each test.  
- **Route Registration** – A predefined set of routes is registered.  
- **Request Dispatching** – The router processes test requests and returns responses.  
- **Result Validation** – The response is compared to the expected output to ensure correctness.  

## Output Format

The benchmark results are presented in a table with the following columns:

| Rank | Router | Time (ms) | Time (%) | Peak Memory (MB) | Memory (%) |
|------|--------|----------|---------|-----------------|-----------|
| 1    | Jagua | 10.2  | 100%   | 1.2         | 100%     |
| 2    | AnotherRouter | 12.5 | 122% | 1.4         | 116%     |

- **Time (%)** compares execution time to the fastest router.  
- **Memory (%)** compares peak memory usage.  

## Why This Matters

Efficient routing is essential for high-performance web applications. By running standardized tests across different 
routers and using the median execution time, this benchmark provides a clear and objective comparison of their efficiency.

## Ease of Use & Implementation  

While these benchmarks highlight the performance of each tested router, another crucial factor is **how easy they are 
to use in a project**. If you check the **`src/Routers`** directory, you’ll find the adapter files that show how each 
router is set up. The complexity of implementation varies significantly: some routers require minimal setup, while
others need more configuration to get started. Additionally, some routers include extra features that are **not 
covered in this benchmark** but may be valuable depending on your needs. Be sure to explore these details when 
choosing a router!
## Packages

| Name | Package | Version |
|-----------|-------------|-----------|
| Laravel | [illuminate/routing](https://github.com/illuminate/routing) | v13.46.0 |
| Symfony | [symfony/routing](https://symfony.com/doc/current/routing.html) | v8.2.1 |
| SymfonyCompiled | [symfony/routing](https://symfony.com/doc/current/routing.html) | v8.2.1 |
| Jagua | [matecat/jagua](https://github.com/matecat/jagua) | 4.0.0-alpha3-dev |
| JaguaCached | [matecat/jagua](https://github.com/matecat/jagua) | 4.0.0-alpha3-dev |
| FastRoute | [nikic/fast-route](https://github.com/nikic/FastRoute) | 1.4.0 |
| FastRouteCached | [nikic/fast-route](https://github.com/nikic/FastRoute) | 1.4.0 |
| Nette | [nette/routing](https://github.com/nette/routing) | dev-master |
| Laminas | [laminas/laminas-router](https://github.com/laminas/laminas-router) | 3.17.0 |
| Aura | [aura/router](https://github.com/auraphp/Aura.Router) | 3.4.2 |
| Sunrise | [sunrise/http-router](https://github.com/sunrise-php/http-router) | v3.4.0 |
| SunriseCached | [sunrise/http-router](https://github.com/sunrise-php/http-router) | v3.4.0 |
| Spiral | [spiral/router](https://spiral.dev/docs/http-routing) | 3.19.0 |
| League | [league/route](https://route.thephpleague.com) | 7.0.0 |
| LeagueCached | [league/route](https://route.thephpleague.com) | 7.0.0 |


## Router features

Routers are included only if their repository is not archived, has a commit in the last 18 months, and supports PHP 8.3 or later.

The suites measure only the features they exercise; routers without a feature in the table are compared only on what they support.

| Router | Regex/typed params | Closure handlers | Class/controller handlers | HTTP method matching | Negated routes | Catch-all/wildcard routes |
| --- | --- | --- | --- | --- | --- | --- |
| Jagua | yes [1] | yes | yes | yes | yes | yes |
| Jagua (cached) | yes [1] | yes [4] | yes | yes | yes | yes |
| Laravel | yes | yes | yes | yes | **no** | yes |
| Symfony Router | yes | partial [2] | partial [2] | yes | **no** | yes |
| Symfony (compiled) | yes | partial [2] | partial [2] | yes | **no** | yes |
| FastRoute | yes | partial [2] | partial [2] | yes | **no** | yes |
| FastRoute (cached) | yes | partial [2] | partial [2] | yes | **no** | yes |
| Nette | yes | partial [2] | partial [2] | partial [3] | **no** | yes |
| Laminas Router | yes | partial [2] | partial [2] | partial [3] | **no** | yes |
| Aura Router | yes | partial [2] | partial [2] | yes | **no** | yes |
| Sunrise HTTP Router | yes | yes | yes | yes | **no** | yes |
| Sunrise HTTP Router (cached) | yes | yes | yes | yes | **no** | yes |
| Spiral Router | yes | yes | yes | yes | **no** | yes |
| League Route | yes | yes | yes | yes | **no** | yes |
| League Route (cached) | yes | yes | yes | yes | **no** | yes |

The "Symfony (compiled)" and "FastRoute (cached)" rows read a compiled matcher from a PHP cache file. The cache is
written with `var_export`, so it cannot hold closures or objects: the adapter maps a route name to the handler.
The "Jagua (cached)" row reads its routes from Jagua's route cache file (`Router::useRouteCache()`): with a warm
cache it skips the route registration, and Jagua builds a route only when a request matches it.
The "League Route (cached)" row reads FastRoute's dispatch data through League's own `Cache\Router` and PSR-16
`FileCache`. The "Sunrise HTTP Router (cached)" row reads Sunrise's route descriptors, with precompiled patterns,
from a PSR-16 file cache. Both caches are serialized files, so OPcache cannot keep them in memory.
The result tables do not rank these five: with a warm cache they skip part or all of the route compilation. Each
suite ranks the routers that build their routes at run time, and lists the five below the ranking as reference rows.

1. Fixed types `[i:]`, `[a:]`, `[h:]`, `[s:]`, `[*:]`, `[**:]`, and full custom-regex routes with the `@` prefix.
2. The router keeps the handler as a route value and returns it with the match; the adapter calls it.
3. A route can be restricted to a method (Nette `Route::Method`, Laminas `Method` child route), but a mismatch is a
   plain "no match": no 405 and no list of allowed methods.
4. Jagua stores a closure route in its cache only as "run the route file": a request then registers the routes
   again (replay). To keep the cache warm, the adapter registers a lazy callback for each route and its lazy
   callback factory maps that callback to the closure.


## Benchmark Results

These tests was run **2026-12-19 00:32:23** on PHP version: **8.4.28**

The Jagua rows were measured with matecat/jagua 4.0.0-alpha3-dev (branch refactor/middleware-first, commit ebba295
and the change that sends the output of the default dispatch without a buffer), whose route index is
`FilterRefineRouteIndex` with prefix groups, and which adds the route cache. Jagua dispatches in
its default mode and sends the response, as an application does: the output goes to the client with no buffer
in between, while the other routers return what the handler returns. PHP-FPM runs with
`fastcgi_finish_request()` disabled, because the `send()` of Jagua calls it and the benchmark must go on to write
its timings. This is the best of three runs, by the sum of the Jagua times. The "Jagua (cached)",
"Symfony (compiled)" and "FastRoute (cached)" rows
read their routes from a PHP file written by the first request of each suite; a warm-up run wrote the files before
the measured runs, so those rows show a warm cache. They are listed under each ranking, not in it, with percentages
against the fastest ranked router. "Jagua (cached)" builds a route on its first match: in suites 8 to 10, where one
request dispatches every route, it does the work of the registration anyway and is slower than "Jagua".
Run `tools/bench/` (see `tools/bench/README.md`) for Jagua-only numbers.
The Aura Router, Sunrise HTTP Router, Spiral Router and League Route rows come from one later run
(**2026-12-19 15:14:36**), on the same machine and setup; the other rows come from the run above.
Suites 3 and 4 register 500 routes and dispatch one request to the 51st route. Aura Router and Sunrise HTTP
Router try the routes in registration order and compile a route's pattern only when they reach it, so they stop
after 51 routes. Jagua, FastRoute and Symfony build the matcher for all 500 routes first. Suites 5 to 7 dispatch
the last route, and suites 8 to 10 dispatch every route; there the order-based routers try every route.



### Router Initialization Performance Test 

This test measures **how quickly the router initializes** when called **1000 times**. It helps determine the overhead of 
setting up the router repeatedly. A slower result here could indicate an expensive initialization process.

`Test Suite #1:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Sunrise HTTP Router** | 0.01 | 100% | 0.355 | 100% |
| 2 | **League Route** | 0.123 | 1230% | 0.355 | 100% |
| 3 | **FastRoute** | 0.145 | 1450% | 0.357 | 101% |
| 4 | **Symfony Router** | 0.245 | 2450% | 0.349 | 98% |
| 5 | **Aura Router** | 0.498 | 4980% | 1.858 | 523% |
| 6 | **Jagua** | 0.547 | 5470% | 0.358 | 101% |
| 7 | **Laminas Router** | 2.688 | 26880% | 0.672 | 189% |
| 8 | **Nette** | 3.742 | 37420% | 0.36 | 101% |
| 9 | **Laravel** | 7.783 | 77830% | 6.113 | 1722% |
| 10 | **Spiral Router** | 40.169 | 401690% | 0.459 | 129% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Sunrise HTTP Router**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| League Route (cached) | 0.013 | 130% | 0.355 | 100% |
| Sunrise HTTP Router (cached) | 0.013 | 130% | 0.355 | 100% |
| FastRoute (cached) | 0.016 | 160% | 0.349 | 98% |
| Symfony (compiled) | 0.256 | 2560% | 0.349 | 98% |
| Jagua (cached) | 0.53 | 5300% | 0.358 | 101% |


### Router Initialization and Route Registration Performance Test (Static Routes) 

This test measures **how efficiently the router initializes and registers routes**. It generates **500 static routes** with up to **6 segments** each 
and registers them as closure-based routes.
The total time reflects how fast the router can complete this process.

`Test Suite #2:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Sunrise HTTP Router** | 0.095 | 100% | 1.186 | 100% |
| 2 | **League Route** | 0.124 | 131% | 1.55 | 131% |
| 3 | **Aura Router** | 0.145 | 153% | 1.226 | 103% |
| 4 | **FastRoute** | 0.167 | 176% | 0.91 | 77% |
| 5 | **Symfony Router** | 0.249 | 262% | 1.345 | 113% |
| 6 | **Jagua** | 0.284 | 299% | 1.108 | 93% |
| 7 | **Nette** | 0.53 | 558% | 1.715 | 145% |
| 8 | **Laravel** | 0.702 | 739% | 1.381 | 116% |
| 9 | **Laminas Router** | 0.963 | 1014% | 2.525 | 213% |
| 10 | **Spiral Router** | 3.898 | 4103% | 1.576 | 133% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Sunrise HTTP Router**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Sunrise HTTP Router (cached) | 0.107 | 113% | 1.077 | 91% |
| FastRoute (cached) | 0.114 | 120% | 1.071 | 90% |
| League Route (cached) | 0.122 | 128% | 1.469 | 124% |
| Jagua (cached) | 0.124 | 131% | 0.965 | 81% |
| Symfony (compiled) | 0.301 | 317% | 1.209 | 102% |


### Router Dispatch Performance Test (Dynamic Routes) 

This test measures how efficiently the router initializes, registers, and dispatches routes, as a PHP request does.
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**, and registers
them as closure-based routes. However, **only a single predefined route is
dispatched**, and this same route is used for all routers to ensure consistent results. The benchmark reflects the time 
taken for the **entire process**, including initializing the router, registering all routes, and dispatching 
**one specific route**.

`Test Suite #3:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Aura Router** | 0.254 | 100% | 0.904 | 100% |
| 2 | **Sunrise HTTP Router** | 0.32 | 126% | 0.863 | 95% |
| 3 | **Jagua** | 0.336 | 132% | 1.057 | 117% |
| 4 | **Symfony Router** | 0.419 | 165% | 1.119 | 124% |
| 5 | **FastRoute** | 0.607 | 239% | 1.065 | 118% |
| 6 | **Nette** | 1.025 | 404% | 2.066 | 229% |
| 7 | **League Route** | 1.033 | 407% | 1.749 | 193% |
| 8 | **Laravel** | 1.128 | 444% | 1.162 | 129% |
| 9 | **Laminas Router** | 1.93 | 760% | 2.81 | 311% |
| 10 | **Spiral Router** | 3.91 | 1539% | 1.246 | 138% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Aura Router**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.12 | 47% | 0.741 | 82% |
| Jagua (cached) | 0.166 | 65% | 0.834 | 92% |
| Symfony (compiled) | 0.3 | 118% | 0.865 | 96% |
| League Route (cached) | 0.583 | 230% | 1.966 | 217% |
| Sunrise HTTP Router (cached) | 0.989 | 389% | 3.7 | 409% |


### Router Dispatch Performance Test (Static Routes) 

This test is similar to Test 3 but with static routes, it measures how efficiently the router initializes, registers, and dispatches routes.
It generates **500 static routes** with up to **6 segments** each and registers them as closure-based routes.
However, **only a single predefined route is
dispatched**, and this same route is used for all routers to ensure consistent results. The benchmark reflects the time 
taken for the **entire process**, including initializing the router, registering all routes, and dispatching 
**one specific route**.

`Test Suite #4:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute** | 0.169 | 100% | 0.91 | 100% |
| 2 | **Aura Router** | 0.231 | 137% | 1.248 | 137% |
| 3 | **Sunrise HTTP Router** | 0.233 | 138% | 1.218 | 134% |
| 4 | **Symfony Router** | 0.318 | 188% | 1.397 | 154% |
| 5 | **Jagua** | 0.338 | 200% | 1.178 | 129% |
| 6 | **League Route** | 0.468 | 277% | 1.597 | 175% |
| 7 | **Nette** | 0.514 | 304% | 1.715 | 188% |
| 8 | **Laravel** | 0.961 | 569% | 1.443 | 159% |
| 9 | **Laminas Router** | 1.302 | 770% | 2.525 | 277% |
| 10 | **Spiral Router** | 5.378 | 3182% | 1.576 | 173% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.109 | 64% | 1.071 | 118% |
| Jagua (cached) | 0.167 | 99% | 0.965 | 106% |
| Symfony (compiled) | 0.31 | 183% | 1.209 | 133% |
| League Route (cached) | 0.49 | 290% | 1.826 | 201% |
| Sunrise HTTP Router (cached) | 1.493 | 883% | 3.996 | 439% |


### Router Dispatch Performance Longest Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LONGEST route is dispatched**.

`Test Suite #5:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.389 | 100% | 1.072 | 100% |
| 2 | **Aura Router** | 0.817 | 210% | 0.923 | 86% |
| 3 | **Symfony Router** | 0.872 | 224% | 1.446 | 135% |
| 4 | **Sunrise HTTP Router** | 1.215 | 312% | 0.901 | 84% |
| 5 | **Nette** | 1.458 | 375% | 2.079 | 194% |
| 6 | **FastRoute** | 1.741 | 448% | 1.065 | 99% |
| 7 | **Laminas Router** | 1.767 | 454% | 2.812 | 262% |
| 8 | **Laravel** | 1.947 | 501% | 1.529 | 143% |
| 9 | **League Route** | 2.384 | 613% | 1.75 | 163% |
| 10 | **Spiral Router** | 4.25 | 1093% | 1.475 | 138% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.157 | 40% | 0.741 | 69% |
| Jagua (cached) | 0.19 | 49% | 0.834 | 78% |
| Symfony (compiled) | 0.343 | 88% | 0.866 | 81% |
| League Route (cached) | 0.578 | 149% | 1.967 | 183% |
| Sunrise HTTP Router (cached) | 0.988 | 254% | 3.701 | 345% |


### Router Dispatch Performance Last Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.

`Test Suite #6:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.345 | 100% | 1.043 | 100% |
| 2 | **FastRoute** | 0.654 | 190% | 1.064 | 102% |
| 3 | **Aura Router** | 1.014 | 294% | 0.941 | 90% |
| 4 | **League Route** | 1.172 | 340% | 1.749 | 168% |
| 5 | **Nette** | 1.324 | 384% | 2.104 | 202% |
| 6 | **Symfony Router** | 1.625 | 471% | 1.989 | 191% |
| 7 | **Sunrise HTTP Router** | 1.739 | 504% | 0.964 | 92% |
| 8 | **Laminas Router** | 2.086 | 605% | 2.811 | 270% |
| 9 | **Laravel** | 2.982 | 864% | 2.032 | 195% |
| 10 | **Spiral Router** | 4.292 | 1244% | 1.562 | 150% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.176 | 51% | 0.741 | 71% |
| Jagua (cached) | 0.181 | 52% | 0.834 | 80% |
| Symfony (compiled) | 0.321 | 93% | 0.866 | 83% |
| League Route (cached) | 0.548 | 159% | 1.966 | 188% |
| Sunrise HTTP Router (cached) | 1.05 | 304% | 3.7 | 355% |


### Router Class-Based Dispatch Performance Test (Dynamic Routes) 

This test measures **how efficiently the router handles Class-based route dispatching**. It generates **500 routes** with up to **6 segments**, 
including **2 dynamic/wildcard segments**, and maps them to methods within a predefined class. Each route is registered as a Class-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.
The benchmark also reflects the router’s performance in handling Class-based route resolution.

`Test Suite #7:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.423 | 100% | 1.253 | 100% |
| 2 | **FastRoute** | 0.659 | 156% | 1.182 | 94% |
| 3 | **Aura Router** | 1.052 | 249% | 1.079 | 86% |
| 4 | **League Route** | 1.147 | 271% | 2.15 | 172% |
| 5 | **Nette** | 1.347 | 318% | 2.298 | 183% |
| 6 | **Laminas Router** | 1.409 | 333% | 2.961 | 236% |
| 7 | **Sunrise HTTP Router** | 1.76 | 416% | 1.109 | 89% |
| 8 | **Symfony Router** | 1.8 | 426% | 2.119 | 169% |
| 9 | **Laravel** | 3.172 | 750% | 2.117 | 169% |
| 10 | **Spiral Router** | 4.345 | 1027% | 1.7 | 136% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.16 | 38% | 0.859 | 69% |
| Jagua (cached) | 0.16 | 38% | 0.631 | 50% |
| Symfony (compiled) | 0.328 | 78% | 1.01 | 81% |
| League Route (cached) | 0.629 | 149% | 2.351 | 188% |
| Sunrise HTTP Router (cached) | 1.073 | 254% | 3.845 | 307% |


### Router Large-Scale Route Handling Performance Test (Dynamic Routes) 

This is a **synthetic** scale test: no web server runs a router this way. It generates **1,000 routes** with up
to **6 segments**, including **2 dynamic/wildcard segments**. The timer covers router creation, the registration of
every route and **one dispatch of each route**, and every response is checked. The result is the combined cost of
registering and matching many routes. A PHP-FPM request registers the routes and dispatches one of them (tests 3 to
7); a worker-mode runtime registers once and then only dispatches (test 10). A route cache gains nothing here,
because every route is still loaded and built.

`Test Suite #8:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 6.719 | 100% | 2.136 | 100% |
| 2 | **League Route** | 18.534 | 276% | 3.516 | 165% |
| 3 | **Symfony Router** | 41.423 | 617% | 3.695 | 173% |
| 4 | **Sunrise HTTP Router** | 73.665 | 1096% | 1.57 | 74% |
| 5 | **FastRoute** | 115.24 | 1715% | 2.12 | 99% |
| 6 | **Spiral Router** | 130.646 | 1944% | 2.717 | 127% |
| 7 | **Laravel** | 146.529 | 2181% | 4.508 | 211% |
| 8 | **Laminas Router** | 194.373 | 2893% | 5.265 | 246% |
| 9 | **Nette** | 233.035 | 3468% | 3.848 | 180% |
| 10 | **Aura Router** | 748.286 | 11137% | 1.51 | 71% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 1.423 | 21% | 1.378 | 65% |
| Jagua (cached) | 6.563 | 98% | 2.536 | 119% |
| FastRoute (cached) | 12.27 | 183% | 1.116 | 52% |
| Sunrise HTTP Router (cached) | 71.546 | 1065% | 7.041 | 330% |
| League Route (cached) | 402.417 | 5989% | 5.068 | 237% |


### Router GET and POST on the Same Paths Performance Test (Dynamic Routes) 

This is a **synthetic** test: no web server runs a router this way. It measures **how efficiently the router
tells HTTP methods apart**. It generates **1,000 routes** with up to **6 segments**, including
**2 dynamic/wildcard segments**, and registers **every path twice**: a **GET** handler and a **POST** handler that
return different results (2,000 routes in total). The timer covers router creation, the registration of every
route and **one dispatch of each path as GET and as POST**, and every response is checked against the handler of
that method. The result is the cost of registering the routes and matching both the path and the HTTP method. For
the request models of real servers, see tests 3 to 7 (PHP-FPM) and test 10 (worker mode).

`Test Suite #9:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 16.149 | 100% | 4.126 | 100% |
| 2 | **League Route** | 36.366 | 225% | 6.617 | 160% |
| 3 | **Symfony Router** | 165.627 | 1026% | 6.911 | 167% |
| 4 | **Sunrise HTTP Router** | 263.717 | 1633% | 2.659 | 64% |
| 5 | **Spiral Router** | 312.262 | 1934% | 4.901 | 119% |
| 6 | **Laravel** | 329.897 | 2043% | 8.622 | 209% |
| 7 | **Laminas Router** | 376.705 | 2333% | 6.652 | 161% |
| 8 | **FastRoute** | 452.744 | 2804% | 3.777 | 92% |
| 9 | **Nette** | 536.02 | 3319% | 7.213 | 175% |
| 10 | **Aura Router** | 2949.832 | 18266% | 2.542 | 62% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 3.469 | 21% | 2.366 | 57% |
| Jagua (cached) | 15.193 | 94% | 5.287 | 128% |
| FastRoute (cached) | 25.395 | 157% | 1.841 | 45% |
| Sunrise HTTP Router (cached) | 262.672 | 1627% | 13.668 | 331% |
| League Route (cached) | 1264.753 | 7832% | 9.73 | 236% |


### Router Warm Dispatch Performance Test (Dynamic Routes) 

This test measures **dispatch alone, on a router that is already built**, as in a worker-mode runtime (RoadRunner,
FrankenPHP, Swoole) that keeps the router in memory between requests. It uses the **1,000 routes of test 8**
(up to **6 segments**, **2 dynamic segments**). Router creation, route registration and **one warm-up pass** that
dispatches every route once run **before** the timer starts. The timer measures **10 passes**, each dispatching
every route once: **10,000 dispatches**.

`Test Suite #10:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 43.168 | 100% | 2.136 | 100% |
| 2 | **League Route** | 161.265 | 374% | 3.516 | 165% |
| 3 | **Symfony Router** | 381.191 | 883% | 3.695 | 173% |
| 4 | **Sunrise HTTP Router** | 701.304 | 1625% | 1.57 | 74% |
| 5 | **FastRoute** | 1144.073 | 2650% | 2.12 | 99% |
| 6 | **Spiral Router** | 1223.283 | 2834% | 3.075 | 144% |
| 7 | **Laravel** | 1349.2 | 3125% | 4.511 | 211% |
| 8 | **Laminas Router** | 1772.505 | 4106% | 4.747 | 222% |
| 9 | **Nette** | 2197.601 | 5091% | 3.848 | 180% |
| 10 | **Aura Router** | 7495.942 | 17365% | 1.511 | 71% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 6.841 | 16% | 1.314 | 62% |
| Jagua (cached) | 52.641 | 122% | 2.537 | 119% |
| FastRoute (cached) | 118.575 | 275% | 1.038 | 49% |
| Sunrise HTTP Router (cached) | 708.03 | 1640% | 2.275 | 107% |
| League Route (cached) | 4077.837 | 9446% | 5.069 | 237% |
## How to Run Benchmarks

### 1. Prerequisites
Make sure you have the following installed:
- **Docker**
- **Docker Compose**

### 2. Clone the Repository
Clone or download this repository to your local machine:
```bash
git clone https://github.com/follestad/php-router-benchmark.git
cd php-router-benchmark
```

### 3. Start the Benchmark Environment
Use **Docker Compose** to start the PHP-FPM container:
```bash
docker compose up -d
```
This will set up the environment needed for testing. You can check public/index.php for details on how the benchmark 
runs or visit http://localhost for additional instructions.

### 4. Install or Update Dependencies
Before running the benchmark, install or update dependencies:
```bash
sh benchmark.sh composer install  # For first-time setup
sh benchmark.sh composer update   # To update dependencies
sh benchmark.sh composer require .../...   # To add new packages
```
### 5. Run the Benchmark
Execute the following command to run the benchmark:
```bash
sh benchmark.sh run
```
### 6. Viewing Results
After running the benchmark, results will be **saved to /result/README.md**.
If the benchmark completes successfully, you can copy this file to replace the main README.
This will update the project documentation with the latest benchmark results.

## Understanding Router Implementations
If you’re curious about how different routers are implemented, check out the `src/Routers` directory.
Some routers require minimal setup, while others need more extensive configuration. For example:
- **Symfony and Laravel** require more extensive configuration.
- **Jagua** passes the route parameters in a `Request` object, so its handlers need a different signature, see `src/TestCode/...` files for examples.

Exploring these implementations can give you insight into the trade-offs between simplicity and flexibility in different routing solutions

## Contributing & Disclaimer
Want to contribute? Feel free to fork the repository, add new router packages, or improve existing implementations 
by submitting a pull request!

You can find each package’s implementation under the `src/Routers` directory. Keep in mind that the test setups are
based on official documentation and guides, but they may not always represent the absolute best or most optimized 
configuration for every router. Some routers required small adjustments to fit the test structure, but these should 
have minimal impact on performance.

Some routers offer caching or compilation features to improve speed. **Symfony (compiled)** and **FastRoute (cached)**
measure them: routes are still registered on every request, and only the compiled matcher is read from a PHP cache
file in `var/cache/`. **Jagua (cached)** reads its routes from a cache file in `var/cache/` and skips the route
registration. **League Route (cached)** and **Sunrise HTTP Router (cached)** register their routes on every request
and read the compiled data from a serialized cache file in `var/cache/`. The first request of a suite builds each
file. The other routers run without caching.


## Credits
- [Kristoffer Follestad](https://github.com/follestad)
- [Máté Kocsis](https://github.com/kocsismate)

A huge thanks to [Máté Kocsis](https://github.com/kocsismate) for the inspiration behind this project. Many parts of 
the implementation are based on his excellent work in [php-di-container-benchmarks](https://github.com/kocsismate/php-di-container-benchmarks).
