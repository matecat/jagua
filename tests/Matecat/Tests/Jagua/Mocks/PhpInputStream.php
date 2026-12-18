<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

use Closure;

/**
 * A stream wrapper that stands in for "php://", so a test can choose what php://input gives
 *
 * The body is the text a read gives; null makes the open fail, as a read of php://input that fails.
 * While serve() runs, only php://input opens: php://memory, php://temp and the other php:// streams fail.
 */
class PhpInputStream
{
    /**
     * The text a read of php://input gives, or null to make the open fail
     *
     * @var string|null
     */
    private static ?string $body = null;

    /**
     * The stream context PHP sets on a wrapper instance
     *
     * @var resource|null
     */
    public $context;

    /**
     * How far the stream has been read
     *
     * @var int
     */
    private int $position = 0;

    /**
     * Runs a callback while this wrapper serves "php://", then puts the built-in wrapper back
     *
     * @template T
     * @param string|null $body The text php://input gives, or null to make the read fail
     * @param Closure(): T $callback The code that reads php://input
     *
     * @return T
     */
    public static function serve(?string $body, Closure $callback): mixed
    {
        self::$body = $body;
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);

        try {
            return $callback();
        } finally {
            stream_wrapper_restore('php');
            self::$body = null;
        }
    }

    /**
     * Opens php://input when there is a body to serve
     *
     * @param string $path
     * @param string $mode
     * @param int $options
     * @param string|null $opened_path
     *
     * @return bool
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return 'php://input' === $path && null !== self::$body;
    }

    /**
     * Gives the next part of the body
     *
     * @param int $count
     *
     * @return string
     */
    public function stream_read(int $count): string
    {
        $chunk = substr((string)self::$body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    /**
     * Tells whether the whole body has been read
     *
     * @return bool
     */
    public function stream_eof(): bool
    {
        return $this->position >= strlen((string)self::$body);
    }

    /**
     * Gives no stat data, as php://input gives none
     *
     * @return array<int|string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
