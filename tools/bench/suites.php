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

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;

/**
 * @param list<array{path: string, result: string, register: string}> $routes
 * @param list<array{path: string, result: string, register: string}> $dispatch
 */
function runSuiteOnce(array $routes, array $dispatch): float
{
    gc_collect_cycles();
    $start = hrtime(true);
    $router = new Router();
    $request = Request::createFromGlobals();
    foreach ($routes as $route) {
        $router->respond('GET', $route['register'], static fn(Request $r): string => $r->one . $r->two);
    }
    foreach ($dispatch as $test) {
        $request->server()->set('REQUEST_URI', $test['path']);
        $router->dispatch($request, capture: Router::DISPATCH_CAPTURE_AND_RETURN);
        if ($router->response()->body() !== $test['result']) {
            fwrite(STDERR, "MISMATCH {$test['path']}: '{$router->response()->body()}' != '{$test['result']}'\n");
            exit(1);
        }
    }

    return (hrtime(true) - $start) / 1e6;
}

$pickers = [
    // the route in the middle of the list
    4 => static fn(array $t): array => [$t[intdiv(count($t), 2)]],
    // the longest path
    5 => static function (array $t): array {
        usort($t, static fn(array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));
        return [$t[0]];
    },
    // the last route
    6 => static fn(array $t): array => [$t[count($t) - 1]],
    // every route
    8 => static fn(array $t): array => $t,
];

foreach ($pickers as $suite => $pick) {
    $routes = benchLoadSuite($suite, ['[:one]', '[:two]', '[:three]']);
    $dispatch = $pick($routes);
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
