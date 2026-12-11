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
| Klein | [matecat/klein](https://github.com/matecat/klein) | 4.0.0-dev |
| FastRoute | [nikic/fast-route](https://github.com/nikic/FastRoute) | 1.4.0 |
| FastRouteCached | [nikic/fast-route](https://github.com/nikic/FastRoute) | 1.4.0 |
| Nette | [nette/routing](https://github.com/nette/routing) | dev-master |
| Laminas | [laminas/laminas-router](https://github.com/laminas/laminas-router) | 3.17.0 |


## Router features

Routers are included only if their repository is not archived, has a commit in the last 18 months, and supports PHP 8.3 or later.

The suites measure only the features they exercise; routers without a feature in the table are compared only on what they support.

| Router | Regex/typed params | Closure handlers | Class/controller handlers | HTTP method matching | Negated routes | Catch-all/wildcard routes |
| --- | --- | --- | --- | --- | --- | --- |
| Klein | yes [1] | yes | yes | yes | yes | yes |
| Laravel | yes | yes | yes | yes | **no** | yes |
| Symfony Router | yes | partial [2] | partial [2] | yes | **no** | yes |
| Symfony (compiled) | yes | partial [2] | partial [2] | yes | **no** | yes |
| FastRoute | yes | partial [2] | partial [2] | yes | **no** | yes |
| FastRoute (cached) | yes | partial [2] | partial [2] | yes | **no** | yes |
| Nette | yes | partial [2] | partial [2] | partial [3] | **no** | yes |
| Laminas Router | yes | partial [2] | partial [2] | partial [3] | **no** | yes |

The "Symfony (compiled)" and "FastRoute (cached)" rows read a compiled matcher from a PHP cache file. The cache is
written with `var_export`, so it cannot hold closures or objects: the adapter maps a route name to the handler.

1. Fixed types `[i:]`, `[a:]`, `[h:]`, `[s:]`, `[*:]`, `[**:]`, and full custom-regex routes with the `@` prefix.
2. The router keeps the handler as a route value and returns it with the match; the adapter calls it.
3. A route can be restricted to a method (Nette `Route::Method`, Laminas `Method` child route), but a mismatch is a
   plain "no match": no 405 and no list of allowed methods.


## Benchmark Results

These tests was run **2026-12-11 16:35:56** on PHP version: **8.4.28**

The Klein rows were measured with matecat/klein 4.0.0-dev, whose route index is `FilterRefineRouteIndex`
with prefix groups, whose `Request` builds its headers on the first `headers()` call, whose `dispatch()`
no longer builds the route name keys, and whose `respond()` keeps the routes out of the route collection
until `routes()`. This is the best of three runs, by the sum of the Klein times. The "Symfony (compiled)"
and "FastRoute (cached)" rows read their compiled routes from a PHP file written by the first request of
each suite; in this run the files already existed, so those rows show a warm cache. Run `tools/bench/`
(see `tools/bench/README.md`) for Klein-only numbers.



### Router Initialization Performance Test 

This test measures **how quickly the router initializes** when called **1000 times**. It helps determine the overhead of 
setting up the router repeatedly. A slower result here could indicate an expensive initialization process.

`Test Suite #1:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute (cached)** | 0.016 | 100% | 0.349 | 100% |
| 2 | **FastRoute** | 0.16 | 1000% | 0.358 | 103% |
| 3 | **Symfony Router** | 0.257 | 1606% | 0.349 | 100% |
| 4 | **Symfony (compiled)** | 0.263 | 1644% | 0.349 | 100% |
| 5 | **Klein** | 0.985 | 6156% | 0.357 | 102% |
| 6 | **Laminas Router** | 2.811 | 17569% | 0.672 | 193% |
| 7 | **Nette** | 4.469 | 27931% | 0.36 | 103% |
| 8 | **Laravel** | 7.698 | 48113% | 3.543 | 1015% |


### Router Initialization and Route Registration Performance Test (Static Routes) 

This test measures **how efficiently the router initializes and registers routes**. It generates **500 static routes** with up to **6 segments** each 
and registers them as closure-based routes.
The total time reflects how fast the router can complete this process.

`Test Suite #2:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute (cached)** | 0.117 | 100% | 1.071 | 100% |
| 2 | **FastRoute** | 0.184 | 157% | 0.91 | 85% |
| 3 | **Symfony Router** | 0.298 | 255% | 1.338 | 125% |
| 4 | **Klein** | 0.299 | 256% | 1.107 | 103% |
| 5 | **Symfony (compiled)** | 0.355 | 303% | 1.209 | 113% |
| 6 | **Nette** | 0.703 | 601% | 1.715 | 160% |
| 7 | **Laravel** | 1.08 | 923% | 1.381 | 129% |
| 8 | **Laminas Router** | 1.189 | 1016% | 2.525 | 236% |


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
| 1 | **FastRoute (cached)** | 0.136 | 100% | 0.741 | 100% |
| 2 | **Klein** | 0.553 | 407% | 1.073 | 145% |
| 3 | **Symfony (compiled)** | 0.57 | 419% | 0.865 | 117% |
| 4 | **FastRoute** | 0.749 | 551% | 1.065 | 144% |
| 5 | **Symfony Router** | 0.84 | 618% | 1.119 | 151% |
| 6 | **Nette** | 1.126 | 828% | 2.066 | 279% |
| 7 | **Laravel** | 1.92 | 1412% | 1.162 | 157% |
| 8 | **Laminas Router** | 2.161 | 1589% | 2.81 | 379% |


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
| 1 | **FastRoute (cached)** | 0.133 | 100% | 1.071 | 100% |
| 2 | **FastRoute** | 0.189 | 142% | 0.91 | 85% |
| 3 | **Klein** | 0.392 | 295% | 1.194 | 111% |
| 4 | **Symfony (compiled)** | 0.447 | 336% | 1.209 | 113% |
| 5 | **Symfony Router** | 0.458 | 344% | 1.397 | 130% |
| 6 | **Nette** | 0.726 | 546% | 1.715 | 160% |
| 7 | **Laminas Router** | 1.685 | 1267% | 2.525 | 236% |
| 8 | **Laravel** | 1.734 | 1304% | 1.443 | 135% |


### Router Dispatch Performance Longest Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LONGEST route is dispatched**.

`Test Suite #5:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute (cached)** | 0.214 | 100% | 0.741 | 100% |
| 2 | **Klein** | 0.403 | 188% | 1.088 | 147% |
| 3 | **Symfony (compiled)** | 0.418 | 195% | 0.866 | 117% |
| 4 | **Symfony Router** | 1.062 | 496% | 1.431 | 193% |
| 5 | **Nette** | 1.609 | 752% | 2.086 | 281% |
| 6 | **FastRoute** | 2.354 | 1100% | 1.065 | 144% |
| 7 | **Laminas Router** | 3.281 | 1533% | 2.812 | 379% |
| 8 | **Laravel** | 4.124 | 1927% | 1.681 | 227% |


### Router Dispatch Performance Last Route Test (Dynamic Routes) 

This test measures the router's "full short-lived process lifecycle". 
It generates **500 dynamic routes** with up to **6 segments**, including **2 dynamic/wildcard segments**. 
Each route is registered as a closure-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.

`Test Suite #6:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute (cached)** | 0.279 | 100% | 0.741 | 100% |
| 2 | **Symfony (compiled)** | 0.382 | 137% | 0.866 | 117% |
| 3 | **Klein** | 0.434 | 156% | 1.059 | 143% |
| 4 | **FastRoute** | 0.865 | 310% | 1.064 | 144% |
| 5 | **Nette** | 1.642 | 589% | 2.104 | 284% |
| 6 | **Laminas Router** | 1.68 | 602% | 2.811 | 380% |
| 7 | **Symfony Router** | 2.065 | 740% | 1.989 | 269% |
| 8 | **Laravel** | 4.865 | 1744% | 2.032 | 274% |


### Router Class-Based Dispatch Performance Test (Dynamic Routes) 

This test measures **how efficiently the router handles Class-based route dispatching**. It generates **500 routes** with up to **6 segments**, 
including **2 dynamic/wildcard segments**, and maps them to methods within a predefined class. Each route is registered as a Class-based route. **Only the LAST route is dispatched**.
Dispatching the last route measure the worst-case O(n) lookup when iterating on a route list.
The benchmark also reflects the router’s performance in handling Class-based route resolution.

`Test Suite #7:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **FastRoute (cached)** | 0.225 | 100% | 0.859 | 100% |
| 2 | **Symfony (compiled)** | 0.368 | 164% | 1.01 | 118% |
| 3 | **Klein** | 0.5 | 222% | 0.982 | 114% |
| 4 | **FastRoute** | 0.875 | 389% | 1.182 | 138% |
| 5 | **Symfony Router** | 1.621 | 720% | 2.119 | 247% |
| 6 | **Nette** | 1.659 | 737% | 2.298 | 268% |
| 7 | **Laminas Router** | 2.28 | 1013% | 2.961 | 345% |
| 8 | **Laravel** | 3.87 | 1720% | 2.117 | 247% |


### Router Large-Scale Route Handling Performance Test (Dynamic Routes) 

This test measures **how efficiently the router handles a large number of registered routes**. It generates **1,000 routes** 
with up to **6 segments**, including **2 dynamic/wildcard segments**. After initialization and registration, **each route is dispatched 
once** to validate its response. 
The benchmark reflects the average the overall performance in handling a high number of routes efficiently.

`Test Suite #8:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Symfony (compiled)** | 1.683 | 100% | 1.378 | 100% |
| 2 | **Klein** | 7.897 | 469% | 2.149 | 156% |
| 3 | **FastRoute (cached)** | 13.327 | 792% | 1.116 | 81% |
| 4 | **Symfony Router** | 46.25 | 2748% | 3.695 | 268% |
| 5 | **FastRoute** | 126.878 | 7539% | 2.12 | 154% |
| 6 | **Laravel** | 152.615 | 9068% | 4.508 | 327% |
| 7 | **Laminas Router** | 213.186 | 12667% | 5.265 | 382% |
| 8 | **Nette** | 227.728 | 13531% | 3.848 | 279% |


### Router GET and POST on the Same Paths Performance Test (Dynamic Routes) 

This test measures **how efficiently the router tells HTTP methods apart**. It generates **1,000 routes** with up to
**6 segments**, including **2 dynamic/wildcard segments**, and registers **every path twice**: a **GET** handler and a
**POST** handler that return different results (2,000 routes in total). After initialization and registration, **each path
is dispatched once as GET and once as POST**, and every response is checked against the handler of that method.
The benchmark reflects the cost of matching both the path and the HTTP method.

`Test Suite #9:`

| Rank | Container | Time (ms) | Time (%) | Peak Memory (MB) | Peak Memory (%) |
| --- | ------------- | ------ | ------- | ------ | ------ |
| 1 | **Symfony (compiled)** | 3.037 | 100% | 2.366 | 100% |
| 2 | **Klein** | 17.197 | 566% | 4.14 | 175% |
| 3 | **FastRoute (cached)** | 28.041 | 923% | 1.841 | 78% |
| 4 | **Symfony Router** | 166.601 | 5486% | 6.911 | 292% |
| 5 | **Laravel** | 344.354 | 11339% | 8.622 | 364% |
| 6 | **Laminas Router** | 386.946 | 12741% | 6.652 | 281% |
| 7 | **FastRoute** | 432.227 | 14232% | 3.777 | 160% |
| 8 | **Nette** | 522.02 | 17189% | 7.213 | 305% |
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
