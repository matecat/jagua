<?php

/**
 * Splits the dispatch time of suite 8 (1000 routes, each dispatched once) between the route
 * lookup (RouteMatcher::match()) and the rest of Router::dispatch().
 *
 *     ROUTER_BENCH_DIR=... php -d xdebug.mode=off tools/bench/profile-dispatch.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;

$routes = benchLoadSuite(8, ['[:one]', '[:two]']);
$router = new Router();

$start = hrtime(true);
foreach ($routes as $route) {
    $router->respond('GET', $route['register'], static fn(Request $r): string => $r->one . $r->two);
}
$register = (hrtime(true) - $start) / 1e6;

// The route matcher is a private property of Router: reach it through a closure bound to the router.
$lookup = (function (string $uri): array {
    $params = [];
    return $this->routeMatcher->match($uri, 'GET', $params);
})->bindTo($router, Router::class);

// Warm up: compile the route regexes lazily, as the first dispatches would.
foreach ($routes as $route) {
    $lookup($route['path']);
}
$start = hrtime(true);
foreach ($routes as $route) {
    $lookup($route['path']);
}
$lookupTime = (hrtime(true) - $start) / 1e6;

$request = Request::createFromGlobals();
$start = hrtime(true);
foreach ($routes as $route) {
    $request->server()->set('REQUEST_URI', $route['path']);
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
