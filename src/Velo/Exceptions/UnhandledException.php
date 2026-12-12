<?php
/**
 * Velo - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/matecat/velo
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Velo\Exceptions;

use RuntimeException;

/**
 * UnhandledException
 *
 * Exception used for when a exception isn't correctly handled by the router error callbacks
 */
class UnhandledException extends RuntimeException implements VeloExceptionInterface
{
}
