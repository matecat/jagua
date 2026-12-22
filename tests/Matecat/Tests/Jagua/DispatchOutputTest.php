<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Dispatch\DispatchOutput;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * DispatchOutput on its own: the buffers of one dispatch, without a Router
 *
 * Every test leaves the output buffer level as it found it.
 */
class DispatchOutputTest extends TestCase
{
    /**
     * @throws Throwable
     */
    public function testStartOpensOneBuffer(): void
    {
        $level = ob_get_level();
        $output = DispatchOutput::start();

        $this->assertSame($level + 1, ob_get_level());

        $output->discard();
        $this->assertSame($level, ob_get_level());
    }

    /**
     * @return array<string, array{int, bool, bool}> capture mode, whether the output can go out as the route
     *     writes it, whether a buffer opens
     */
    public static function openProvider(): array
    {
        return [
            'no capture, streams' => [Router::DISPATCH_NO_CAPTURE, true, false],
            'no capture, does not stream' => [Router::DISPATCH_NO_CAPTURE, false, true],
            'return' => [Router::DISPATCH_CAPTURE_AND_RETURN, true, true],
            'replace' => [Router::DISPATCH_CAPTURE_AND_REPLACE, true, true],
            'prepend' => [Router::DISPATCH_CAPTURE_AND_PREPEND, true, true],
            'append' => [Router::DISPATCH_CAPTURE_AND_APPEND, true, true],
            'unknown mode' => [99, true, true],
        ];
    }

    /**
     * Only DISPATCH_NO_CAPTURE, when the output can go out as the route writes it, opens no buffer
     *
     * @throws Throwable
     */
    #[DataProvider('openProvider')]
    public function testOpenStartsABufferUnlessTheOutputGoesOutAtOnce(int $capture, bool $streams, bool $opens): void
    {
        $level = ob_get_level();
        $output = DispatchOutput::open($capture, $streams);

        $this->assertSame($opens, $output !== null);
        $this->assertSame($level + ($opens ? 1 : 0), ob_get_level());

        $output?->discard();
        $this->assertSame($level, ob_get_level());
    }

