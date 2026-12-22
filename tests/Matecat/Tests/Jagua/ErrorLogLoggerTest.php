<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Log\ErrorLogLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;
use stdClass;
use Stringable;

/**
 * The logger the Router uses when the app gives none: each record becomes one error_log() line
 */
class ErrorLogLoggerTest extends TestCase
{
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = (string)tempnam(sys_get_temp_dir(), 'jagua-error-log-');
    }

    protected function tearDown(): void
    {
        unlink($this->log);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, array<mixed>, string}>
     */
    public static function interpolations(): array
    {
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'text';
            }
        };

        return [
            'no placeholder' => ['plain', ['file' => '/a'], 'plain'],
            'string' => [
                'cannot write {file}: {reason}',
                ['file' => '/a', 'reason' => 'full'],
                'cannot write /a: full',
            ],
            'int, float, bool, null' => [
                '{i} {f} {t} {n}',
                ['i' => 1, 'f' => 1.5, 't' => true, 'n' => null],
                '1 1.5 1 ',
            ],
            'Stringable' => ['{s}', ['s' => $stringable], 'text'],
            'missing key stays' => ['{file} {other}', ['file' => '/a'], '/a {other}'],
            'array and object stay' => ['{a} {o}', ['a' => [1], 'o' => new stdClass()], '{a} {o}'],
        ];
    }

    /**
     * @param array<mixed> $context
     *
     * @throws InvalidArgumentException
     */
    #[DataProvider('interpolations')]
    public function testLogWritesTheInterpolatedMessage(string $message, array $context, string $line): void
    {
        ini_set('error_log', $this->log);

        (new ErrorLogLogger())->log(LogLevel::WARNING, $message, $context);

        $this->assertSame(['[warning] ' . $line], $this->lines());
    }

    /**
     * The level leads the line, so the error log can be filtered by severity
     */
    public function testEveryLevelWritesOneLine(): void
    {
        ini_set('error_log', $this->log);
        $logger = new ErrorLogLogger();

        $logger->notice('a');
        $logger->warning('b');

        $this->assertSame(['[notice] a', '[warning] b'], $this->lines());
    }

    /**
     * PSR-3: a level the specification does not define throws, and writes nothing
     */
    public function testAnUnknownLevelThrows(): void
    {
        ini_set('error_log', $this->log);

        try {
            (new ErrorLogLogger())->log('verbose', 'a');
            $this->fail('An unknown level must throw');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unknown log level: verbose', $e->getMessage());
        }
        $this->assertSame([], $this->lines());
    }

    /**
     * The error_log() lines, without the date PHP puts in front of each
     *
     * @return list<string>
     */
    private function lines(): array
    {
        $lines = file($this->log, FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(static fn(string $line): string => (string)preg_replace('~^\[[^]]+] ~', '', $line), $lines);
    }
}
