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

use InvalidArgumentException;
use Matecat\Jagua\ResponseCookie;
use Matecat\Jagua\Tests;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ResponseCookieTest
 *
 * @phpstan-type CookieData array{
 *     name: string,
 *     value: string,
 *     expire: int,
 *     path: string,
 *     domain: string,
 *     secure: bool,
 *     http_only: bool,
 * }
 */
class ResponseCookieTest extends Tests\AbstractJaguaTestCase
{
    /*
     * Data Providers and Methods
     */

    /**
     * @return array{0: array{CookieData, CookieData, CookieData}}
     */
    public static function sampleDataProvider(): array
    {
        // Populate our sample data
        $default_sample_data = [
            'name' => 'default',
            'value' => '',
            'expire' => 0,
            'path' => '',
            'domain' => '',
            'secure' => false,
            'http_only' => false,
        ];

        $sample_data = [
            'name' => 'Trevor',
            'value' => 'is a programmer',
            'expire' => 3600,
            'path' => '/',
            'domain' => 'example.com',
            'secure' => false,
            'http_only' => false,
        ];

        $sample_data_other = [
            'name' => 'Chris',
            'value' => 'is a boss',
            'expire' => 60,
            'path' => '/app/',
            'domain' => 'github.com',
            'secure' => true,
            'http_only' => true,
        ];

        return [
            [$default_sample_data, $sample_data, $sample_data_other],
        ];
    }


    /*
     * Tests
     */

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testNameGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie($sample_data['name']);

        $this->assertSame($sample_data['name'], $response_cookie->getName());
        $this->assertIsString($response_cookie->getName());

        $response_cookie->setName($sample_data_other['name']);

