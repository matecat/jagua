<?php

/**
 * One MateCat request lifecycle: register the whole MateCat route table (from the fixture in
 * tests/fixtures/matecat/routes.json), then dispatch one request. Splits the time between
 * registration and dispatch. The requests are GETs and POSTs, one POST with the
 * X-HTTP-Method-Override header. Needs no external data.
 *
 *     php -d xdebug.mode=off tools/bench/matecat-timing.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Tests\Support\MateCatRouteTable;

$routes = MateCatRouteTable::routes();
// Method, URI, and the server vars the request adds (the headers).
$requests = [
    ['GET', '/api/v3/jobs/42/abc123/stats', []],
    ['GET', '/translate/proj/en-US-it-IT/123-1-abcdef', []],
    ['GET', '/api/v2/projects/7/pwd/urls', []],
    ['GET', '/api/app/jobs/42/abc/quality-report/segments', []],
    ['GET', '/nope/not/found', []],
    ['POST', '/api/v3/word-count/raw', []],
    ['POST', '/api/app/jobs/42/abc/segments', []],
    ['POST', '/api/v3/projects/7/pwd/cancel', []],
    ['POST', '/api/v2/payable_rate/5', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'DELETE']],
];

$register = [];
$dispatch = [];
for ($i = 0; $i < 200; $i++) {
    foreach ($requests as [$method, $uri, $headers]) {
        $label = $method . ' ' . $uri . ($headers === [] ? '' : ' (override)');
        $start = hrtime(true);
        $router = new Router();
        $router->onHttpError(static function (): void {
        });
        foreach ($routes as $route) {
            $add = static fn(Router $k) => $k->respond($route['method'], $route['path'], static function (): void {
                echo 'ok';
            });
            if ($route['namespace'] === '') {
                $add($router);
            } else {
                $router->with($route['namespace'], $add);
            }
        }
        $registered = hrtime(true);
        // As Request::createFromGlobals(), with this request's server vars.
        $server = ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method] + $headers + $_SERVER;
        $request = new Request($_GET, $_POST, $_COOKIE, $server, $_FILES);
        $router->dispatch($request, capture: Router::DISPATCH_CAPTURE_AND_RETURN);
        $done = hrtime(true);
        $register[] = ($registered - $start) / 1e3;
        $dispatch[$label][] = ($done - $registered) / 1e3;
    }
}

printf("register %d routes: median %.0f us\n", count($routes), benchMedian($register));
foreach ($dispatch as $label => $times) {
    printf("  dispatch %-62s median %.0f us\n", $label, benchMedian($times));
}
