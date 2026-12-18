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
 * UnstreamableOutputException
 *
 * Thrown by AbstractResponse::chunk() when the open output buffers cannot carry a stream: a buffer
 * that cannot be removed, or one whose handler changes the content, sits above the bottom buffer.
 * It is thrown before chunk() changes anything, so the response and the buffers stay as they were.
 */
final class UnstreamableOutputException extends LogicException implements JaguaExceptionInterface
{
}
