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

The "Symfony (compiled)" and "FastRoute (cached)" rows read a compiled matcher from a PHP cache file. The cache is
written with `var_export`, so it cannot hold closures or objects: the adapter maps a route name to the handler.
The "Jagua (cached)" row reads its routes from Jagua's route cache file (`Router::useRouteCache()`): with a warm
cache it skips the route registration, and Jagua builds a route only when a request matches it.
The result tables do not rank these three: with a warm cache they skip route registration. Each suite ranks the
routers that register their routes at run time, and lists the three below the ranking as reference rows.

1. Fixed types `[i:]`, `[a:]`, `[h:]`, `[s:]`, `[*:]`, `[**:]`, and full custom-regex routes with the `@` prefix.
2. The router keeps the handler as a route value and returns it with the match; the adapter calls it.
3. A route can be restricted to a method (Nette `Route::Method`, Laminas `Method` child route), but a mismatch is a
   plain "no match": no 405 and no list of allowed methods.
4. Jagua stores a closure route in its cache only as "run the route file": a request then registers the routes
   again (replay). To keep the cache warm, the adapter registers a lazy callback for each route and its lazy
   callback factory maps that callback to the closure.


## Benchmark Results

These tests was run **2026-12-17 16:47:15** on PHP version: **8.4.28**

The Jagua rows were measured with matecat/jagua 4.0.0-alpha3-dev (branch refactor/middleware-first, commit ffd7421),
whose route index is `FilterRefineRouteIndex` with prefix groups, and which adds the route cache. This is the best of
three runs, by the sum of the Jagua times. The "Jagua (cached)", "Symfony (compiled)" and "FastRoute (cached)" rows
read their routes from a PHP file written by the first request of each suite; a warm-up run wrote the files before
the measured runs, so those rows show a warm cache. They are listed under each ranking, not in it, with percentages
against the fastest ranked router. "Jagua (cached)" builds a route on its first match: in suites 8 to 10, where one
request dispatches every route, it does the work of the registration anyway and is slower than "Jagua".
Run `tools/bench/` (see `tools/bench/README.md`) for Jagua-only numbers.



### Router Initialization Performance Test 

This test measures **how quickly the router initializes** when called **1000 times**. It helps determine the overhead of 
setting up the router repeatedly. A slower result here could indicate an expensive initialization process.

`Test Suite #1:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute** | 0.143 | 100% | 0.357 | 100% |
| 2 | **Symfony Router** | 0.242 | 169% | 0.349 | 98% |
| 3 | **Jagua** | 0.848 | 593% | 0.358 | 100% |
| 4 | **Laminas Router** | 2.7 | 1888% | 0.672 | 188% |
| 5 | **Nette** | 3.707 | 2592% | 0.36 | 101% |
| 6 | **Laravel** | 7.008 | 4901% | 6.113 | 1712% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.016 | 11% | 0.349 | 98% |
| Symfony (compiled) | 0.241 | 169% | 0.349 | 98% |
| Jagua (cached) | 0.847 | 592% | 0.358 | 100% |


### Router Initialization and Route Registration Performance Test (Static Routes) 

This test measures **how efficiently the router initializes and registers routes**. It generates **500 static routes** with up to **6 segments** each 
and registers them as closure-based routes.
The total time reflects how fast the router can complete this process.

`Test Suite #2:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute** | 0.169 | 100% | 0.91 | 100% |
| 2 | **Symfony Router** | 0.263 | 156% | 1.345 | 148% |
| 3 | **Jagua** | 0.267 | 158% | 1.109 | 122% |
| 4 | **Nette** | 0.46 | 272% | 1.715 | 188% |
| 5 | **Laravel** | 0.672 | 398% | 1.381 | 152% |
| 6 | **Laminas Router** | 0.873 | 517% | 2.525 | 277% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.105 | 62% | 1.071 | 118% |
| Jagua (cached) | 0.115 | 68% | 0.973 | 107% |
| Symfony (compiled) | 0.299 | 177% | 1.209 | 133% |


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
| 1 | **Jagua** | 0.345 | 100% | 1.072 | 100% |
| 2 | **Symfony Router** | 0.429 | 124% | 1.119 | 104% |
| 3 | **FastRoute** | 0.601 | 174% | 1.065 | 99% |
| 4 | **Nette** | 0.985 | 286% | 2.066 | 193% |
| 5 | **Laravel** | 1.056 | 306% | 1.162 | 108% |
| 6 | **Laminas Router** | 1.688 | 489% | 2.81 | 262% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.132 | 38% | 0.741 | 69% |
| Jagua (cached) | 0.163 | 47% | 0.842 | 79% |
| Symfony (compiled) | 0.336 | 97% | 0.865 | 81% |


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
| 1 | **FastRoute** | 0.173 | 100% | 0.91 | 100% |
| 2 | **Symfony Router** | 0.314 | 182% | 1.397 | 154% |
| 3 | **Jagua** | 0.332 | 192% | 1.193 | 131% |
| 4 | **Nette** | 0.503 | 291% | 1.715 | 188% |
| 5 | **Laravel** | 0.839 | 485% | 1.443 | 159% |
| 6 | **Laminas Router** | 1.213 | 701% | 2.525 | 277% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.114 | 66% | 1.071 | 118% |
| Jagua (cached) | 0.153 | 88% | 0.973 | 107% |
| Symfony (compiled) | 0.312 | 180% | 1.209 | 133% |


### Router Dispatch Performance Longest Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LONGEST route is dispatched**.

