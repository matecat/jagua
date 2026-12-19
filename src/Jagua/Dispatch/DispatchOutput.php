<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Dispatch;

use Matecat\Jagua\AbstractResponse;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Router;

/**
 * The output buffers of one Router::dispatch() call
 *
 * open() opens the dispatch buffer, unless the output goes out as the route writes it. What the
 * routes write with echo lands in it, or in the buffers they open above it. At the end of the
 * dispatch, capture() moves that output where the DISPATCH_* mode says, and discard() drops it when
 * an exception leaves dispatch().
 *
 * @internal Router uses it; it is not part of the public API
 */
final class DispatchOutput
{
    /**
     * @param int $level The output buffer level of the dispatch buffer
     */
    private function __construct(private readonly int $level)
    {
    }

    /**
     * Open the dispatch buffer
     *
     * @return self
     */
    public static function start(): self
    {
        ob_start();

        return new self(ob_get_level());
    }

    /**
     * Open the dispatch buffer, unless the capture mode lets the output go out as the route writes it
     *
     * Only DISPATCH_NO_CAPTURE opens no buffer, and only when the output can go out at once: dispatch()
     * sends the response and the request is not HEAD. Any other mode, an unknown one too, needs the
     * buffer for capture().
     *
     * @param int $capture A Router::DISPATCH_* mode
     * @param bool $streams Whether the output can go out as the route writes it: dispatch() sends the
     *                      response, the request is not HEAD, and the mode keeps no copy of the output
     *
     * @return self|null The dispatch buffer, or null when the dispatch opens none
     */
    public static function open(int $capture, bool $streams): ?self
    {
        return $capture === Router::DISPATCH_NO_CAPTURE && $streams ? null : self::start();
    }

    /**
     * Move the dispatch output where the capture mode says, and return what is left for the caller
     *
     * The output is the whole body only with DISPATCH_CAPTURE_AND_REPLACE on an unlocked response,
     * and a HEAD response sends no body. Anywhere else the output lands next to other bytes or goes
     * back to the caller, so a compression handler must not encode it. When a buffer above the
     * dispatch one cannot be removed, every buffer stays open and PHP writes their content at the
     * end of the request.
     *
     * @param AbstractResponse $response The dispatched response
     * @param int $capture A Router::DISPATCH_* mode
     * @param bool $isHead Whether the request is a HEAD request
     * @param bool $copiesOutput Whether the mode keeps a copy of the output: DISPATCH_CAPTURE_AND_RETURN,
     *                           DISPATCH_CAPTURE_AND_REPLACE or DISPATCH_CAPTURE_AND_APPEND
     *
     * @return string The output dispatch() returns with DISPATCH_CAPTURE_AND_RETURN; with any other
     *                mode, the output of a locked response, which goes after its body
     */
    public function capture(AbstractResponse $response, int $capture, bool $isHead, bool $copiesOutput): string
    {
        // What the route wrote with echo: the content of the closed buffers, or null when they cannot be closed
        $captured = null;
        try {
            if (!$isHead && !$copiesOutput && !$response->isLocked()) {
                // DISPATCH_NO_CAPTURE, DISPATCH_CAPTURE_AND_PREPEND and any unknown mode: the output goes
                // before the body, so it leaves with the status code and the headers
                $this->prependTo($response);

                return '';
            }

            $skipUnstartedCompression = !$isHead
                && ($capture !== Router::DISPATCH_CAPTURE_AND_REPLACE || $response->isLocked());
            $captured = $this->closable() ? $this->close($skipUnstartedCompression) : null;

            if ($isHead) {
                // A HEAD response has no body. A locked response (the route or an error handler
                // locked it) keeps its body, and its output is dropped all the same.
                if (!$response->isLocked()) {
                    $response->body('');
                }

                return '';
            }

            if ($captured !== null
                && ($capture === Router::DISPATCH_CAPTURE_AND_REPLACE
                    || $capture === Router::DISPATCH_CAPTURE_AND_APPEND)
            ) {
                if ($response->isChunked()) {
                    // A chunk() that could not stream wrote the body and its pieces into the buffers,
                    // in the order the stream would have sent them: the output comes first, then what
                    // a handler that unlocked the response wrote after it. The response stays locked.
                    $response->unlock()->prepend($captured)->lock();
                } elseif ($capture === Router::DISPATCH_CAPTURE_AND_REPLACE) {
                    $response->body($captured);
                } else {
                    $response->append($captured);
                }

                return '';
            }

            // DISPATCH_CAPTURE_AND_RETURN, or a locked response with any other mode. Null: the output
            // stays in the buffers, so there is nothing to capture, and the body stays
            return $captured ?? '';
        } catch (LockedResponseException) {
            // A locked response keeps its body: its output goes after the body
            return $captured ?? '';
        }
    }

