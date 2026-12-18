<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/jagua
 * @license         MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Exceptions;

use LogicException;

/**
 * ReadOnlyCollectionException
 *
 * Thrown when code tries to change a ReadOnlyDataCollection, such as the GET params of a request, through array
 * or property syntax. The data of a request is fixed once the request is built; a value that code computes
 * while it handles the request goes into Request::attributes() instead.
 * Only a bug throws it, so it is unchecked (phpstan.neon): callers need not handle it.
 *
 * Final: it reports a bug, so there is nothing to subclass.
 */
final class ReadOnlyCollectionException extends LogicException implements JaguaExceptionInterface
{
    /**
     * Builds the exception for a change to a key of the request data
     *
     * @param string $key The key the code tried to change
     *
     * @return self
     */
    public static function forKey(string $key): self
    {
        return new self(
            "Cannot change '$key': the request data is read-only. Put the values you compute in Request::attributes()"
        );
    }
}
