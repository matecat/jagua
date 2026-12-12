<?php

/**
 * Velo - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/velo
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Velo\Tests;

use JsonException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Response::chunk() closes every output buffer, PHPUnit's own included, so these tests run it
 * in another process: a CLI script for the buffers, and `php -S` for what a client receives.
 */
final class StreamingResponseTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/streaming';

    /**
     * One `php -S` per output_buffering setting: 4096 is the setting of the MateCat and MyMemory
     * images, 0 sends the output as soon as it is written
     *
     * @var array<int, resource>
     */
    private static array $servers = [];

    /** @var array<int, int> output_buffering => port */
    private static array $ports = [];

    /**
     * @throws RuntimeException If php -S cannot start
     */
    public static function setUpBeforeClass(): void
    {
        foreach ([4096, 0] as $buffering) {
            self::startServer($buffering);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        self::$servers = [];
        self::$ports = [];
    }

    /**
     * @throws RuntimeException If php -S cannot start
     */
    private static function startServer(int $buffering): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('No free port for php -S');
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $server = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=' . $buffering, '-S', '127.0.0.1:' . $port, self::FIXTURES . '/server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if ($server === false) {
            throw new RuntimeException('php -S did not start');
        }
        self::$servers[$buffering] = $server;
        self::$ports[$buffering] = $port;

        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }

        throw new RuntimeException('php -S did not accept connections');
    }

    /**
     * @throws JsonException
     */
    public function testChunkClosesTheBuffersAndWritesTheBodyWithoutFraming(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::FIXTURES . '/chunk-cli.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertNotFalse($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stderr);

        // The buffered output comes first, in order, then every piece as it is sent
        $this->assertSame('outer;inner;body;more;last;echo;', $stdout);

        $lines = explode(PHP_EOL, trim($stderr));
        $this->assertSame([
            'level' => 0,
            'chunked' => true,
            'locked' => true,
            'body' => '',
            'transferEncoding' => null,
        ], json_decode((string) end($lines), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testStreamSendsTheHeadersFirstAndEachPieceWhenTheRouteWritesIt(): void
    {
        $response = $this->request('GET', '/stream');

        $this->assertSame(200, $response['status']);
        $this->assertSame('text/plain; charset=UTF-8', $response['headers']['content-type'] ?? null);
        $this->assertSame('ran', $response['headers']['x-middleware'] ?? null);
        $this->assertArrayNotHasKey('transfer-encoding', $response['headers']);
        $this->assertSame('middleware;first;second;echo;', $response['body']);

        // The route waits 0.5 s between the two pieces: the first one must arrive before the wait ends
        $this->assertGreaterThan(0.3, $response['arrivals']['second;'] - $response['arrivals']['first;']);
    }

    public function testStreamOpenedByAnHttpErrorHandlerKeepsTheErrorStatus(): void
    {
        $response = $this->request('GET', '/missing');

        $this->assertSame(404, $response['status']);
        $this->assertSame('middleware;error 404;', $response['body']);
    }

    public function testRenderWritesTheViewIntoAnOpenStream(): void
    {
        $response = $this->request('GET', '/render');

        $this->assertSame(200, $response['status']);
        $this->assertSame('middleware;My name is Trevor Suarez.' . PHP_EOL . 'WOOT!' . PHP_EOL, $response['body']);
    }

    public function testSendEndsAnOpenStream(): void
    {
        $response = $this->request('GET', '/send');

        $this->assertSame(200, $response['status']);
        $this->assertSame('middleware;streamed;', $response['body']);
    }

    public function testHeadRequestOnAStreamGetsTheHeadersWithoutTheBody(): void
    {
        // The route writes the body; the web server drops it for HEAD
        $response = $this->request('HEAD', '/stream');

        $this->assertSame(200, $response['status']);
        $this->assertSame('text/plain; charset=UTF-8', $response['headers']['content-type'] ?? null);
        $this->assertSame('', $response['body']);
    }

    public function testAStatusSetWithHttpResponseCodeReachesTheClient(): void
    {
        // The server buffers 4096 bytes, so Router sends its headers before PHP sends any
        $response = $this->request('GET', '/native');

        $this->assertSame(404, $response['status']);
        $this->assertSame('application/json', $response['headers']['content-type'] ?? null);
        $this->assertSame('middleware;{"status":"missing"}', $response['body']);
    }

    public function testTheDefaultCaptureSendsTheEchoedOutputWithTheStatusAndTheHeaders(): void
    {
        // Without a server buffer, PHP would send its own headers at the first echo
        $response = $this->request('GET', '/echo', 0);

        $this->assertSame(201, $response['status']);
        $this->assertSame('kept', $response['headers']['x-route'] ?? null);
        $this->assertSame('ran', $response['headers']['x-middleware'] ?? null);
        $this->assertSame('middleware;echoed;body;', $response['body']);
    }

    public function testAStatusSetWithHttpResponseCodeReachesTheClientWithoutAServerBuffer(): void
    {
        $response = $this->request('GET', '/native', 0);

        $this->assertSame(404, $response['status']);
        $this->assertSame('application/json', $response['headers']['content-type'] ?? null);
        $this->assertSame('middleware;{"status":"missing"}', $response['body']);
    }

    /**
     * Sends an HTTP/1.0 request, so the server ends the body by closing the connection.
     *
     * @param int $buffering The output_buffering setting of the server to ask
     *
     * @return array{status: int, headers: array<string, string>, body: string, arrivals: array<string, float>}
     */
    private function request(string $method, string $path, int $buffering = 4096): array
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . self::$ports[$buffering], $errno, $error, 5);
        $this->assertNotFalse($socket, (string) $error);
        fwrite($socket, "$method $path HTTP/1.0\r\nHost: 127.0.0.1\r\n\r\n");

        $raw = '';
        $arrivals = [];
        while (!feof($socket)) {
            $read = fread($socket, 8192);
            if ($read === false) {
                break;
            }
            $raw .= $read;
            foreach (['first;', 'second;'] as $piece) {
                if (!isset($arrivals[$piece]) && str_contains($raw, $piece)) {
                    $arrivals[$piece] = microtime(true);
                }
            }
        }
        fclose($socket);

        [$head, $body] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
        $lines = explode("\r\n", $head);
        $status = (int) (explode(' ', (string) array_shift($lines))[1] ?? 0);
        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)] = trim($value);
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'arrivals' => $arrivals];
    }
}
