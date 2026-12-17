<?php
/**
 *
 * @author Domenico Lupinetti (Ostico) domenico@translated.net / ostico@gmail.com
 * Date: 15/10/25
 * Time: 16:03
 *
 */

declare(strict_types=1);

namespace Matecat\Jagua;

enum HttpMethod: string
{
    case GET = 'GET';
    case POST = 'POST';
    case PUT = 'PUT';
    case DELETE = 'DELETE';
    case HEAD = 'HEAD';
    case OPTIONS = 'OPTIONS';
    case PATCH = 'PATCH';
    case TRACE = 'TRACE';
    case CONNECT = 'CONNECT';

    /**
     * The method names a route factory takes: each case becomes its value (the uppercase name), a string and a
     * null stay as they are
     *
     * @param HttpMethod|string|array<HttpMethod|string>|null $method
     *
     * @return ($method is array ? array<string> : string|null)
     */
    public static function namesOf(HttpMethod|string|array|null $method): string|array|null
    {
        if (is_array($method)) {
            // A value of another type reaches the route factory as it is, and the factory rejects it
            $names = [];
            foreach ($method as $key => $m) {
                $names[$key] = $m instanceof self ? $m->value : $m;
            }

            return $names;
        }

        return $method instanceof self ? $method->value : $method;
    }
}