    /**
     * @throws Throwable
     */
    public function testCaptureAndReturnGivesTheOutputAndClosesTheBuffer(): void
    {
        $level = ob_get_level();
        $response = new Response('body');
        $output = DispatchOutput::start();
        echo 'echoed';

        $this->assertSame('echoed', $output->capture($response, Router::DISPATCH_CAPTURE_AND_RETURN, false, true));
        $this->assertSame($level, ob_get_level());
        $this->assertSame('body', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testNoCapturePutsTheOutputBeforeTheBody(): void
    {
        $response = new Response('body');
        $output = DispatchOutput::start();
        echo 'echoed ';

        $this->assertSame('', $output->capture($response, Router::DISPATCH_NO_CAPTURE, false, false));
        $this->assertSame('echoed body', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testCaptureAndReplaceMakesTheOutputTheBody(): void
    {
        $response = new Response('body');
        $output = DispatchOutput::start();
        echo 'echoed';

        $this->assertSame('', $output->capture($response, Router::DISPATCH_CAPTURE_AND_REPLACE, false, true));
        $this->assertSame('echoed', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testCaptureAndAppendPutsTheOutputAfterTheBody(): void
    {
        $response = new Response('body');
        $output = DispatchOutput::start();
        echo ' echoed';

        $this->assertSame('', $output->capture($response, Router::DISPATCH_CAPTURE_AND_APPEND, false, true));
        $this->assertSame('body echoed', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testHeadDropsTheOutputAndLeavesTheBody(): void
    {
        $response = new Response('body');
        $output = DispatchOutput::start();
        echo 'echoed';

        $this->assertSame('', $output->capture($response, Router::DISPATCH_NO_CAPTURE, true, false));
        $this->assertSame('body', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testALockedResponseKeepsItsBodyAndGivesBackTheOutput(): void
    {
        $response = new Response('body');
        $response->lock();
        $output = DispatchOutput::start();
        echo 'echoed';

        $this->assertSame('echoed', $output->capture($response, Router::DISPATCH_CAPTURE_AND_REPLACE, false, true));
        $this->assertSame('body', $response->body());
    }

    /**
     * @throws Throwable
     */
    public function testABufferLeftOpenClosesThroughItsHandler(): void
    {
        $level = ob_get_level();
        $response = new Response();
        $output = DispatchOutput::start();
        ob_start(static fn (string $buffer): string => strtoupper($buffer));
        echo 'echoed';

        $this->assertSame('ECHOED', $output->capture($response, Router::DISPATCH_CAPTURE_AND_RETURN, false, true));
        $this->assertSame($level, ob_get_level());
    }

    /**
     * Only the dispatch buffer and the buffers above it count: an output handler below them is not
     * the route's
     *
     * @throws Throwable
     */
    public function testABufferWithAHandlerBelowTheDispatchOneDoesNotStopTheCapture(): void
    {
        $level = ob_get_level();
        ob_start(static fn (string $buffer): string => $buffer);
        $response = new Response();
        $output = DispatchOutput::start();
        ob_start();
        echo 'echoed';

        $captured = $output->capture($response, Router::DISPATCH_CAPTURE_AND_RETURN, false, true);
        ob_end_clean();

        $this->assertSame('echoed', $captured);
        $this->assertSame($level, ob_get_level());
    }

    /**
     * @throws Throwable
     */
    public function testADispatchBufferClosedByTheRouteLeavesNothingToCapture(): void
    {
        $level = ob_get_level();
        $response = new Response('body');
        $output = DispatchOutput::start();
        ob_end_clean();

        $this->assertSame('', $output->capture($response, Router::DISPATCH_CAPTURE_AND_REPLACE, false, true));
        $this->assertSame('body', $response->body());
        $this->assertSame($level, ob_get_level());
    }

    /**
     * @throws Throwable
     */
    public function testDiscardDropsTheOutputAndEveryBufferAboveTheDispatchOne(): void
    {
        $level = ob_get_level();
        $output = DispatchOutput::start();
        echo 'dropped';
        ob_start();
        echo 'dropped too';

        $output->discard();

        $this->assertSame($level, ob_get_level());
    }

    /**
     * @throws Throwable
     */
    public function testAChunkedResponseGetsTheOutputBeforeItsPiecesAndStaysLocked(): void
    {
        $response = new Response();
        $response->allowStreaming(false);
        $output = DispatchOutput::start();
        echo 'echoed ';
        $response->chunk('piece');

        $captured = $output->capture($response, Router::DISPATCH_CAPTURE_AND_REPLACE, false, true);

        $this->assertSame('', $captured);
        $this->assertTrue($response->isLocked());
        $this->assertStringStartsWith('echoed ', $response->body());
    }

    public function testIsRemovableReadsTheRemovableFlag(): void
    {
        $this->assertTrue(DispatchOutput::isRemovable(PHP_OUTPUT_HANDLER_STDFLAGS));
        $this->assertTrue(DispatchOutput::isRemovable(PHP_OUTPUT_HANDLER_REMOVABLE));
        $this->assertFalse(DispatchOutput::isRemovable(PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE));
        $this->assertFalse(DispatchOutput::isRemovable(0));
    }

    /**
     * Buffer stacks as ob_get_status(true) gives them, bottom first, without real buffers: PHP cannot
     * remove a buffer that is not removable, so a real one would stay open after the test
     *
     * @return array<string, array{0: list<array{name: string, flags: int}>, 1: int, 2: bool}>
     */
    public static function bufferStackProvider(): array
    {
        $plain = ['name' => 'default output handler', 'flags' => PHP_OUTPUT_HANDLER_STDFLAGS];
        $handler = ['name' => 'Closure::__invoke', 'flags' => PHP_OUTPUT_HANDLER_STDFLAGS];
        $fixed = [
            'name' => 'default output handler',
            'flags' => PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE,
        ];

        return [
            'the dispatch buffer alone' => [[$plain], 1, true],
            'the dispatch buffer above others' => [[$handler, $fixed, $plain], 3, true],
            'removable buffers above the dispatch one' => [[$fixed, $plain, $handler, $plain], 2, true],
            'the dispatch buffer is gone' => [[$plain], 2, false],
            'no buffer' => [[], 1, false],
            'a handler at the dispatch level' => [[$plain, $handler], 2, false],
            'a dispatch buffer that cannot be removed' => [[$plain, $fixed], 2, false],
            'a buffer above that cannot be removed' => [[$plain, $fixed, $plain], 1, false],
            'a buffer that cannot be removed below the top' => [[$plain, $fixed, $plain], 2, false],
        ];
    }

    /**
     * @param list<array{name: string, flags: int}> $statuses
     */
    #[DataProvider('bufferStackProvider')]
    public function testIsClosable(array $statuses, int $level, bool $closable): void
    {
        $this->assertSame($closable, DispatchOutput::isClosable($statuses, $level));
    }
}
