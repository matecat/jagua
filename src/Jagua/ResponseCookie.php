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

namespace Matecat\Jagua;

use InvalidArgumentException;

/**
 * ResponseCookie
 *
 * Class to represent an HTTP response cookie
 */
final class ResponseCookie
{
    /**
     * The characters PHP's setcookie() refuses in a cookie path or domain, plus NUL
     *
     * setcookie() throws a ValueError for these, while sending the headers. NUL passes its check,
     * but header() then drops the whole Set-Cookie line.
     */
    private const string ATTRIBUTE_FORBIDDEN = ",; \t\r\n\013\014\0";

    /**
     * The characters PHP's setcookie() refuses in a cookie name, plus NUL: the attribute ones and "="
     */
    private const string NAME_FORBIDDEN = '=' . self::ATTRIBUTE_FORBIDDEN;

    /**
     * The last expiry setcookie() can write: 9999-12-31 23:59:59 UTC
     *
     * A later one has a five-digit year, and setcookie() throws a ValueError for it.
     */
    public const int MAX_EXPIRE = 253402300799;

    /**
     * Class properties
     */

    /**
     * The name of the cookie
     *
     * @type string
     */
    protected string $name;

    /**
     * The string "value" of the cookie
     *
     * @type string
     */
    protected string $value = '';

    /**
     * The date/time that the cookie should expire
     *
     * Represented by a Unix "Timestamp"
     *
     * @type int
     */
    protected int $expire = 0;

    /**
     * The path on the server that the cookie will
     * be available on
     *
     * @type string
     */
    protected string $path;

    /**
     * The domain that the cookie is available to
     *
     * @type string
     */
    protected string $domain;

    /**
     * Whether the cookie should only be transferred
     * over an HTTPS connection or not
     *
     * @type boolean
     */
    protected bool $secure;

    /**
     * Whether the cookie will be available through HTTP
     * only (not available to be accessed through
     * client-side scripting languages like JavaScript)
     *
     * @type boolean
     */
    protected bool $http_only;

    /**
     * The SameSite attribute of the cookie ("Lax", "Strict" or "None")
     *
     * An empty string sends no SameSite attribute, so the browser applies its own default.
     *
     * @type string
     */
    protected string $same_site;


    /**
     * Methods
     */

    /**
     * Constructor
     *
     * @param string $name The name of the cookie
     * @param string|null $value The value to set the cookie with
     * @param int|null $expire The time that the cookie should expire
     * @param string|null $path The path of which to restrict the cookie
     * @param string|null $domain The domain of which to restrict the cookie
     * @param boolean $secure Flag of whether the cookie should only be sent over a HTTPS connection
     * @param boolean $http_only Flag of whether the cookie should only be accessible over the HTTP protocol
     * @param string $same_site The SameSite attribute ("Lax", "Strict", "None"), or "" to send none
     * @throws InvalidArgumentException If the name, the expiry, the path or the domain is one PHP cannot send
     */
    public function __construct(
        string $name,
        ?string $value = null,
        ?int $expire = null,
        ?string $path = null,
        ?string $domain = null,
        ?bool $secure = false,
        bool $http_only = false,
        string $same_site = 'Lax'
    ) {
        // Initialize our properties
        $this->setName($name);
        $this->setValue($value ?? '');
        $this->setExpire($expire ?? 0);
        $this->setPath($path ?? '');
        $this->setDomain($domain ?? '');
        $this->setSecure($secure ?? false);
        $this->setHttpOnly($http_only);
        $this->setSameSite($same_site);
    }

    /**
     * Gets the cookie's name
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Sets the cookie's name
     *
     * @param string $name
     *
     * @return static
     * @throws InvalidArgumentException If the name is empty or holds "=", ",", ";", whitespace or NUL
     */
    public function setName(string $name): static
    {
        if ($name === '' || strpbrk($name, self::NAME_FORBIDDEN) !== false) {
            throw new InvalidArgumentException(
                'A cookie name cannot be empty or contain "=", ",", ";", whitespace or NUL; got ' . self::quoted($name)
            );
        }

        $this->name = $name;

        return $this;
    }

