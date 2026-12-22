<?php

/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use ArrayObject;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\UnstreamableOutputException;
use Matecat\Jagua\AbstractResponse;
use Matecat\Jagua\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use Stringable;

/**
 * Response::chunk() in the test process, so the coverage report counts it.
 *
 * chunk() closes the output buffers, PHPUnit's own included. Each test that streams runs in its own
 * process, and tearDown() opens the closed buffers again, so PHPUnit finds the level it left. What a
 * client receives is checked by StreamingResponseTest, through a CLI script and `php -S`.
 */
final class StreamingInProcessTest extends AbstractJaguaTestCase
{
    private int $bufferLevel = 0;

    /**
     * @throws InvalidArgumentException
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->bufferLevel = ob_get_level();
    }

    protected function tearDown(): void
    {
        while (ob_get_level() < $this->bufferLevel) {
            ob_start();
        }
        parent::tearDown();
    }

    /**
     * Close every output buffer, PHPUnit's included: the test runs in its own process
     */
    private static function closeAllBuffers(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    /**
     * Close every output buffer, then open a bottom buffer whose handler collects what it is flushed
     *
     * @return ArrayObject<int, string> What the handler received, one entry per run
     */
    private static function collectFromABottomBuffer(): ArrayObject
    {
        self::closeAllBuffers();
        /** @var ArrayObject<int, string> $flushed */
        $flushed = new ArrayObject();
        ob_start(static function (string $buffer) use ($flushed): string {
            $flushed[] = $buffer;

            return '';
        });

        return $flushed;
    }

    /**
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     */
    #[RunInSeparateProcess]
    public function testChunkClosesTheOutputBuffersAndEmptiesTheBody(): void
    {
        ob_start();
        echo 'pending;';
        $response = new Response('body;');

        $response->chunk('first;');

        $this->assertSame(0, ob_get_level());
        $this->assertTrue($response->isChunked());
        $this->assertTrue($response->isLocked());
        $this->assertSame('', $response->body());

        // A later call writes and flushes only: no buffer to close, no body left to send
        $response->chunk();
        $this->assertSame(0, ob_get_level());
        $this->assertSame('', $response->body());
    }

    /**
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     */
    #[RunInSeparateProcess]
    public function testChunkRefusesAHandlerAboveTheBottomBufferAndChangesNothing(): void
    {
        ob_start();
        echo 'pending;';
        ob_start(static fn(string $buffer): string => strtoupper($buffer));
        echo 'upper;';
        $level = ob_get_level();
        $response = new Response('body;');

        try {
            $response->chunk('first;');
            $this->fail('A handler that changes the content above the bottom buffer must make chunk() throw.');
        } catch (UnstreamableOutputException $e) {
            $this->assertStringContainsString("level $level", $e->getMessage());
            $this->assertStringContainsString('changes the content', $e->getMessage());
        }

        $this->assertFalse($response->isChunked());
        $this->assertFalse($response->isLocked());
        $this->assertSame('body;', $response->body());
        $this->assertSame($level, ob_get_level());
        $this->assertSame('upper;', ob_get_contents());
        // No header snapshot either: sendHeaders() still sends the headers set from now on
        $this->assertNull((new ReflectionProperty(AbstractResponse::class, 'chunkedHeaders'))->getValue($response));

        // Once the application closes that buffer, the stream opens
        ob_end_flush();
        $response->chunk('first;');
        $this->assertTrue($response->isChunked());
        $this->assertSame(0, ob_get_level());
    }

    /**
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     */
    #[RunInSeparateProcess]
    public function testChunkKeepsTheBottomBufferWithAHandlerAndFlushesItAfterEveryPiece(): void
    {
        $flushed = self::collectFromABottomBuffer();
        echo 'pending;';
        $response = new Response('body;');

        $response->chunk('first;');
        $this->assertSame(1, ob_get_level());
        $this->assertSame(['pending;body;first;'], $flushed->getArrayCopy());

        $response->chunk('second;');
        $this->assertSame(['pending;body;first;', 'second;'], $flushed->getArrayCopy());

        // Nothing to write, nothing to flush: zlib fails a second sync flush with no input in between,
        // so an empty flush would disable ob_gzhandler and cut the gzip trailer
        $response->chunk();
        $response->chunk('');
        $this->assertCount(2, $flushed);

        ob_end_clean();
    }

    /**
     * @throws LockedResponseException
     */
    #[RunInSeparateProcess]
    public function testChunkRefusesABottomBufferItMustKeepButCannotFlush(): void
    {
        self::closeAllBuffers();
        ob_start(static fn(string $buffer): string => $buffer, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_REMOVABLE);
        $response = new Response('body;');

        try {
            $response->chunk('first;');
            $this->fail('A bottom buffer that cannot be flushed must make chunk() throw.');
        } catch (UnstreamableOutputException $e) {
            $this->assertStringContainsString('cannot be flushed', $e->getMessage());
        }

        $this->assertFalse($response->isChunked());
        $this->assertSame(1, ob_get_level());
        ob_end_clean();
    }

    /**
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     */
    #[RunInSeparateProcess]
    public function testChunkClosesACompressionBufferThatCompressedNothingAndWritesItsContentAsIs(): void
    {
        $flushed = self::collectFromABottomBuffer();
        ob_start('ob_gzhandler');
        echo 'raw;';
        $response = new Response();

        $response->chunk('first;');

        // The compression buffer is gone and its content reached the bottom buffer uncompressed
        $this->assertSame(1, ob_get_level());
        $this->assertSame(['raw;first;'], $flushed->getArrayCopy());
        ob_end_clean();
    }

    /**
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     */
    #[RunInSeparateProcess]
    public function testChunkClosesABufferWhoseHandlerPhpDisabled(): void
    {
        $flushed = self::collectFromABottomBuffer();
        // Without an Accept-Encoding header ob_gzhandler fails on its first run, and PHP disables it:
        // from then on the content passes through it unchanged
        unset($_SERVER['HTTP_ACCEPT_ENCODING']);
        ob_start('ob_gzhandler');
        echo 'first run;';
        ob_flush();
        echo 'raw;';
        $this->assertNotSame(0, ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_DISABLED);
        $response = new Response();

        $response->chunk('first;');

        $this->assertSame(1, ob_get_level());
        $this->assertSame(['first run;raw;first;'], $flushed->getArrayCopy());
        ob_end_clean();
    }

    /**
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     */
    public function testChunkWritesIntoTheBuffersWhenStreamingIsNotAllowed(): void
    {
        ob_start();
        echo 'pending;';
        $level = ob_get_level();
        $response = (new Response('body;'))->allowStreaming(false);

        $response->chunk('first;');
        $response->chunk('second;');

        // Nothing closed and nothing flushed: the pieces wait in the buffers, after the earlier output
        $this->assertSame($level, ob_get_level());
        $this->assertSame('pending;body;first;second;', ob_get_contents());
        $this->assertTrue($response->isChunked());
        $this->assertTrue($response->isLocked());
        $this->assertFalse($response->isStreamingAllowed());
        $this->assertSame('', $response->body());
        ob_end_clean();
    }

    /**
     * @throws LockedResponseException
     */
    public function testAResponseStreamsByDefault(): void
    {
        $this->assertTrue((new Response())->isStreamingAllowed());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    #[RunInSeparateProcess]
    public function testDispatchSendsWhatIsLeftOfAStreamedBody(): void
    {
        $this->router->respond(callback: function ($request, Response $response): void {
            $response->chunk('first;');
        });

        $this->router->dispatch();

        $this->assertTrue($this->router->response()->isChunked());
        $this->assertTrue($this->router->response()->isSent());
        $this->assertSame('', $this->router->response()->body());
    }

    /**
     * What a route echoes after its last chunk is flushed when the dispatch ends, as a last piece
     *
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    #[RunInSeparateProcess]
    public function testDispatchFlushesWhatARouteEchoesAfterItsLastChunk(): void
    {
        $flushed = self::collectFromABottomBuffer();
        $this->router->respond(callback: function ($request, Response $response): void {
            $response->chunk('first;');
            echo 'tail;';
        });

        $this->router->dispatch();

        $this->assertSame(['first;', 'tail;'], $flushed->getArrayCopy());
        ob_end_clean();
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    #[RunInSeparateProcess]
    public function testRenderSendsTheViewOfAStreamedResponse(): void
    {
        $this->router->respond(callback: function ($request, Response $response, $service): void {
            $response->chunk('first;');
            $service->render(static::getTestFilePath('views/test.php'), ['name' => 'jagua', 'verb' => 'stream']);
        });

        $this->router->dispatch();

        $this->assertTrue($this->router->response()->isChunked());
        $this->assertSame('', $this->router->response()->body());
    }

    /**
     * A chunked response sends the headers it had at its first chunk: a value of a list changed later does not
     * change what is sent
     *
     * @throws LockedResponseException
     * @throws UnstreamableOutputException
     * @throws ReflectionException
     */
    public function testAChunkedResponseKeepsTheValuesOfAListHeader(): void
    {
        $value = new class implements Stringable {
            public string $text = 'a=1';

            public function __toString(): string
            {
                return $this->text;
            }
        };
        $response = (new Response())->allowStreaming(false);
        $response->header('Set-Cookie', [$value, 'b=2']);
        $response->header('X-One', $value);

        ob_start();
        $response->chunk();
        ob_end_clean();
        $value->text = 'changed';

        $this->assertSame(
            ['Set-Cookie: a=1', 'Set-Cookie: b=2', 'X-One: a=1'],
            (new ReflectionMethod(AbstractResponse::class, 'headerLines'))->invoke($response)
        );
    }
}
