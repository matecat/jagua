<?php

/**
 * Router script for `php -S`: Router routes that stream their response with chunk().
 */

declare(strict_types=1);

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\ServiceProvider;

require __DIR__ . '/../../../../../vendor/autoload.php';

$router = new Router();

// The /gzip routes write nothing before their compressed output: a client cannot decode a body
// that starts with plain bytes
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$compressed = str_starts_with($path, '/gzip');

if ($path === '/gzip-stream') {
    // An application that compresses everything it sends, opened before dispatch()
    ob_start('ob_gzhandler');
}

$router->middleware(function (Request $rq, Response $rs) use ($compressed): void {
    $rs->header('X-Middleware', 'ran');
    if (!$compressed) {
        echo 'middleware;';
    }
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

// Bottom buffer (output_buffering=0): it stays open and compresses the whole stream.
// Above an output_buffering buffer: closed before it compressed anything, so the stream is plain.
$router->get('/gzip-stream', function (Request $rq, Response $rs): void {
    $rs->chunk('first;');
    usleep(500_000);
    $rs->chunk('second;');
});

// A compression buffer the route leaves open compresses the output and the body as one stream.
// With ?capture=N, dispatch() captures the output in that mode instead.
$router->get('/gzip-capture', function (Request $rq, Response $rs): void {
    ob_start('ob_gzhandler');
    echo 'echo;';
    $rs->code(201)->header('X-Route', 'kept');
    $rs->body('body;');
});

// A route that leaves a compression buffer open and fails: the error handler writes the page
$router->get('/gzip-error', function (): void {
    ob_start('ob_gzhandler');
    echo 'echo;';
    throw new RuntimeException('failed');
});

$router->onError(function (Router $router): bool {
    $router->response()->code(500)->body('error page;');

    return true;
});

// An after dispatch callback opens a buffer that cannot be removed: dispatch() must end, and PHP
// writes what the buffers hold at the end of the request
$router->get('/after-unremovable', function (Request $rq, Response $rs, $service, $app, Router $router): void {
    echo 'route;';
    $router->afterDispatch(function (): void {
        ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
        echo 'after;';
    });
    $rs->code(202);
    $rs->body('body;');
});

// The headers and the cookies a chunked response sends are the ones it had at its first chunk,
// whether it streams (GET) or not (HEAD)
$router->get('/late-headers', function (Request $rq, Response $rs): void {
    $value = new class {
        public string $value = 'first';

        public function __toString(): string
        {
            return $this->value;
        }
    };
    $rs->header('X-Before', 'first');
    $rs->header('X-Stringable', $value);
    $rs->chunk('piece;');
    $value->value = 'second';
    $rs->header('X-Before', 'second');
    $rs->header('X-After', 'late');
    $rs->cookie('late', '1');
});

// The route closes the dispatch buffer and opens one that cannot be removed at the same level
$router->get('/same-level-unremovable', function (Request $rq, Response $rs): void {
    ob_end_clean();
    ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
    echo 'route;';
    $rs->body('body;');
});

$router->onHttpError(function (int $code, Router $router): void {
    $router->response()->chunk('error ' . $code . ';');
});

$capture = (int)($_GET['capture'] ?? Router::DISPATCH_NO_CAPTURE);
$returned = $router->dispatch(null, null, true, $capture);
if ($capture === Router::DISPATCH_CAPTURE_AND_RETURN) {
    // The caller writes the output next to its own bytes
    echo 'returned:' . $returned;
}
