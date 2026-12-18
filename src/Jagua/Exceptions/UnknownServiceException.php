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

use OutOfBoundsException;

/**
 * UnknownServiceException
 *
 * Exception used for when a service was called that doesn't exist
 */
final class UnknownServiceException extends OutOfBoundsException implements JaguaExceptionInterface
{
}
