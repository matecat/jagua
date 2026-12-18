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

namespace Matecat\Jagua\Tests\Mocks;

use Matecat\Jagua\Request;

/**
 * MockRequestFactory
 *
 * Allow for the simple creation of mock requests
 * (great for testing... ;))
 */
class MockRequestFactory
{
    /**
     * Create a new mock request
     *
     * @param string $uri
     * @param string $req_method
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $server
     * @param array<string, mixed> $files
     * @param ?string $body
     * @return Request
     */
    public static function create(
        string $uri = '/',
        string $req_method = 'GET',
        array $parameters = [],
        array $cookies = [],
        array $server = [],
        array $files = [],
        ?string $body = null
    ): Request {
        $req_method = strtoupper(trim($req_method));

        // The request data is read-only, so the URI, the method and the params go in through the constructor
        $server['REQUEST_URI'] = $uri;
        $server['REQUEST_METHOD'] = $req_method;
        $inBody = in_array($req_method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);

        return new Request(
            $inBody ? [] : $parameters,
            $inBody ? $parameters : [],
            $cookies,
            $server,
            $files,
            $body
        );
    }
}
