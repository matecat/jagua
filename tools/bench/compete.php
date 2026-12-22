<?php

/**
 * Jagua against other routers on suite 8 of php-router-benchmark (1000 routes, 2 params each,
 * every route dispatched once), in one process. Registration (plus compilation) and dispatch
 * are timed apart; each router runs 15 times and the median run is printed.
 *
 *     ROUTER_BENCH_DIR=... php -d xdebug.mode=off tools/bench/compete.php <router>
 *
 * <router>: jagua, fastroute, jaunt, symfony-compiled, symfony-urlmatcher.
 *
 * The competitors are loaded from ROUTER_BENCH_DIR/vendor through a narrow autoloader, so the
 * klein package installed there is never loaded. Adapters are fair:
 * FastRoute builds its dispatcher once, and Symfony's compiled matcher is compiled once (its
 * compile time is part of "register", as a cache would hide it in production).
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;

$router = $argv[1] ?? '';
$benchDir = benchDataDir();

$vendorMap = [
    'FastRoute\\' => "$benchDir/vendor/nikic/fast-route/src/",
    'Jaunt\\' => "$benchDir/vendor/davenusbaum/jaunt/src/Jaunt/",
    'Symfony\\Component\\Routing\\' => "$benchDir/vendor/symfony/routing/",
    'Symfony\\Component\\HttpFoundation\\' => "$benchDir/vendor/symfony/http-foundation/",
    'Symfony\\Component\\Config\\' => "$benchDir/vendor/symfony/config/",
];
spl_autoload_register(static function (string $class) use ($vendorMap): void {
    foreach ($vendorMap as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
if ($router === 'fastroute') {
    require "$benchDir/vendor/nikic/fast-route/src/functions.php";
}
if (is_file("$benchDir/vendor/symfony/deprecation-contracts/function.php")) {
    require "$benchDir/vendor/symfony/deprecation-contracts/function.php";
}

/**
 * Builds the router and returns a function that dispatches one path and returns the body.
 *
 * @param list<array{path: string, result: string, register: string}> $tests
 *
 * @return callable(string): string
 *
 * @throws InvalidArgumentException
 */
function buildRouter(string $router, array $tests): callable
{
    switch ($router) {
        case 'jagua':
            $jagua = new Router();
            foreach ($tests as $test) {
                $jagua->respond(
                    'GET',
                    $test['register'],
                    static fn(Request $r): string => $r->param('one') . $r->param('two')
                );
            }
            // The request data is read-only, so each dispatch gets a request for its path, as each other router
            // gets the path
            return static function (string $path) use ($jagua): string {
                $request = new Request([], [], [], ['REQUEST_URI' => $path]);
                $jagua->dispatch($request, capture: Router::DISPATCH_CAPTURE_AND_RETURN);
                return (string)$jagua->response()->body();
            };
        case 'jaunt':
            $jaunt = new Jaunt\Router();
            foreach ($tests as $test) {
                $jaunt->add(
                    'GET',
                    str_replace(['[:one]', '[:two]'], [':one', ':two'], $test['register']),
                    static fn(string $a, string $b): string => $a . $b
                );
            }
            return static function (string $path) use ($jaunt): string {
                $route = $jaunt->match('GET', $path);
                return ($route['stack'][0])(...array_values($route['params']));
            };
        case 'fastroute':
            $collector = new FastRoute\RouteCollector(
                new FastRoute\RouteParser\Std(),
                new FastRoute\DataGenerator\GroupCountBased()
            );
            foreach ($tests as $test) {
                $collector->addRoute(
                    'GET',
                    str_replace(['[:one]', '[:two]'], ['{one}', '{two}'], $test['register']),
                    static fn(string $a, string $b): string => $a . $b
                );
            }
            $dispatcher = new FastRoute\Dispatcher\GroupCountBased($collector->getData());
            return static function (string $path) use ($dispatcher): string {
                $info = $dispatcher->dispatch('GET', $path);
                return ($info[1])(...array_values($info[2]));
            };
        case 'symfony-compiled':
        case 'symfony-urlmatcher':
            $collection = new Symfony\Component\Routing\RouteCollection();
            foreach ($tests as $i => $test) {
                $collection->add('r' . $i, new Symfony\Component\Routing\Route(
                    str_replace(['[:one]', '[:two]'], ['{one}', '{two}'], $test['register']),
                    ['_controller' => static fn(string $a, string $b): string => $a . $b]
                ));
            }
            $context = new Symfony\Component\Routing\RequestContext();
            $matcher = $router === 'symfony-compiled'
                ? new Symfony\Component\Routing\Matcher\CompiledUrlMatcher(
                    (new Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper($collection))
                        ->getCompiledRoutes(),
                    $context
                )
                : new Symfony\Component\Routing\Matcher\UrlMatcher($collection, $context);
            return static function (string $path) use ($matcher, $collection): string {
                $params = $matcher->match($path);
                $callback = $collection->get($params['_route'])->getDefault('_controller');
                return $callback($params['one'], $params['two']);
            };
        default:
            fwrite(
                STDERR,
                "Unknown router '$router'. Use jagua, fastroute, jaunt, symfony-compiled or symfony-urlmatcher.\n"
            );
            exit(1);
    }
}

/**
 * @param list<array{path: string, result: string, register: string}> $tests
 *
 * @return array{float, float} registration ms, dispatch ms
 *
 * @throws InvalidArgumentException
 */
function runCompeteOnce(string $router, array $tests): array
{
    gc_collect_cycles();
    $start = hrtime(true);
    $dispatch = buildRouter($router, $tests);
    $built = hrtime(true);
    foreach ($tests as $test) {
        if ($dispatch($test['path']) !== $test['result']) {
            fwrite(STDERR, "$router MISMATCH {$test['path']}\n");
            exit(1);
        }
    }
    $done = hrtime(true);

    return [($built - $start) / 1e6, ($done - $built) / 1e6];
}

$tests = benchLoadSuite(8, ['[:one]', '[:two]']);
$runs = [];
for ($i = 0; $i < 15; $i++) {
    $runs[] = runCompeteOnce($router, $tests);
}
usort($runs, static fn(array $a, array $b): int => ($a[0] + $a[1]) <=> ($b[0] + $b[1]));
[$register, $dispatch] = $runs[7];
printf(
    "%-30s register+compile %7.2f ms | 1000 dispatches %7.2f ms (%.1f us each) | total %7.2f ms\n",
    $router,
    $register,
    $dispatch,
    $dispatch,
    $register + $dispatch
);
