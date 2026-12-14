<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

use Matecat\Jagua\Request;

/**
 * A class whose methods come from __callStatic(), as in a facade
 */
class MagicStaticController
{
    /**
     * Not callable from outside: PHP sends [MagicStaticController::class, 'hidden'] to __callStatic()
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
        $request = $arguments[0];
        assert($request instanceof Request);
        echo 'magic:' . $name . ':' . $request->uri();
    }
}
