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
| 1    | FastRouter | 10.2  | 100%   | 1.2         | 100%     |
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
| FastRoute | [nikic/fast-route](https://github.com/nikic/FastRoute) | 1.4.0 |
| FastRouteCached | [nikic/fast-route](https://github.com/nikic/FastRoute) | 1.4.0 |
| Nette | [nette/routing](https://github.com/nette/routing) | dev-master |
| Laminas | [laminas/laminas-router](https://github.com/laminas/laminas-router) | 3.17.0 |


## Router features

Routers are included only if their repository is not archived, has a commit in the last 18 months, and supports PHP 8.3 or later.

The suites measure only the features they exercise; routers without a feature in the table are compared only on what they support.

| Router | Regex/typed params | Closure handlers | Class/controller handlers | HTTP method matching | Negated routes | Catch-all/wildcard routes |
| --- | --- | --- | --- | --- | --- | --- |
| Laravel | yes | yes | yes | yes | **no** | yes |
| Symfony Router | yes | partial [2] | partial [2] | yes | **no** | yes |
| Symfony (compiled) | yes | partial [2] | partial [2] | yes | **no** | yes |
| Jagua | not checked | not checked | not checked | not checked | not checked | not checked |
| FastRoute | yes | partial [2] | partial [2] | yes | **no** | yes |
| FastRoute (cached) | yes | partial [2] | partial [2] | yes | **no** | yes |
| Nette | yes | partial [2] | partial [2] | partial [3] | **no** | yes |
| Laminas Router | yes | partial [2] | partial [2] | partial [3] | **no** | yes |

The "Symfony (compiled)" and "FastRoute (cached)" rows read a compiled matcher from a PHP cache file. The cache is
written with `var_export`, so it cannot hold closures or objects: the adapter maps a route name to the handler.
The result tables do not rank these two: with a warm cache they skip route registration, and their routes cannot
use closures. Each suite ranks the routers that register their routes at run time, and lists the two below the
ranking as reference rows.

1. Fixed types `[i:]`, `[a:]`, `[h:]`, `[s:]`, `[*:]`, `[**:]`, and full custom-regex routes with the `@` prefix.
2. The router keeps the handler as a route value and returns it with the match; the adapter calls it.
3. A route can be restricted to a method (Nette `Route::Method`, Laminas `Method` child route), but a mismatch is a
   plain "no match": no 405 and no list of allowed methods.


## Benchmark Results

These tests was run **2026-12-14 19:43:02** on PHP version: **8.4.28**

The Jagua rows were measured with matecat/jagua 4.0.0-alpha3-dev (branch refactor/route-matcher), whose route index is
`FilterRefineRouteIndex` with prefix groups, whose `Request` builds its headers on the first `headers()` call,
whose `dispatch()` no longer builds the route name keys, and whose `respond()` keeps the routes out of the route
collection until `routes()`. This is the best of three runs, by the sum of the Jagua times. The "Symfony (compiled)"
and "FastRoute (cached)" rows read their compiled routes from a PHP file written by the first request of
each suite; in this run the files already existed, so those rows show a warm cache. They are listed
under each ranking, not in it, with percentages against the fastest ranked router. Run `tools/bench/`
(see `tools/bench/README.md`) for Jagua-only numbers.



### Router Initialization Performance Test 

This test measures **how quickly the router initializes** when called **1000 times**. It helps determine the overhead of 
setting up the router repeatedly. A slower result here could indicate an expensive initialization process.

`Test Suite #1:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute** | 0.135 | 100% | 0.358 | 100% |
| 2 | **Symfony Router** | 0.235 | 174% | 0.349 | 97% |
| 3 | **Jagua** | 0.783 | 580% | 0.357 | 100% |
| 4 | **Laminas Router** | 2.527 | 1872% | 0.672 | 188% |
| 5 | **Nette** | 3.521 | 2608% | 0.36 | 101% |
| 6 | **Laravel** | 6.846 | 5071% | 3.543 | 990% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.015 | 11% | 0.349 | 97% |
| Symfony (compiled) | 0.23 | 170% | 0.349 | 97% |


### Router Initialization and Route Registration Performance Test (Static Routes) 

This test measures **how efficiently the router initializes and registers routes**. It generates **500 static routes** with up to **6 segments** each 
and registers them as closure-based routes.
The total time reflects how fast the router can complete this process.

`Test Suite #2:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute** | 0.164 | 100% | 0.91 | 100% |
| 2 | **Symfony Router** | 0.228 | 139% | 1.337 | 147% |
| 3 | **Jagua** | 0.238 | 145% | 1.107 | 122% |
| 4 | **Nette** | 0.426 | 260% | 1.715 | 188% |
| 5 | **Laravel** | 0.606 | 370% | 1.381 | 152% |
| 6 | **Laminas Router** | 0.83 | 506% | 2.525 | 277% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.101 | 62% | 1.071 | 118% |
| Symfony (compiled) | 0.275 | 168% | 1.209 | 133% |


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
| 1 | **Jagua** | 0.292 | 100% | 1.073 | 100% |
| 2 | **Symfony Router** | 0.377 | 129% | 1.119 | 104% |
| 3 | **FastRoute** | 0.574 | 197% | 1.065 | 99% |
| 4 | **Laravel** | 0.959 | 328% | 1.162 | 108% |
| 5 | **Nette** | 0.977 | 335% | 2.066 | 193% |
| 6 | **Laminas Router** | 1.521 | 521% | 2.81 | 262% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.109 | 37% | 0.741 | 69% |
| Symfony (compiled) | 0.295 | 101% | 0.865 | 81% |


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
| 1 | **FastRoute** | 0.168 | 100% | 0.91 | 100% |
| 2 | **Symfony Router** | 0.292 | 174% | 1.397 | 154% |
| 3 | **Jagua** | 0.312 | 186% | 1.194 | 131% |
| 4 | **Nette** | 0.461 | 274% | 1.715 | 188% |
| 5 | **Laravel** | 0.806 | 480% | 1.443 | 159% |
| 6 | **Laminas Router** | 1.171 | 697% | 2.525 | 277% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **FastRoute**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.101 | 60% | 1.071 | 118% |
| Symfony (compiled) | 0.287 | 171% | 1.209 | 133% |


### Router Dispatch Performance Longest Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LONGEST route is dispatched**.

`Test Suite #5:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.299 | 100% | 1.088 | 100% |
| 2 | **Symfony Router** | 0.906 | 303% | 1.546 | 142% |
| 3 | **Nette** | 1.34 | 448% | 2.083 | 191% |
| 4 | **Laminas Router** | 1.549 | 518% | 2.812 | 258% |
| 5 | **FastRoute** | 1.865 | 624% | 1.065 | 98% |
| 6 | **Laravel** | 2.045 | 684% | 1.655 | 152% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.134 | 45% | 0.741 | 68% |
| Symfony (compiled) | 0.286 | 96% | 0.866 | 80% |


### Router Dispatch Performance Last Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.

`Test Suite #6:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.29 | 100% | 1.059 | 100% |
| 2 | **FastRoute** | 0.616 | 212% | 1.064 | 100% |
| 3 | **Nette** | 1.205 | 416% | 2.104 | 199% |
| 4 | **Laminas Router** | 1.33 | 459% | 2.811 | 265% |
| 5 | **Symfony Router** | 1.393 | 480% | 1.989 | 188% |
| 6 | **Laravel** | 2.568 | 886% | 2.032 | 192% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.146 | 50% | 0.741 | 70% |
| Symfony (compiled) | 0.303 | 104% | 0.866 | 82% |


### Router Class-Based Dispatch Performance Test (Dynamic Routes) 

This test measures **how efficiently the router handles Class-based route dispatching**. It generates **500 routes** with up to **6 segments**, 
including **2 dynamic/wildcard segments**, and maps them to methods within a predefined class. Each route is registered as a Class-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.
The benchmark also reflects the router’s performance in handling Class-based route resolution.

`Test Suite #7:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 0.371 | 100% | 1.261 | 100% |
| 2 | **FastRoute** | 0.624 | 168% | 1.182 | 94% |
| 3 | **Nette** | 1.28 | 345% | 2.298 | 182% |
| 4 | **Laminas Router** | 1.351 | 364% | 2.961 | 235% |
| 5 | **Symfony Router** | 1.695 | 457% | 2.119 | 168% |
| 6 | **Laravel** | 3.046 | 821% | 2.117 | 168% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| FastRoute (cached) | 0.153 | 41% | 0.859 | 68% |
| Symfony (compiled) | 0.406 | 109% | 1.01 | 80% |


### Router Large-Scale Route Handling Performance Test (Dynamic Routes) 

This test measures **how efficiently the router handles a large number of registered routes**. It generates **1,000 routes** 
with up to **6 segments**, including **2 dynamic/wildcard segments**. After initialization and registration, **each route is dispatched 
once** to validate its response. 
The benchmark reflects the average the overall performance in handling a high number of routes efficiently.

`Test Suite #8:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 6.92 | 100% | 2.149 | 100% |
| 2 | **Symfony Router** | 41.451 | 599% | 3.695 | 172% |
| 3 | **FastRoute** | 112.632 | 1628% | 2.12 | 99% |
| 4 | **Laravel** | 141.493 | 2045% | 4.508 | 210% |
| 5 | **Laminas Router** | 172.343 | 2491% | 5.265 | 245% |
| 6 | **Nette** | 218.469 | 3157% | 3.848 | 179% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 1.333 | 19% | 1.378 | 64% |
| FastRoute (cached) | 11.512 | 166% | 1.116 | 52% |


### Router GET and POST on the Same Paths Performance Test (Dynamic Routes) 

This test measures **how efficiently the router tells HTTP methods apart**. It generates **1,000 routes** with up to
**6 segments**, including **2 dynamic/wildcard segments**, and registers **every path twice**: a **GET** handler and a
**POST** handler that return different results (2,000 routes in total). After initialization and registration, **each path
is dispatched once as GET and once as POST**, and every response is checked against the handler of that method.
The benchmark reflects the cost of matching both the path and the HTTP method.

`Test Suite #9:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Jagua** | 16.079 | 100% | 4.14 | 100% |
| 2 | **Symfony Router** | 157.057 | 977% | 6.911 | 167% |
| 3 | **Laravel** | 292.998 | 1822% | 8.622 | 208% |
| 4 | **Laminas Router** | 344.147 | 2140% | 6.652 | 161% |
| 5 | **FastRoute** | 424.402 | 2639% | 3.777 | 91% |
| 6 | **Nette** | 498.048 | 3098% | 7.213 | 174% |

Reference, not ranked (compiled routes read from a warm cache; percentages against **Jagua**):

| Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| ------------- | ------ | ------- | ------ | ------ |
| Symfony (compiled) | 2.81 | 17% | 2.366 | 57% |
| FastRoute (cached) | 22.994 | 143% | 1.841 | 44% |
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
- **Klein** passes the route parameters in a `Request` object, so its handlers need a different signature, see `src/TestCode/...` files for examples.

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
file in `var/cache/`. The first request of a suite builds that file. The other routers run without caching.


## Credits
- [Kristoffer Follestad](https://github.com/follestad)
- [Máté Kocsis](https://github.com/kocsismate)

A huge thanks to [Máté Kocsis](https://github.com/kocsismate) for the inspiration behind this project. Many parts of 
the implementation are based on his excellent work in [php-di-container-benchmarks](https://github.com/kocsismate/php-di-container-benchmarks).
