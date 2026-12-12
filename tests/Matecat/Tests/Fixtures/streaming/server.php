<?php

/**
 * Router script for `php -S`: Router routes that stream their response with chunk().
 */

declare(strict_types=1);

use Matecat\Velo\Router;
use Matecat\Velo\Request;
use Matecat\Velo\Response;
use Matecat\Velo\ServiceProvider;

require __DIR__ . '/../../../../../vendor/autoload.php';

$router = new Router();

$router->middleware(function (Request $rq, Response $rs): void {
    $rs->header('X-Middleware', 'ran');
    echo 'middleware;';
});

$router->get('/stream', function (Request $rq, Response $rs): void {
    $rs->header('Content-Type', 'text/plain; charset=UTF-8');
    $rs->chunk('first;');
    usleep(500_000);
    $rs->chunk('second;');
    echo 'echo;';
});

$router->get('/render', function (Request $rq, Response $rs, ServiceProvider $service): void {
    $rs->chunk();
    $service->render(__DIR__ . '/../views/test.php', ['name' => 'trevor suarez', 'verb' => 'woot']);
});

$router->get('/send', function (Request $rq, Response $rs): void {
    $rs->chunk('streamed;');
    $rs->send();
});

$router->get('/echo', function (Request $rq, Response $rs): void {
    echo 'echoed;';
    $rs->code(201)->header('X-Route', 'kept');
    $rs->append('body;');
});

$router->get('/native', function (): void {
    header('Content-Type: application/json');
    http_response_code(404);
    echo '{"status":"missing"}';
});

$router->onHttpError(function (int $code, Router $router): void {
    $router->response()->chunk('error ' . $code . ';');
});

$router->dispatch();