    /**
     * Gets the cookie's value
     *
     * @return string
     */
    public function getValue(): string
    {
        return $this->value;
    }

    /**
     * Sets the cookie's value
     *
     * @param string $value
     *
     * @return static
     */
    public function setValue(string $value): static
    {
        $this->value = $value;

        return $this;
    }

    /**
     * Gets the cookie's expire time
     *
     * @return int
     */
    public function getExpire(): int
    {
        return $this->expire;
    }

    /**
     * Sets the cookie's expire time
     *
     * The time should be an integer
     * representing a Unix timestamp
     *
     * @param int $expire
     *
     * @return static
     * @throws InvalidArgumentException If the expiry is later than MAX_EXPIRE (year 9999)
     */
    public function setExpire(int $expire): static
    {
        if ($expire > self::MAX_EXPIRE) {
            throw new InvalidArgumentException(
                "A cookie expiry cannot be later than the year 9999 (timestamp " . self::MAX_EXPIRE . "); got $expire"
            );
        }

        $this->expire = $expire;

        return $this;
    }

    /**
     * Gets the cookie's path
     *
     * @return string
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Sets the cookie's path
     *
     * @param string $path
     *
     * @return static
     * @throws InvalidArgumentException If the path holds ",", ";", whitespace or NUL
     */
    public function setPath(string $path): static
    {
        self::requireSendableAttribute('path', $path);

        $this->path = $path;

        return $this;
    }

    /**
     * Gets the cookie's domain
     *
     * @return string
     */
    public function getDomain(): string
    {
        return $this->domain;
    }

    /**
     * Sets the cookie's domain
     *
     * @param string $domain
     *
     * @return static
     * @throws InvalidArgumentException If the domain holds ",", ";", whitespace or NUL
     */
    public function setDomain(string $domain): static
    {
        self::requireSendableAttribute('domain', $domain);

        $this->domain = $domain;

        return $this;
    }

    /**
     * Gets the cookie's secure only flag
     *
     * @return boolean
     */
    public function getSecure(): bool
    {
        return $this->secure;
    }

    /**
     * Sets the cookie's secure only flag
     *
     * @param boolean $secure
     *
     * @return static
     */
    public function setSecure(bool $secure): static
    {
        $this->secure = $secure;

        return $this;
    }

    /**
     * Gets the cookie's HTTP only flag
     *
     * @return boolean
     */
    public function getHttpOnly(): bool
    {
        return $this->http_only;
    }

    /**
     * Sets the cookie's HTTP only flag
     *
     * @param boolean $http_only
     *
     * @return static
     */
    public function setHttpOnly(bool $http_only): static
    {
        $this->http_only = $http_only;

        return $this;
    }

    /**
     * Gets the cookie's SameSite attribute
     *
     * @return string
     */
    public function getSameSite(): string
    {
        return $this->same_site;
    }

    /**
     * Sets the cookie's SameSite attribute
     *
     * Browsers reject a "None" cookie that is not also secure.
     *
     * @param string $same_site "Lax", "Strict", "None", or "" to send no attribute
     *
     * @return static
     */
    public function setSameSite(string $same_site): static
    {
        $this->same_site = $same_site;

        return $this;
    }

    /**
     * Throw if PHP's setcookie() would refuse the given path or domain
     *
     * @param string $attribute The attribute name, for the message
     * @param string $value
     * @throws InvalidArgumentException If the value holds ",", ";", whitespace or NUL
     */
    private static function requireSendableAttribute(string $attribute, string $value): void
    {
        if (strpbrk($value, self::ATTRIBUTE_FORBIDDEN) !== false) {
            throw new InvalidArgumentException(
                "A cookie $attribute cannot contain \",\", \";\", whitespace or NUL; got " . self::quoted($value)
            );
        }
    }

    /**
     * Quote a refused value for an exception message, with its control characters escaped
     *
     * @param string $value
     * @return string
     */
    private static function quoted(string $value): string
    {
        return '"' . addcslashes($value, "\0..\37\"\\") . '"';
    }
}
