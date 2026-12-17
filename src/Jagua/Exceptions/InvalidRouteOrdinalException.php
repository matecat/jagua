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

use LogicException;

/**
 * InvalidRouteOrdinalException
 *
 * Thrown by FilterRefineRouteIndex when the code that uses it gets a route ordinal wrong. An ordinal is
 * the position of a route in registration order. The cases:
 * - a route is added at an ordinal that already holds a route, or that holds a cached path the route
 *   does not have;
 * - a route is looked up at an ordinal that holds nothing;
 * - a route cache is imported into an index that already has routes or an earlier import.
 * Only a bug in that code throws it, so it is unchecked (phpstan.neon): callers need not handle it.
 *
 * Final, unlike the other exceptions here: it reports a bug, so there is nothing to subclass.
 */
final class InvalidRouteOrdinalException extends LogicException implements JaguaExceptionInterface
{
}
