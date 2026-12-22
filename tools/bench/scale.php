<?php

/**
 * Scale and worst-case check: register 10000 routes and dispatch 100 of them, in two layouts.
 * - "random": 2 to 6 segments, 2 of them params, as php-router-benchmark generates them.
 * - "all under /[:lang]": the same routes behind a leading param, so no route has a literal
 *   prefix. This is the worst case for a prefix index.
 * The routes are generated with a fixed seed, so every run uses the same table. Needs no
 * external data.
 *
 *     php -d xdebug.mode=off tools/bench/scale.php
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;

/**
 * @return list<array{register: string, path: string, result: string}>
 */
function generateRoutes(int $count, int $seed, bool $langPrefix): array
{
    mt_srand($seed);
    $routes = [];
    $seen = [];
    while (count($routes) < $count) {
        $depth = mt_rand(2, 6);
        $paramAt = array_rand(array_flip(range(0, $depth - 1)), 2);
        $register = [];
        $path = [];
        $values = [];
        for ($i = 0; $i < $depth; $i++) {
            if (in_array($i, $paramAt, true)) {
                $name = count($values) === 0 ? 'one' : 'two';
                $value = 'v' . mt_rand(1, 999);
                $register[] = "[:$name]";
                $path[] = $value;
                $values[] = $value;
            } else {
                $literal = 's' . mt_rand(1, 50);
                $register[] = $literal;
                $path[] = $literal;
            }
        }
        $key = implode('/', $register);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $routes[] = [
            'register' => ($langPrefix ? '/[:lang]/' : '/') . $key,
            'path' => ($langPrefix ? '/en/' : '/') . implode('/', $path),
            'result' => implode('', $values),
        ];
    }

    return $routes;
}

/**
 * @param list<array{register: string, path: string, result: string}> $routes
 *
 * @throws InvalidArgumentException
 * @throws LockedResponseException
 */
function runScaleOnce(array $routes): float
{
    // The request data is read-only: one request per path, built before the clock starts
    $tests = array_slice($routes, 0, 100);
    $requests = array_map(
        static fn(array $test): Request => new Request([], [], [], ['REQUEST_URI' => $test['path']]),
        $tests
    );
    gc_collect_cycles();
    $start = hrtime(true);
    $router = new Router();
    foreach ($routes as $route) {
        $router->respond(
            'GET',
            $route['register'],
            static fn(Request $r): string => $r->param('one') . $r->param('two')
        );
    }
    foreach ($tests as $i => $test) {
        $router->dispatch($requests[$i], capture: Router::DISPATCH_CAPTURE_AND_RETURN);
        // Two random routes can match the same URI; the first registered one answers.
        if ($router->response()->body() === '') {
            fwrite(STDERR, "NO MATCH {$test['path']}\n");
            exit(1);
        }
    }

    return (hrtime(true) - $start) / 1e6;
}

foreach (['10k random' => false, '10k all under /[:lang]' => true] as $label => $langPrefix) {
    $routes = generateRoutes(10000, 42, $langPrefix);
    $times = [];
    for ($i = 0; $i < 5; $i++) {
        $times[] = runScaleOnce($routes);
    }
    printf("%-24s register 10000 + dispatch 100: median %.1f ms\n", $label, benchMedian($times));
}
