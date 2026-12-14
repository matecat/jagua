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
 * A Router subclass with a protected static method: the Router scope could call it, code outside cannot
 */
class ProtectedStaticRouter extends Router
{
    /**
     * Not callable from outside, and the class has no __callStatic()
     */
    protected static function protectedStatic(): void
    {
        echo 'protected static ran';
    }
}
