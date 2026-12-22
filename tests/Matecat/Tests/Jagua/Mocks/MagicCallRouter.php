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
 * A Router subclass with a protected method and __call(): code outside the class reaches __call()
 */
class MagicCallRouter extends Router
{
    /**
     * Not callable from outside: PHP sends [MagicCallRouter::class, 'protectedMethod'] to __call()
     */
    protected function protectedMethod(): void
    {
        echo 'protected method ran';
    }

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $name, array $arguments): bool
    {
        echo 'call:' . $name;

        return true;
    }
}
