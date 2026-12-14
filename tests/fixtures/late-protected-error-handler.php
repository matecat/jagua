<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

use Matecat\Jagua\Router;

/**
 * A Router subclass that RouterTest loads only after it registers its protected method with onError()
 */
class JaguaLateProtectedErrorRouter extends Router
{
    protected static function handler(Router $router, string $message): void
    {
        echo 'protected:' . $message;
    }
}
