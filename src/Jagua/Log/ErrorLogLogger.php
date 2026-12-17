<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Log;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * The PSR-3 logger the Router uses when the app gives none (see Router::setLogger()): each record becomes one
 * error_log() line, whatever its level
 *
 * The {placeholders} of the message take the context values that are scalar, null or Stringable; any other
 * placeholder stays as it is.
 *
 * @internal The default of Router::setLogger(); give the Router a logger of the app instead.
 */
final class ErrorLogLogger extends AbstractLogger
{
    /**
     * @param mixed $level The PSR-3 level: not written
     * @param string|Stringable $message The message, with {placeholders} for the context keys
     * @param array<mixed> $context The values of the placeholders
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            if ($value === null || is_scalar($value) || $value instanceof Stringable) {
                $replace['{' . $key . '}'] = (string)$value;
            }
        }

        error_log(strtr((string)$message, $replace));
    }
}