`Test Suite #5:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.397 | 100% | 1.088 | 100% |
| 2 | **Symfony Router** | 0.787 | 198% | 1.407 | 129% |
| 3 | **Nette** | 1.28 | 322% | 2.08 | 191% |
| 4 | **Laminas Router** | 1.666 | 420% | 2.812 | 258% |
| 5 | **FastRoute** | 2.155 | 543% | 1.065 | 98% |
| 6 | **Laravel** | 2.327 | 586% | 1.74 | 160% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.15 | 38% | 0.741 | 68% |
| Jagua (cached) | 0.16 | 40% | 0.843 | 77% |
| Symfony (compiled) | 0.359 | 90% | 0.866 | 80% |


### Router Dispatch Performance Last Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.

`Test Suite #6:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.323 | 100% | 1.059 | 100% |
| 2 | **FastRoute** | 0.646 | 200% | 1.064 | 100% |
| 3 | **Nette** | 1.239 | 384% | 2.104 | 199% |
| 4 | **Laminas Router** | 1.392 | 431% | 2.811 | 265% |
| 5 | **Symfony Router** | 1.488 | 461% | 1.989 | 188% |
| 6 | **Laravel** | 2.701 | 836% | 2.032 | 192% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.154 | 48% | 0.741 | 70% |
| Jagua (cached) | 0.161 | 50% | 0.842 | 80% |
| Symfony (compiled) | 0.316 | 98% | 0.866 | 82% |


### Router Class-Based Dispatch Performance Test (Dynamic Routes) 

This test measures **how efficiently the router handles Class-based route dispatching**. It generates **500 routes** with up to **6 segments**, 
including **2 dynamic/wildcard segments**, and maps them to methods within a predefined class. Each route is registered as a Class-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.
The benchmark also reflects the router’s performance in handling Class-based route resolution.

`Test Suite #7:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.389 | 100% | 1.268 | 100% |
| 2 | **FastRoute** | 0.65 | 167% | 1.182 | 93% |
| 3 | **Nette** | 1.341 | 345% | 2.298 | 181% |
| 4 | **Laminas Router** | 1.436 | 369% | 2.961 | 234% |
| 5 | **Symfony Router** | 1.487 | 382% | 2.119 | 167% |
| 6 | **Laravel** | 2.927 | 752% | 2.117 | 167% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Jagua (cached) | 0.151 | 39% | 0.632 | 50% |
| FastRoute (cached) | 0.155 | 40% | 0.859 | 68% |
| Symfony (compiled) | 0.329 | 85% | 1.01 | 80% |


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
| 1 | **Jagua** | 6.739 | 100% | 2.149 | 100% |
| 2 | **Symfony Router** | 41.514 | 616% | 3.695 | 172% |
| 3 | **FastRoute** | 115.527 | 1714% | 2.12 | 99% |
| 4 | **Laravel** | 143.661 | 2132% | 4.508 | 210% |
| 5 | **Laminas Router** | 181.828 | 2698% | 5.265 | 245% |
| 6 | **Nette** | 219.16 | 3252% | 3.848 | 179% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 1.468 | 22% | 1.378 | 64% |
| Jagua (cached) | 7.743 | 115% | 2.657 | 124% |
| FastRoute (cached) | 12.183 | 181% | 1.116 | 52% |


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
| 1 | **Jagua** | 14.775 | 100% | 4.139 | 100% |
| 2 | **Symfony Router** | 161.918 | 1096% | 6.911 | 167% |
| 3 | **Laravel** | 298.552 | 2021% | 8.622 | 208% |
| 4 | **Laminas Router** | 353.797 | 2395% | 6.652 | 161% |
| 5 | **FastRoute** | 424.217 | 2871% | 3.777 | 91% |
| 6 | **Nette** | 502.48 | 3401% | 7.213 | 174% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 2.909 | 20% | 2.366 | 57% |
| Jagua (cached) | 16.775 | 114% | 5.513 | 133% |
| FastRoute (cached) | 24.363 | 165% | 1.841 | 44% |


### Router Warm Dispatch Performance Test (Dynamic Routes) 

This test measures **dispatch alone, on a router that is already built**, as in a worker-mode runtime (RoadRunner,
FrankenPHP, Swoole) that keeps the router in memory between requests. It uses the **1,000 routes of test 8**
(up to **6 segments**, **2 dynamic segments**). Router creation, route registration and **one warm-up pass** that
dispatches every route once run **before** the timer starts. The timer measures **10 passes**, each dispatching
every route once: **10,000 dispatches**.

`Test Suite #10:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 42.075 | 100% | 2.149 | 100% |
| 2 | **Symfony Router** | 371.268 | 882% | 3.695 | 172% |
| 3 | **FastRoute** | 1107.685 | 2633% | 2.12 | 99% |
| 4 | **Laravel** | 1343.57 | 3193% | 4.511 | 210% |
| 5 | **Laminas Router** | 1732.325 | 4117% | 4.747 | 221% |
| 6 | **Nette** | 2129.866 | 5062% | 3.848 | 179% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 6.827 | 16% | 1.314 | 61% |
| Jagua (cached) | 44.847 | 107% | 2.657 | 124% |
| FastRoute (cached) | 117.62 | 280% | 1.038 | 48% |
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
registration. The first request of a suite builds each file. The other routers run without caching.


## Credits
- [Kristoffer Follestad](https://github.com/follestad)
- [Máté Kocsis](https://github.com/kocsismate)

A huge thanks to [Máté Kocsis](https://github.com/kocsismate) for the inspiration behind this project. Many parts of 
the implementation are based on his excellent work in [php-di-container-benchmarks](https://github.com/kocsismate/php-di-container-benchmarks).
