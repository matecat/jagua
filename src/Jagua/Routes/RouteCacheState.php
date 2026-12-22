<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Routes;

/**
 * What the route cache does in this request: see Router::routeCacheState()
 *
 * A health check or a log line can read it, for example to notice that every request runs the route
 * file again (CacheWithClosures, CacheWithSetup) instead of skipping it (Warm).
 */
enum RouteCacheState: string
{
    /** Router::useRouteCache() was not called: there is no route cache */
    case Off = 'off';

    /** There was no valid cache file: the routes are registered as usual, and the first match() writes the file */
    case Record = 'record';

    /** The cache file was loaded, and the app skips its route file */
    case Warm = 'warm';

    /**
     * The cache file was loaded, but it holds closure routes, which a file cannot store: the app runs its route
     * file again to register the closures, and each respond() is checked against the cache file
     */
    case CacheWithClosures = 'cache_with_closures';

    /**
     * The cache file was loaded, but the route file made setup calls (onError(), onHttpError(), afterDispatch() or
     * setLazyCallbackFactory()) after useRouteCache() and before the first match(): the app runs its route file
     * again so that the calls are made, and each respond() is checked against the cache file. A setup call made
     * before useRouteCache() is not recorded and keeps the state Warm. Wins over CacheWithClosures.
     */
    case CacheWithSetup = 'cache_with_setup';
}
