<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Exceptions;

use Matecat\Jagua\Routes\Route;
use OverflowException;

/**
 * DuplicateRouteNameException
 *
 * Exception used for when two different routes are registered with the same name
 */
final class DuplicateRouteNameException extends OverflowException implements JaguaExceptionInterface
{
    /**
     * Create an exception for a route name used by two routes
     *
     * @param string $name The duplicated route name
     * @param Route $existing The route that holds the name first
     * @param Route $duplicate The route that tries to take the name
     * @return self
     */
    public static function create(string $name, Route $existing, Route $duplicate): self
    {
        return new self(sprintf(
            'Route name "%s" is used by two routes: "%s" and "%s".',
            $name,
            $existing->originalPath,
            $duplicate->originalPath
        ));
    }
}
