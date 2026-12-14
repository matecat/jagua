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
 * A class whose instance methods come from __call()
 */
class MagicCallController
{
    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $name, array $arguments): void
    {
        $request = $arguments[0];
        assert($request instanceof Request);
        echo 'call:' . $name . ':' . $request->uri();
    }
}
