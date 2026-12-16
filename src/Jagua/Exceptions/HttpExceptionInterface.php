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

/**
 * HttpExceptionInterface
 *
 * An interface for type-hinting generic HTTP errors
 */
interface HttpExceptionInterface extends JaguaExceptionInterface
{
    /**
     * The methods the URI allows, for the Allow header of a 405 the router throws
     *
     * Empty for any other HTTP error, and for a 405 built another way, such as abort(405).
     *
     * YAGNI ignored: needed by the PSR-7/15/17 package because its PSR-15 error middleware gets the
     * exception as this interface and must build the Allow header of a 405 without an instanceof check.
     *
     * @return string[]
     */
    public function getAllowedMethods(): array;
}
