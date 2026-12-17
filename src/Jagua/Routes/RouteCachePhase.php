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
 * The phases of a recorded route cache (see RouteCache)
 *
 * @internal RouteCache uses it.
 */
enum RouteCachePhase
{
    /**
     * Routes and setup calls are recorded, until the first match() closes the record
     */
    case Recording;

    /**
     * A route registration threw while recording: the table may be partial, so closing it writes nothing
     */
    case Failed;

    /**
     * The first match() wrote the file: a route registered now removes it, since the file lacks that route
     */
    case Written;

    /**
     * The record is over and nothing more is written: the file was not written, or a late route removed it
     * (a failed removal is logged as a warning and not retried)
     */
    case Closed;

    /**
     * The file was loaded: nothing is recorded or written, and the setup flag stays as the file has it
     */
    case Loaded;
}
