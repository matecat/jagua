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
 * It records until the first match() closes it, which writes the file (Written) or does not (Closed). A route
 * registration that threw while recording (Failed) leaves the table partial, so closing it writes nothing. A route
 * or a setup call recorded once Written removes the file, which lacks it.
 *
 * @internal RouteCache uses it.
 */
enum RouteCachePhase
{
    case Recording;
    case Failed;
    case Written;
    case Closed;
}
