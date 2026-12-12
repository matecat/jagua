<?php

/**
 * Exports the MateCat route table to tests/fixtures/matecat/routes.json.
 *
 * The fixture lists every route in registration order with its method, namespace and path, so
 * the MateCat routing checks can run without the MateCat sources (in CI too). Rerun it when
 * the MateCat routes change:
 *
 *     MATECAT_DIR=/path/to/matecat php tools/export-matecat-routes.php
 *
 * Only the route table is exported; no MateCat code is copied.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;

$matecatDir = getenv('MATECAT_DIR');
if ($matecatDir === false || !is_dir($matecatDir . '/lib/Routes')) {
    fwrite(STDERR, "Set MATECAT_DIR to a MateCat checkout.\n");
    exit(1);
}

/**
 * MateCat registers its routes through a global route() helper; this stand-in only records them.
 *
 * @param array<int, string> $callback
 */
function route(string $path, string $method, array $callback): void
{
    global $router;
    $router->respond($method, $path, static fn() => null);
}

// Same setup as MateCat's router.php: the CORS and OPTIONS catch-alls come first.
$router = new Router();
$router->respond(null, '*', static fn() => null);
$router->respond('OPTIONS', '*', static fn() => null);
foreach (['view', 'api_v1', 'api_v2', 'api_v3', 'gdrive', 'oauth', 'app'] as $file) {
    require $matecatDir . "/lib/Routes/{$file}_routes.php";
}
// The one plugin route that the MateCat dispatch checks cover.
$router->with('/plugins/second_pass_review', function () {
    route('/project/[:id_project]/[:password]/reviews', 'POST', []);
});

$routes = [];
foreach ($router->routes() as $route) {
    /** @var Route $route */
    $routes[] = [
        'method' => $route->method,
        'namespace' => $route->namespace,
        'path' => $route->originalPath,
    ];
}

$target = dirname(__DIR__) . '/tests/fixtures/matecat/routes.json';
if (!is_dir(dirname($target))) {
    mkdir(dirname($target), 0777, true);
}
$json = json_encode($routes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (file_put_contents($target, $json) === false) {
    fwrite(STDERR, "Cannot write $target\n");
    exit(1);
}
fwrite(STDOUT, count($routes) . " routes written to $target\n");
