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

namespace Matecat\Jagua\Tests\DataCollection;

use Matecat\Jagua\DataCollection\ResponseCookieDataCollection;
use Matecat\Jagua\ResponseCookie;
use Matecat\Jagua\Tests\AbstractJaguaTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use InvalidArgumentException;

/**
 * ResponseCookieDataCollectionTest
 */
class ResponseCookieDataCollectionTest extends AbstractJaguaTestCase
{
    /*
     * Data Providers and Methods
     */

    /**
     * @return array{0: array{ResponseCookie, ResponseCookie}}
     * @throws InvalidArgumentException
     */
    public static function sampleDataProvider(): array
    {
        $sample_cookie = new ResponseCookie(
            'Trevor',
            'is a programmer',
            3600,
            '/',
            'example.com',
            false,
            false
        );

        $sample_other_cookie = new ResponseCookie(
            'Chris',
            'is a boss',
            60,
            '/app/',
            'github.com',
            true,
            true
        );

        return [
            [$sample_cookie, $sample_other_cookie],
        ];
    }


    /*
     * Tests
     */

    /**
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testSet(ResponseCookie $sample_cookie, ResponseCookie $sample_other_cookie): void
    {
        // Create our collection with NO data
        $data_collection = new ResponseCookieDataCollection();

        // Set our data from our test data
        $data_collection->set('first', $sample_cookie);

        $this->assertSame($sample_cookie, $data_collection->get('first'));
        $this->assertInstanceOf(ResponseCookie::class, $data_collection->get('first'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testSetStringConvertsToCookie(): void
    {
        // Create our collection with NO data
        $data_collection = new ResponseCookieDataCollection();

        // Set our data from our test data
        $data_collection->set('first', 'value');

        $this->assertNotSame('value', $data_collection->get('first'));
        $this->assertInstanceOf(ResponseCookie::class, $data_collection->get('first'));
    }

    /**
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testConstructorRoutesThroughSet(
        ResponseCookie $sample_cookie,
        ResponseCookie $sample_other_cookie
    ): void {
        $array_of_cookie_instances = [
            $sample_cookie,
            $sample_other_cookie,
            new ResponseCookie('test'),
        ];

        // Create our collection with NO data
        $data_collection = new ResponseCookieDataCollection($array_of_cookie_instances);
        $this->assertSame($array_of_cookie_instances, array_values($data_collection->all()));

        foreach ($data_collection as $cookie) {
            $this->assertInstanceOf(ResponseCookie::class, $cookie);
        }
    }
}
