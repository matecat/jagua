<?php

/**
 * Router script for `php -S`: Klein routes that stream their response with chunk().
 */

declare(strict_types=1);

use Klein\Klein;
use Klein\Request;
use Klein\Response;
use Klein\ServiceProvider;

require __DIR__ . '/../../../../../vendor/autoload.php';

$klein = new Klein();

$klein->middleware(function (Request $rq, Response $rs): void {
    $rs->header('X-Middleware', 'ran');
    echo 'middleware;';
});

$klein->get('/stream', function (Request $rq, Response $rs): void {
    $rs->header('Content-Type', 'text/plain; charset=UTF-8');
    $rs->chunk('first;');
    usleep(500_000);
    $rs->chunk('second;');
    echo 'echo;';
});

$klein->get('/render', function (Request $rq, Response $rs, ServiceProvider $service): void {
    $rs->chunk();
    $service->render(__DIR__ . '/../views/test.php', ['name' => 'trevor suarez', 'verb' => 'woot']);
});

$klein->get('/send', function (Request $rq, Response $rs): void {
    $rs->chunk('streamed;');
    $rs->send();
});

$klein->get('/echo', function (Request $rq, Response $rs): void {
    echo 'echoed;';
    $rs->code(201);
    $rs->header('X-Route', 'kept');
    $rs->append('body;');
});

$klein->get('/native', function (): void {
    header('Content-Type: application/json');
    http_response_code(404);
    echo '{"status":"missing"}';
});

$klein->onHttpError(function (int $code, Klein $router): void {
    $router->response()->chunk('error ' . $code . ';');
});

$klein->dispatch();
