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

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\HttpStatus;
use Matecat\Jagua\Tests;

/**
 * HttpStatusTest
 */
class HttpStatusTest extends Tests\AbstractJaguaTestCase
{

    public function testStaticMessageFromCode(): void
    {
        // Set our test data
        $code = 404;
        $message = 'Not Found'; // HTTP 1.1 404 status message

        $this->assertSame($message, HttpStatus::getMessageFromCode($code));
    }

    public function testManualEntryViaConstructor(): void
    {
        // Set our manual test data
        $code = 666;
        $message = 'The devil\'s mark';

        $http_status = new HttpStatus($code, $message);

        $this->assertSame($code, $http_status->getCode());
        $this->assertSame($message, $http_status->getMessage());
    }

    public function testManualEntryViaSetters(): void
    {
        // Set our manual test data
        $constructor_code = 123;
        $code = 666;
        $message = 'The devil\'s mark';

        $http_status = new HttpStatus($constructor_code);
        $http_status->setCode($code);
        $http_status->setMessage($message);

        $this->assertNotSame($constructor_code, $http_status->getCode());
        $this->assertSame($code, $http_status->getCode());
        $this->assertSame($message, $http_status->getMessage());
    }

    public function testAutomaticMessage(): void
    {
        $code = 201;
        $expected_message = 'Created';

        $http_status = new HttpStatus($code);

        $this->assertSame($code, $http_status->getCode());
        $this->assertSame($expected_message, $http_status->getMessage());
    }

    /**
     * The message is the one of the constructor code: a later setCode() does not change it, even when the message
     * was not read before
     */
    public function testSetCodeKeepsTheMessageOfTheConstructorCode(): void
    {
        $http_status = new HttpStatus(200);
        $http_status->setCode(404);

        $this->assertSame('OK', $http_status->getMessage());
        $this->assertSame('404 OK', $http_status->getFormattedString());
    }

    /**
     * A code with no HTTP 1.1 message gets an empty one
     */
    public function testUnknownCodeGivesAnEmptyMessage(): void
    {
        $http_status = new HttpStatus(799);

        $this->assertSame('', $http_status->getMessage());
        $this->assertSame('799 ', (string)$http_status);
    }

    public function testStringOutput(): void
    {
        // Set our manual test data
        $code = 404;
        $expected_string = '404 Not Found';

        // Create and echo our status
        $http_status = new HttpStatus($code);
        echo $http_status;

        $this->expectOutputString($expected_string);

        $this->assertSame($expected_string, $http_status->getFormattedString());
    }
}
