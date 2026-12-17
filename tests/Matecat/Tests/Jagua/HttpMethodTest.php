<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\HttpMethod;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * HttpMethodTest
 */
class HttpMethodTest extends TestCase
{
    /**
     * @return array<string, array{HttpMethod|string|array<HttpMethod|string>|null, string|array<string>|null}>
     */
    public static function methods(): array
    {
        return [
            'case' => [HttpMethod::POST, 'POST'],
            'name' => ['GET', 'GET'],
            'null' => [null, null],
            'mixed list' => [[HttpMethod::PUT, 'PATCH'], ['PUT', 'PATCH']],
            'empty list' => [[], []],
        ];
    }

    /**
     * A case becomes its name, in a list too; a string and a null stay as they are
     *
     * @param HttpMethod|string|array<HttpMethod|string>|null $method
     * @param string|array<string>|null $expected
     */
    #[DataProvider('methods')]
    public function testNamesOfTurnsCasesIntoTheirNames(
        HttpMethod|string|array|null $method,
        string|array|null $expected
    ): void {
        $this->assertSame($expected, HttpMethod::namesOf($method));
    }
}
