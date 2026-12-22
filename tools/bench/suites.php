<?php

/**
 * php-router-benchmark suites 4, 5, 6 and 8 for Jagua, with the same data files and the same
 * adapter logic as that project: register every route, then dispatch the picked URIs and check
 * each response. Each suite runs 20 times; the median and the minimum are printed.
 *
 *     ROUTER_BENCH_DIR=... php -d xdebug.mode=off tools/bench/suites.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;

/**
 * @param list<array{path: string, result: string, register: string}> $routes
 * @param list<array{path: string, result: string, register: string}> $dispatch
 *
 * @throws InvalidArgumentException
 * @throws LockedResponseException
 */
function runSuiteOnce(array $routes, array $dispatch): float
{
    // The request data is read-only: one request per path, built before the clock starts
    $requests = array_map(
        static fn(array $test): Request => new Request([], [], [], ['REQUEST_URI' => $test['path']]),
        $dispatch
    );
    gc_collect_cycles();
    $start = hrtime(true);
    $router = new Router();
    foreach ($routes as $route) {
        // A route with params answers with them, as the expected result of suite 8 is; a static route, as in
        // suites 4 to 6, answers with its own expected result
        $result = $route['result'];
        $callback = str_contains($route['register'], '[:')
            ? static fn(Request $r): string => $r->param('one') . $r->param('two')
            : static fn(): string => $result;
        $router->respond('GET', $route['register'], $callback);
    }
    foreach ($dispatch as $i => $test) {
        $router->dispatch($requests[$i], capture: Router::DISPATCH_CAPTURE_AND_RETURN);
        if ($router->response()->body() !== $test['result']) {
            fwrite(STDERR, "MISMATCH {$test['path']}: '{$router->response()->body()}' != '{$test['result']}'\n");
            exit(1);
        }
    }

    return (hrtime(true) - $start) / 1e6;
}

/**
 * The routes a suite dispatches
 *
 * @param list<array{path: string, result: string, register: string}> $t
 *
 * @return list<array{path: string, result: string, register: string}>
 * @throws InvalidArgumentException For a suite this script does not run
 */
function pickDispatch(int $suite, array $t): array
{
    if ($suite === 5) {
        // the longest path
        usort($t, static fn(array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));

        return [$t[0]];
    }

    return match ($suite) {
        // the route in the middle of the list
        4 => [$t[intdiv(count($t), 2)]],
        // the last route
        6 => [$t[count($t) - 1]],
        // every route
        8 => $t,
        default => throw new InvalidArgumentException("Unknown suite $suite"),
    };
}

foreach ([4, 5, 6, 8] as $suite) {
    $routes = benchLoadSuite($suite, ['[:one]', '[:two]', '[:three]']);
    $dispatch = pickDispatch($suite, $routes);
    $times = [];
    for ($i = 0; $i < 20; $i++) {
        $times[] = runSuiteOnce($routes, $dispatch);
    }
    printf(
        "suite %d (%d routes, %d dispatches): median %.3f ms  min %.3f ms\n",
        $suite,
        count($routes),
        count($dispatch),
        benchMedian($times),
        min($times)
    );
}
