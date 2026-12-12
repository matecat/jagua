<?php

/**
 * Runs Response::chunk() in its own CLI process, so it can close every output buffer.
 *
 * Standard output carries what chunk() wrote. The last line on standard error is a JSON
 * object with the state after the calls.
 */

declare(strict_types=1);

use Matecat\Jagua\Response;

require __DIR__ . '/../../../../../vendor/autoload.php';

ob_start();
echo 'outer;';
ob_start();
echo 'inner;';

$response = new Response('body;');
$response->chunk();
$levelAfterFirstChunk = ob_get_level();

$response->chunk('more;');
$response->chunk('');
$response->chunk(null);
$response->chunk('last;');
echo 'echo;';

fwrite(STDERR, json_encode([
    'level' => $levelAfterFirstChunk,
    'chunked' => $response->isChunked(),
    'locked' => $response->isLocked(),
    'body' => $response->body(),
    'transferEncoding' => $response->headers()->get('Transfer-Encoding'),
], JSON_THROW_ON_ERROR) . PHP_EOL);
