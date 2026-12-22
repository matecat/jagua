<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

use Matecat\Jagua\Router;

/**
 * An error callback that RouterTest loads only after it registers it with onError()
 */
function jagua_late_error_handler(Router $router, string $message): bool
{
    echo 'late:' . $message;

    return true;
}
