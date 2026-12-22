<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/jagua
 * @license         MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\DataCollection;

use InvalidArgumentException;
use Matecat\Jagua\ResponseCookie;

/**
 * ResponseCookieDataCollection
 *
 * A DataCollection for HTTP response cookies
 *
 */
final class ResponseCookieDataCollection extends DataCollection
{

    /**
     * Methods
     */

    /**
     * Constructor
     *
     * @override DataCollection::__construct()
     * @param list<ResponseCookie> $cookies The cookies of this collection
     */
    public function __construct(array $cookies = [])
    {
        parent::__construct();
        foreach ($cookies as $value) {
            // set() builds a cookie, and can throw, only for a value that is not a ResponseCookie
            $this->set($value->getName(), $value); // @phpstan-ignore missingType.checkedException
        }
    }

    /**
     * Set a cookie
     *
     * {@inheritdoc}
     *
     * A value may either be a string or a ResponseCookie instance
     * String values will be converted into a ResponseCookie with
     * the "name" of the cookie being set from the "key"
     *
     * The developer is free to organize this collection
     * however they like, and can be more explicit by passing a more
     * suggested "$key" as the cookie's "domain" and passing in an
     * instance of a ResponseCookie as the "$value"
     *
     * @param string $key The name of the cookie to set
     * @param mixed $value The value of the cookie to set
     *
     * @return static
     * @throws InvalidArgumentException If the name is one PHP cannot send as a cookie name
     * @see DataCollection::set()
     */
    public function set(string $key, mixed $value): static
    {
        if (!$value instanceof ResponseCookie) {
            $value = new ResponseCookie($key, $value);
        }

        return parent::set($key, $value);
    }
}
