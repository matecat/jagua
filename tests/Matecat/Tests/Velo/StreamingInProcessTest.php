<?php

/**
 * Velo - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/velo
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Velo\Tests;

use InvalidArgumentException;
use Matecat\Velo\Exceptions\LockedResponseException;
use Matecat\Velo\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Response::chunk() in the test process, so the coverage report counts it.
 *
 * chunk() closes every output buffer, PHPUnit's own included. Each test runs in its own process,
 * and tearDown() opens the closed buffers again, so PHPUnit finds the level it left. What a client
 * receives is checked by StreamingResponseTest, through a CLI script and `php -S`.
 */
final class StreamingInProcessTest extends AbstractVeloTestCase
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
     * @throws LockedResponseException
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
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    #[RunInSeparateProcess]
    public function testRenderSendsTheViewOfAStreamedResponse(): void
    {
        $this->router->respond(callback: function ($request, Response $response, $service): void {
            $response->chunk('first;');
            $service->render(static::getTestFilePath('views/test.php'), ['name' => 'velo', 'verb' => 'stream']);
        });

        $this->router->dispatch();

        $this->assertTrue($this->router->response()->isChunked());
        $this->assertSame('', $this->router->response()->body());
    }
}