        $this->assertSame($sample_data_other['name'], $response_cookie->getName());
        $this->assertIsString($response_cookie->getName());
    }

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testValueGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie($defaults['name'], $sample_data['value']);

        $this->assertSame($sample_data['value'], $response_cookie->getValue());
        $this->assertIsString($response_cookie->getValue());

        $response_cookie->setValue($sample_data_other['value']);

        $this->assertSame($sample_data_other['value'], $response_cookie->getValue());
        $this->assertIsString($response_cookie->getValue());
    }

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testExpireGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie(
            $defaults['name'],
            null,
            $sample_data['expire']
        );

        $this->assertSame($sample_data['expire'], $response_cookie->getExpire());
        $this->assertIsInt($response_cookie->getExpire());

        $response_cookie->setExpire($sample_data_other['expire']);

        $this->assertSame($sample_data_other['expire'], $response_cookie->getExpire());
        $this->assertIsInt($response_cookie->getExpire());
    }

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testPathGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie(
            $defaults['name'],
            null,
            null,
            $sample_data['path']
        );

        $this->assertSame($sample_data['path'], $response_cookie->getPath());
        $this->assertIsString($response_cookie->getPath());

        $response_cookie->setPath($sample_data_other['path']);

        $this->assertSame($sample_data_other['path'], $response_cookie->getPath());
        $this->assertIsString($response_cookie->getPath());
    }

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testDomainGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie(
            $defaults['name'],
            null,
            null,
            null,
            $sample_data['domain']
        );

        $this->assertSame($sample_data['domain'], $response_cookie->getDomain());
        $this->assertIsString($response_cookie->getDomain());

        $response_cookie->setDomain($sample_data_other['domain']);

        $this->assertSame($sample_data_other['domain'], $response_cookie->getDomain());
        $this->assertIsString($response_cookie->getDomain());
    }

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testSecureGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie(
            $defaults['name'],
            null,
            null,
            null,
            null,
            $sample_data['secure']
        );

        $this->assertSame($sample_data['secure'], $response_cookie->getSecure());
        $this->assertIsBool($response_cookie->getSecure());

        $response_cookie->setSecure($sample_data_other['secure']);

        $this->assertSame($sample_data_other['secure'], $response_cookie->getSecure());
        $this->assertIsBool($response_cookie->getSecure());
    }

    /**
     * @param CookieData $defaults
     * @param CookieData $sample_data
     * @param CookieData $sample_data_other
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testHttpOnlyGetSet(array $defaults, array $sample_data, array $sample_data_other): void
    {
        $response_cookie = new ResponseCookie(
            $defaults['name'],
            null,
            null,
            null,
            null,
            false,
            $sample_data['http_only']
        );

        $this->assertSame($sample_data['http_only'], $response_cookie->getHttpOnly());
        $this->assertIsBool($response_cookie->getHttpOnly());

        $response_cookie->setHttpOnly($sample_data_other['http_only']);

        $this->assertSame($sample_data_other['http_only'], $response_cookie->getHttpOnly());
        $this->assertIsBool($response_cookie->getHttpOnly());
    }

    /**
     * Every value PHP's setcookie() refuses, plus NUL, which makes header() drop the cookie
     *
     * @return array<string, array{0: array{0: string, 1?: ?string, 2?: ?int, 3?: ?string, 4?: ?string}}>
     */
    public static function unsendableCookieProvider(): array
    {
        return [
            'empty name' => [['']],
            'name with "="' => [['a=b']],
            'name with ","' => [['a,b']],
            'name with ";"' => [['a;b']],
            'name with a space' => [['a b']],
            'name with a tab' => [["a\tb"]],
            'name with CR' => [["a\rb"]],
            'name with LF' => [["a\nb"]],
            'name with a vertical tab' => [["a\013b"]],
            'name with a form feed' => [["a\014b"]],
            'name with NUL' => [["a\0b"]],
            'expiry after the year 9999' => [['a', 'v', ResponseCookie::MAX_EXPIRE + 1]],
            'path with ";"' => [['a', 'v', 0, '/a;b']],
            'path with a space' => [['a', 'v', 0, '/a b']],
            'path with NUL' => [['a', 'v', 0, "/a\0b"]],
            'domain with ","' => [['a', 'v', 0, '/', 'a.example,b.example']],
            'domain with LF' => [['a', 'v', 0, '/', "example.com\nX-Evil: 1"]],
        ];
    }

    /**
     * @param array{0: string, 1?: ?string, 2?: ?int, 3?: ?string, 4?: ?string} $arguments
     * @throws InvalidArgumentException
     */
    #[DataProvider('unsendableCookieProvider')]
    public function testConstructorRefusesWhatSetcookieCannotSend(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ResponseCookie(...$arguments);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testSettersRefuseWhatSetcookieCannotSendAndKeepTheValue(): void
    {
        $cookie = new ResponseCookie('name', 'value', 60, '/path', 'example.com');

        $setters = [
            'setName' => fn() => $cookie->setName('bad name'),
            'setExpire' => fn() => $cookie->setExpire(ResponseCookie::MAX_EXPIRE + 1),
            'setPath' => fn() => $cookie->setPath('/a;b'),
            'setDomain' => fn() => $cookie->setDomain('a b'),
        ];
        foreach ($setters as $setter => $call) {
            try {
                $call();
                $this->fail("$setter() must refuse a value setcookie() cannot send");
            } catch (InvalidArgumentException) {
                // Refused
            }
        }

        $this->assertSame('name', $cookie->getName());
        $this->assertSame(60, $cookie->getExpire());
        $this->assertSame('/path', $cookie->getPath());
        $this->assertSame('example.com', $cookie->getDomain());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testCookieAcceptsWhatSetcookieCanSend(): void
    {
        // setcookie() URL-encodes the value, so any value is sendable; the last expiry is the end of the year 9999
        $cookie = new ResponseCookie('name', "v; =\r\n\0", ResponseCookie::MAX_EXPIRE, '/a/b', '.example.com');

        $this->assertSame("v; =\r\n\0", $cookie->getValue());
        $this->assertSame(253402300799, ResponseCookie::MAX_EXPIRE);
        $this->assertSame(ResponseCookie::MAX_EXPIRE, $cookie->getExpire());
        $this->assertSame(-1, $cookie->setExpire(-1)->getExpire());
    }
}
