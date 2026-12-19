<?php

/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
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
        // A HEAD request does not stream: chunk() leaves the pieces in the buffers, and dispatch() drops them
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

    public function testCaptureAndPrependSendsTheEchoedOutputWithTheStatusAndTheHeaders(): void
    {
        // Without a server buffer, PHP would send its own headers at the first echo
        $response = $this->request('GET', '/echo?capture=3', 0);

        $this->assertSame(201, $response['status']);
        $this->assertSame('kept', $response['headers']['x-route'] ?? null);
        $this->assertSame('ran', $response['headers']['x-middleware'] ?? null);
        $this->assertSame('middleware;echoed;body;', $response['body']);
    }

    public function testTheDefaultCaptureSendsTheEchoedOutputBeforeTheStatusAndTheHeadersOfTheResponse(): void
    {
        // No buffer at all: the first echo makes PHP send its own headers, so the response can no
        // longer set its status and its headers
        $response = $this->request('GET', '/echo', 0);

        $this->assertSame(200, $response['status']);
        $this->assertNull($response['headers']['x-route'] ?? null);
        $this->assertSame('middleware;echoed;body;', $response['body']);
    }

    public function testTheDefaultCaptureKeepsTheStatusAndTheHeadersWhileTheServerBufferHoldsTheOutput(): void
    {
        $response = $this->request('GET', '/echo', 4096);

        $this->assertSame(201, $response['status']);
        $this->assertSame('kept', $response['headers']['x-route'] ?? null);
        $this->assertSame('middleware;echoed;body;', $response['body']);
    }

    public function testAStatusSetWithHttpResponseCodeReachesTheClientWithCaptureAndPrependWithoutAServerBuffer(): void
    {
        $response = $this->request('GET', '/native?capture=3', 0);

        $this->assertSame(404, $response['status']);
        $this->assertSame('application/json', $response['headers']['content-type'] ?? null);
        $this->assertSame('middleware;{"status":"missing"}', $response['body']);
    }

    public function testACompressionBufferAtTheBottomCompressesTheWholeStreamPieceByPiece(): void
    {
        $response = $this->request('GET', '/gzip-stream', 0, "Accept-Encoding: gzip\r\n");

        $this->assertSame(200, $response['status']);
        $this->assertSame('gzip', $response['headers']['content-encoding'] ?? null);
        $this->assertSame('first;second;', gzdecode($response['body']));

        // The route waits 0.5 s between the pieces: the first one arrives before, and decodes on its own
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        $this->assertNotFalse($inflate);
        $this->assertSame('first;', inflate_add($inflate, $this->bodyArrivedWithin($response, 0.3), ZLIB_SYNC_FLUSH));
    }

    public function testACompressionBufferAboveTheServerBufferIsClosedAndTheStreamIsPlain(): void
    {
        $response = $this->request('GET', '/gzip-stream', 4096, "Accept-Encoding: gzip\r\n");

        $this->assertSame(200, $response['status']);
        $this->assertArrayNotHasKey('content-encoding', $response['headers']);
        $this->assertSame('first;second;', $response['body']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function bufferingProvider(): array
    {
        return ['server buffer' => [4096], 'no server buffer' => [0]];
    }

    #[DataProvider('bufferingProvider')]
    public function testACompressionBufferTheRouteLeftOpenCompressesTheOutputAndTheBody(int $buffering): void
    {
        $response = $this->request('GET', '/gzip-capture', $buffering, "Accept-Encoding: gzip\r\n");

        $this->assertSame(201, $response['status']);
        $this->assertSame('kept', $response['headers']['x-route'] ?? null);
        $this->assertSame('gzip', $response['headers']['content-encoding'] ?? null);
        $this->assertSame('echo;body;', gzdecode($response['body']));
    }

    #[DataProvider('bufferingProvider')]
    public function testACompressionBufferTheRouteLeftOpenStillCompressesTheOutputThatReplacesTheBody(int $buffering): void
    {
        $response = $this->request('GET', '/gzip-capture?capture=2', $buffering, "Accept-Encoding: gzip\r\n");

        $this->assertSame(201, $response['status']);
        $this->assertSame('gzip', $response['headers']['content-encoding'] ?? null);
        $this->assertSame('echo;', gzdecode($response['body']));
    }

    /**
     * @return array<string, array{int, string, int, string}>
     */
    public static function plainNeighbourProvider(): array
    {
        $cases = [];
        foreach (self::bufferingProvider() as $name => [$buffering]) {
            $cases["appended, $name"] = [$buffering, '/gzip-capture?capture=4', 201, 'body;echo;'];
            $cases["returned, $name"] = [$buffering, '/gzip-capture?capture=1', 200, 'returned:echo;'];
            $cases["after an error page, $name"] = [$buffering, '/gzip-error?capture=3', 500, 'error page;echo;'];
        }

        return $cases;
    }

    /**
     * A compression buffer that compressed nothing closes without its handler when its output lands
     * next to other bytes: gzip bytes after a plain body would make the whole response undecodable
     */
    #[DataProvider('plainNeighbourProvider')]
    public function testACompressionBufferTheRouteLeftOpenLeavesTheOutputPlainNextToOtherBytes(
        int $buffering,
        string $uri,
        int $status,
        string $body
    ): void {
        $response = $this->request('GET', $uri, $buffering, "Accept-Encoding: gzip\r\n");

        $this->assertSame($status, $response['status']);
        $this->assertNull($response['headers']['content-encoding'] ?? null);
        $this->assertSame($body, $response['body']);
    }

    #[DataProvider('bufferingProvider')]
    public function testABufferThatCannotBeRemovedLeavesTheOutputToPhp(int $buffering): void
    {
        $response = $this->request('GET', '/after-unremovable?capture=3', $buffering);

        $this->assertSame(202, $response['status']);
        $this->assertSame('ran', $response['headers']['x-middleware'] ?? null);
        $this->assertSame('middleware;route;after;body;', $response['body']);
    }

    #[DataProvider('bufferingProvider')]
    public function testABufferThatCannotBeRemovedInPlaceOfTheDispatchBufferLeavesTheOutputToPhp(int $buffering): void
    {
        $response = $this->request('GET', '/same-level-unremovable?capture=3', $buffering);

        $this->assertSame(200, $response['status']);
        $this->assertSame('route;body;', $response['body']);
    }

    /**
     * A HEAD request runs the output handlers as GET does, so it gets the same headers
     */
    #[DataProvider('bufferingProvider')]
    public function testAHeadRequestGetsTheHeadersOfACompressionBufferTheRouteLeftOpen(int $buffering): void
    {
        $get = $this->request('GET', '/gzip-capture', $buffering, "Accept-Encoding: gzip\r\n");
        $head = $this->request('HEAD', '/gzip-capture', $buffering, "Accept-Encoding: gzip\r\n");

        $this->assertSame('gzip', $get['headers']['content-encoding'] ?? null);
        $this->assertSame(201, $head['status']);
        $this->assertSame('gzip', $head['headers']['content-encoding'] ?? null);
        $this->assertSame('kept', $head['headers']['x-route'] ?? null);
        $this->assertSame('', $head['body']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function getAndHeadProvider(): array
    {
        return ['GET, streamed' => ['GET'], 'HEAD, not streamed' => ['HEAD']];
    }

    /**
     * A chunked response sends the headers and the cookies it had at its first chunk, whether it streams or not
     */
    #[DataProvider('getAndHeadProvider')]
    public function testAChunkedResponseSendsTheHeadersItHadAtTheFirstChunk(string $method): void
    {
        $response = $this->request($method, '/late-headers');

        $this->assertSame(200, $response['status']);
        $this->assertSame('first', $response['headers']['x-before'] ?? null);
        $this->assertSame('first', $response['headers']['x-stringable'] ?? null);
        $this->assertNull($response['headers']['x-after'] ?? null);
        $this->assertNull($response['headers']['set-cookie'] ?? null);
    }

    /**
     * Sends an HTTP/1.0 request, so the server ends the body by closing the connection.
     *
     * @param int $buffering The output_buffering setting of the server to ask
     * @param string $headers Extra request header lines, each ending with CRLF
     *
     * @return array{
     *     status: int,
     *     headers: array<string, string>,
     *     body: string,
     *     arrivals: array<string, float>,
     *     reads: list<array{0: float, 1: int}>,
     *     headLength: int
     * }
     */
    private function request(string $method, string $path, int $buffering = 4096, string $headers = ''): array
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . self::$ports[$buffering], $errno, $error, 5);
        $this->assertNotFalse($socket, (string) $error);
        stream_set_timeout($socket, 5);
        fwrite($socket, "$method $path HTTP/1.0\r\nHost: 127.0.0.1\r\n{$headers}\r\n");

        $raw = '';
        $arrivals = [];
        // When each read arrived, and how many bytes had arrived by then
        $reads = [];
        while (!feof($socket)) {
            $read = fread($socket, 8192);
            if ($read === false || stream_get_meta_data($socket)['timed_out']) {
                break;
            }
            $raw .= $read;
            $reads[] = [microtime(true), strlen($raw)];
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
        $received = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $received[strtolower($name)] = trim($value);
        }

        return [
            'status' => $status,
            'headers' => $received,
            'body' => $body,
            'arrivals' => $arrivals,
            'reads' => $reads,
            'headLength' => strlen($head) + 4,
        ];
    }

    /**
     * The body bytes that arrived within the given seconds after the first body byte
     *
     * @param array{body: string, reads: list<array{0: float, 1: int}>, headLength: int} $response
     */
    private function bodyArrivedWithin(array $response, float $seconds): string
    {
        $start = null;
        $length = 0;
        foreach ($response['reads'] as [$time, $total]) {
            if ($total <= $response['headLength']) {
                continue;
            }
            $start ??= $time;
            if ($time - $start > $seconds) {
                break;
            }
            $length = $total - $response['headLength'];
        }

        return substr($response['body'], 0, $length);
    }
}
