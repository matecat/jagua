<?php

/**
 * Splits the dispatch time of suite 8 (1000 routes, each dispatched once) between the route
 * lookup (Router::match()) and the rest of Router::dispatch().
 *
 *     ROUTER_BENCH_DIR=... php -d xdebug.mode=off tools/bench/profile-dispatch.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Routes\MatchResult;

$routes = benchLoadSuite(8, ['[:one]', '[:two]']);
$router = new Router();

$start = hrtime(true);
foreach ($routes as $route) {
    $router->respond('GET', $route['register'], static fn(Request $r): string => $r->param('one') . $r->param('two'));
}
$register = (hrtime(true) - $start) / 1e6;

// The lookup dispatch() runs: find the routes of the URI, run none.
$lookup = static fn(string $uri): MatchResult => $router->match($uri, 'GET');

// Warm up: compile the route regexes lazily, as the first dispatches would.
foreach ($routes as $route) {
    $lookup($route['path']);
}
$start = hrtime(true);
foreach ($routes as $route) {
    $lookup($route['path']);
}
$lookupTime = (hrtime(true) - $start) / 1e6;

// The request data is read-only: one request per path, built before the clock starts
$requests = array_map(
    static fn(array $route): Request => new Request([], [], [], ['REQUEST_URI' => $route['path']]),
    $routes
);
$start = hrtime(true);
foreach ($requests as $request) {
    $router->dispatch($request, capture: Router::DISPATCH_CAPTURE_AND_RETURN);
}
$dispatchTime = (hrtime(true) - $start) / 1e6;

printf(
    "register 1000: %.2f ms | 1000 dispatches: %.2f ms, of which lookup %.2f ms (%.0f%%)"
    . " | per dispatch %.1f us, lookup %.1f us\n",
    $register,
    $dispatchTime,
    $lookupTime,
    100 * $lookupTime / $dispatchTime,
    $dispatchTime,
    $lookupTime
);
