<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

/**
 * An enum with __call(): PHP cannot build it, so it cannot serve a lazy callback
 */
enum MagicCallEnum
{
    case One;

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $name, array $arguments): void
    {
        echo 'never runs';
    }
}
