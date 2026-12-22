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

use RuntimeException;

/**
 * RouteCacheException
 *
 * The base of every route cache error: see Router::useRouteCache(). It is thrown, for example, when a
 * custom route factory builds a cached route with another path or name than it did when the cache was
 * written.
 *
 * A route cache error is a deploy error to fix, not a condition to catch, so it is unchecked for PHPStan
 * (phpstan.neon): callers of respond() need not declare it.
 */
class RouteCacheException extends RuntimeException implements JaguaExceptionInterface
{
}
