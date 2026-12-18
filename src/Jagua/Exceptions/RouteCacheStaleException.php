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
final class RouteCacheStaleException extends RouteCacheException
{
    private const string CHANGED = 'The routes changed after the cache was written: delete the cache file and reload.';

    /**
     * Builds the exception for a respond() call that differs from the route the cache file holds at the same
     * position
     *
     * @param int $call The number of the respond() call, counted from 0
     * @param string $registered The route that the call registers, in the form RouteCache uses for messages
     * @param string $file The path of the cache file
     * @param string $cached The route that the cache file holds at the same position
     */
    public static function callMismatch(int $call, string $registered, string $file, string $cached): self
    {
        return new self(sprintf(
            'Route cache is stale: respond() call #%d registers %s, but the cache file %s holds %s at that '
            . 'position. %s',
            $call,
            $registered,
            $file,
            $cached,
            self::CHANGED
        ));
    }

    /**
     * Builds the exception for a respond() call that comes after the last route the cache file holds
     *
     * @param int $call The number of the respond() call, counted from 0
     * @param string $registered The route that the call registers
     * @param string $file The path of the cache file
     * @param int $count The number of routes that the cache file holds
     */
    public static function pastTheEnd(int $call, string $registered, string $file, int $count): self
    {
        return new self(sprintf(
            'Route cache is stale: respond() call #%d registers %s, but the cache file %s holds only %d routes. %s',
            $call,
            $registered,
            $file,
            $count,
            self::CHANGED
        ));
    }

    /**
     * Builds the exception for a route file that made fewer respond() calls than the cache file holds routes.
     * The first match() detects it.
     *
     * @param int $calls The number of respond() calls that the route file made
     * @param string $file The path of the cache file
     * @param int $count The number of routes that the cache file holds
     */
    public static function countMismatch(int $calls, string $file, int $count): self
    {
        return new self(sprintf(
            'Route cache is stale: the route files made %d respond() calls, but the cache file %s holds %d routes. %s',
            $calls,
            $file,
            $count,
            self::CHANGED
        ));
    }

    /**
     * Builds the exception for a respond() call that differs from the route the cache file holds at the same
     * position, made after useRouteCache() returned true. The usual cause is a route that the app registers
     * outside its route file.
     *
     * @param int $call The number of the respond() call, counted from 0
     * @param string $registered The route that the call registers
     * @param string $file The path of the cache file
     * @param string $cached The route that the cache file holds at the same position
     */
    public static function afterWarm(int $call, string $registered, string $file, string $cached): self
    {
        return new self(sprintf(
            'Route cache misuse: respond() call #%d registers %s after useRouteCache() returned true, and the cache '
            . 'file %s holds %s at that position. Register every route in the route file that runs only when '
            . 'useRouteCache() returns false; deleting the cache file does not fix this.',
            $call,
            $registered,
            $file,
            $cached
        ));
    }
}