    /**
     * Drop the dispatch buffer and every buffer above it, without their content
     *
     * For an exception that leaves dispatch(). The loop stops at a buffer that cannot be removed:
     * that one and the buffers below it stay open, and PHP ends them at the end of the request.
     *
     * @return void
     */
    public function discard(): void
    {
        while (ob_get_level() >= $this->level && self::isRemovable(ob_get_status()['flags'])) {
            ob_end_clean();
        }
    }

    /**
     * Check that a buffer can be removed: ob_end_clean() and ob_end_flush() fail on one that cannot
     *
     * @param int $flags The flags ob_get_status() gives for the buffer
     *
     * @return bool
     */
    public static function isRemovable(int $flags): bool
    {
        return ($flags & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0;
    }

    /**
     * Check that the dispatch buffer is still in the stack, and that it and every buffer above it can be removed
     *
     * A route can close the dispatch buffer and open another at its level. One without a handler
     * holds the same bytes; one with a handler would be captured without running it, so its output
     * is left to PHP, as a buffer that cannot be removed is.
     *
     * @param array<int, array<mixed>> $statuses ob_get_status(true): the buffers, bottom first
     * @param int $level The output buffer level of the dispatch buffer, 1 for the first entry of $statuses
     *
     * @return bool
     */
    public static function isClosable(array $statuses, int $level): bool
    {
        $stack = array_slice($statuses, $level - 1);
        if ($stack === [] || $stack[0]['name'] !== 'default output handler') {
            return false;
        }
        foreach ($stack as $status) {
            if (!self::isRemovable($status['flags'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Put the dispatch output before the response body, both passed through the same output handlers
     *
     * The body is written after the output, into the top buffer. The buffers the route left open
     * close into the dispatch buffer through their handlers, as PHP closes them at the end of a
     * request, and the dispatch buffer becomes the body. So ob_start('ob_gzhandler') left open by
     * a route compresses the output and the body as one stream, matching the header it set.
     * When a buffer that cannot be removed sits above the dispatch buffer, nothing changes: the
     * output stays in the buffers, the body is written after it, and PHP ends the buffers.
     *
     * @param AbstractResponse $response
     *
     * @return void
     * @throws LockedResponseException If the response is locked
     */
    private function prependTo(AbstractResponse $response): void
    {
        if ($this->closable()) {
            echo $response->body();
            $response->body($this->close());
        }
    }

    /**
     * Check that the dispatch buffer is still open, and that it and every buffer above it can be removed
     *
     * See isClosable().
     *
     * @return bool
     */
    private function closable(): bool
    {
        // The common case, the dispatch buffer on top, reads its status without building a stack:
        // it runs once per dispatch. ob_get_status(true) only when there are buffers above it
        if (ob_get_level() === $this->level) {
            $status = ob_get_status();

            return $status['name'] === 'default output handler' && self::isRemovable($status['flags']);
        }

        return self::isClosable(ob_get_status(true), $this->level);
    }

    /**
     * Close the buffers above the dispatch one through their handlers, then the dispatch one, and return its content
     *
     * A buffer the route opened and left open closes into the one below it through its handler,
     * as PHP closes it at the end of a request: ob_start('strtoupper') keeps its upper case.
     * The caller has checked that every buffer above the dispatch one can be removed.
     *
     * @param bool $skipUnstartedCompression Close a compression buffer that has not compressed anything
     *                                       yet with ob_get_clean(), so its content stays plain and no
     *                                       Content-Encoding header is sent
     * @return string
     */
    private function close(bool $skipUnstartedCompression = false): string
    {
        while (ob_get_level() > $this->level) {
            $status = ob_get_status();
            if ($skipUnstartedCompression
                && AbstractResponse::isUnstartedCompressionBuffer($status['name'], $status['flags'])
            ) {
                echo (string)ob_get_clean();
            } else {
                ob_end_flush();
            }
        }

        return (string)ob_get_clean();
    }
}
