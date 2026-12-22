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
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;
use Stringable;

/**
 * The PSR-3 logger the route cache uses when the app gives none (see Router::setLogger()), or when the logger of
 * the app throws (the line then ends with what it threw): each record becomes one error_log() line, which starts
 * with its level in brackets ("[warning] ...")
 *
 * The {placeholders} of the message take the context values that are scalar, null or Stringable; any other
 * placeholder stays as it is.
 *
 * @internal The default of Router::setLogger(); give the Router a logger of the app instead.
 */
final class ErrorLogLogger extends AbstractLogger
{
    /**
     * The levels PSR-3 defines
     */
    private const array LEVELS = [
        LogLevel::EMERGENCY,
        LogLevel::ALERT,
        LogLevel::CRITICAL,
        LogLevel::ERROR,
        LogLevel::WARNING,
        LogLevel::NOTICE,
        LogLevel::INFO,
        LogLevel::DEBUG,
    ];

    /**
     * @param mixed $level The PSR-3 level, one of the LogLevel constants
     * @param string|Stringable $message The message, with {placeholders} for the context keys
     * @param array<mixed> $context The values of the placeholders
     *
     * @throws InvalidArgumentException When the level is not one PSR-3 defines
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (!in_array($level, self::LEVELS, true)) {
            $name = is_scalar($level) ? (string)$level : get_debug_type($level);
            throw new InvalidArgumentException('Unknown log level: ' . $name);
        }
        $replace = [];
        foreach ($context as $key => $value) {
            if ($value === null || is_scalar($value) || $value instanceof Stringable) {
                $replace['{' . $key . '}'] = (string)$value;
            }
        }

        error_log('[' . $level . '] ' . strtr((string)$message, $replace));
    }
}
