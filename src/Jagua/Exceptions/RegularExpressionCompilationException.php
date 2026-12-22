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

use RuntimeException;

/**
 * RegularExpressionCompilationException
 *
 * Exception used for when a regular expression fails to compile
 */
final class RegularExpressionCompilationException extends RuntimeException implements JaguaExceptionInterface
{
}
