<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;

/**
 * HttpExceptionTest
 */
class HttpExceptionTest extends AbstractJaguaTestCase
{
    public function testMethodNotAllowedCarriesTheAllowedMethods(): void
    {
        $exception = HttpException::methodNotAllowed(['GET', 'POST']);

        $this->assertSame(405, $exception->getCode());
        $this->assertSame(['GET', 'POST'], $exception->getAllowedMethods());
    }

    public function testMethodNotAllowedGivesAList(): void
    {
        $exception = HttpException::methodNotAllowed(['a' => 'GET', 'b' => 'POST']);

        $this->assertSame(['GET', 'POST'], $exception->getAllowedMethods());
    }

    public function testAnExceptionFromACodeAllowsNoMethod(): void
    {
        $this->assertSame([], HttpException::createFromCode(405)->getAllowedMethods());
    }

    public function testTheInterfaceGivesTheAllowedMethods(): void
    {
        // An onHttpError() handler gets an HttpExceptionInterface: it reads the methods with no instanceof
        $handler = static fn(HttpExceptionInterface $e): array => $e->getAllowedMethods();

        $this->assertSame(['GET'], $handler(HttpException::methodNotAllowed(['GET'])));
    }
}
