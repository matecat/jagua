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
 * file again (ReplayClosures, ReplaySetup) instead of skipping it (Warm).
 */
enum RouteCacheState: string
{
    /** Router::useRouteCache() was not called: there is no route cache */
    case Off = 'off';

    /** There was no valid cache file: the routes are registered as usual, and the first match() writes the file */
    case Record = 'record';

    /** The cache file was loaded, and the app skips its route file */
    case Warm = 'warm';

    /** The cache file was loaded, but it holds closure routes: the app runs its route file to register them */
    case ReplayClosures = 'replay_closures';

    /** The cache file was loaded, but the route file makes setup calls (onError() and the like): the app runs it */
    case ReplaySetup = 'replay_setup';
}
