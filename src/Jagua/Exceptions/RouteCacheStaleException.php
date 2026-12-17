<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Exceptions;

/**
 * RouteCacheStaleException
 *
 * Thrown when the routes the app registers are not the routes in the cache file. Two causes, and the message
 * says which:
 * - the routes changed after the cache was written: delete the cache file and reload;
 * - a route is registered outside the route file, so it runs even when useRouteCache() returned true: move it
 *   into the route file. Deleting the cache file does not fix this, because the next request writes the same
 *   file again.
 */
class RouteCacheStaleException extends RouteCacheException
{
}
