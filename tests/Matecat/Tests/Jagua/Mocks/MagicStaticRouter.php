<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

use Matecat\Jagua\Router;

/**
 * A Router subclass with a protected static method and __callStatic(): code outside the class reaches
 * __callStatic()
 */
class MagicStaticRouter extends Router
{
    /**
     * Not callable from outside: PHP sends [MagicStaticRouter::class, 'hidden'] to __callStatic()
     */
    protected static function hidden(): void
    {
        echo 'hidden ran';
    }

    /**
     * @param array<mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): void
    {
        echo 'callStatic:' . $name;
    }
}
