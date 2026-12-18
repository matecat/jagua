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

use Matecat\Jagua\DataCollection\DataCollection;
use Matecat\Jagua\DataCollection\HeaderDataCollection;
use Matecat\Jagua\DataCollection\ReadOnlyDataCollection;
use Matecat\Jagua\Exceptions\ReadOnlyCollectionException;
use Random\RandomException;
use stdClass;

// Imported, so the compiler turns the call into its own opcode in place of a function call on the param() path
use function array_key_exists;

/**
 * Request
 */
class Request
{

    /**
     * Class properties
     */

    /**
     * Holds the unique identifier of the request in its "value" property, once id() has generated it
     *
     * A copy of the request shares this object, so the copy and the original have the same id, even when id()
     * runs only after the copy. The constructor makes it, so a clone always has one to share.
     */
    private stdClass $identity;

    /**
     * GET (query) parameters
     *
     * @type ReadOnlyDataCollection
     */
    protected ReadOnlyDataCollection $params_get;

    /**
     * POST parameters
     *
     * @type ReadOnlyDataCollection
     */
    protected ReadOnlyDataCollection $params_post;

    /**
     * Named parameters
     *
     * @type ReadOnlyDataCollection
     */
    protected ReadOnlyDataCollection $params_named;

    /**
     * Client cookie data
     *
     * @type ReadOnlyDataCollection
     */
    protected ReadOnlyDataCollection $cookies;

    /**
     * Server created attributes
     *
     * @type ReadOnlyDataCollection
     */
    protected ReadOnlyDataCollection $server;

    /**
     * HTTP request headers; null until headers() builds them
     *
     * @type ReadOnlyDataCollection|null
     */
    protected ?ReadOnlyDataCollection $headers = null;

    /**
     * The values code computes while it handles the request; null until attributes() builds the bag
     *
     * @type DataCollection|null
     */
    protected ?DataCollection $attributes = null;

    /**
     * Uploaded temporary files
     *
     * @type ReadOnlyDataCollection
     */
    protected ReadOnlyDataCollection $files;

    /**
     * The request body
     *
     * @type string|null
     */
    protected ?string $body = null;


    /**
     * Methods
     */

    /**
     * Constructor
     *
     * Create a new Request object and define all of its request data
     *
     * @param array<array-key, mixed> $params_get
     * @param array<array-key, mixed> $params_post
     * @param array<array-key, mixed> $cookies
     * @param array<string, string> $server
     * @param array<string, array{
     *      name: string|array<string>,
     *      full_path: string|array<string>,
     *      type: string|array<string>,
     *      tmp_name: string|array<string>,
     *      error: int|array<int>,
     *      size: int|array<int>
     *  }> $files
     * @param string|null $body
     */
    public function __construct(
        array $params_get = [],
        array $params_post = [],
        array $cookies = [],
        array $server = [],
        array $files = [],
        ?string $body = null
    ) {
        // of() gives an empty array the shared empty collection
        $this->params_get = ReadOnlyDataCollection::of($params_get);
        $this->params_post = ReadOnlyDataCollection::of($params_post);
        $this->cookies = ReadOnlyDataCollection::of($cookies);
        $this->server = ReadOnlyDataCollection::of($server);
        $this->files = ReadOnlyDataCollection::of($files);
        $this->body = $body;

        // Non-injected assignments
        $this->params_named = ReadOnlyDataCollection::of([]);
        $this->identity = new stdClass();
    }

    /**
     * Create a new request object using the built-in "superglobals"
     *
     * @link http://php.net/manual/en/language.variables.superglobals.php
     * @return Request
     */
    public static function createFromGlobals(): Request
    {
        // Create and return a new instance of this
        return new self(
            $_GET,
            $_POST,
            $_COOKIE,
            $_SERVER,
            $_FILES,
            null, // Let our content getter take care of the "body"
        );
    }

    /**
     * Gets a unique ID for the request
     *
     * Generates one on the first call. A copy of the request, from clone or withParamsNamed(), has the same id.
     *
     * @param boolean $hash Whether to give the long form (40 hex chars) or the short one (its last 13 hex chars)
     *
     * @return string
     * @throws RandomException If no source of randomness is available
     */
    public function id(bool $hash = true): string
    {
        // Random, not time-based (uniqid() can be guessed). Same lengths as before:
        // 40 hex chars (sha1) when hashed, 13 (uniqid()) when not.
        $id = $this->identity->value ??= bin2hex(random_bytes(20));

        return $hash ? $id : substr($id, -13);
    }

    /**
     * Returns the GET parameters collection
     *
     * @return ReadOnlyDataCollection
     */
    public function paramsGet(): ReadOnlyDataCollection
    {
        return $this->params_get;
    }

    /**
     * Returns the POST parameters collection
     *
     * @return ReadOnlyDataCollection
     */
    public function paramsPost(): ReadOnlyDataCollection
    {
        return $this->params_post;
    }

    /**
     * Returns the named parameters collection
     *
     * @return ReadOnlyDataCollection
     */
    public function paramsNamed(): ReadOnlyDataCollection
    {
        return $this->params_named;
    }

    /**
     * Gives the request new named parameters
     *
     * The request gets a new collection, so a collection that code already holds keeps the values it had.
     * The router calls it when a route matches; code that handles the request puts its own values in
     * attributes().
     *
     * @internal
     *
     * @param array<array-key, mixed> $params The named parameters
     *
     * @return void
     */
    public function setParamsNamed(array $params): void
    {
        $this->params_named = ReadOnlyDataCollection::of($params);
    }

    /**
     * Returns a copy of the request whose named parameters are the given ones
     *
     * The given array replaces every named parameter of the copy; to add one, pass the current ones too:
     * withParamsNamed(['id' => 7] + $request->paramsNamed()->all()). The request it is called on keeps its own
     * named parameters. Named parameters come from the routing, not from the HTTP message, so they are not a
     * constructor argument: code that builds a request, such as a test that calls a handler directly, adds them
     * this way. The router does not use it, and dispatch() replaces the named parameters for each matching route.
     * The array is kept as given: an int key stays, though the router never gives one, since it keeps only the
     * named groups of a route.
     *
     * @param array<array-key, mixed> $params The named parameters
     *
     * @return static
     */
    public function withParamsNamed(array $params): static
    {
        $copy = clone $this;
        $copy->params_named = ReadOnlyDataCollection::of($params);

        return $copy;
    }

    /**
     * Gives a clone its own attributes bag
     *
     * The collections of request data cannot change, so the clone shares them. The attributes bag can, so a value
     * that one request sets must stay out of the other. The clone also shares the holder of the id, so the two
     * requests have the same id.
     *
     * @return void
     */
    public function __clone(): void
    {
        if (null !== $this->attributes) {
            $this->attributes = clone $this->attributes;
        }
    }

    /**
     * Returns the cookie's collection
     *
     * @return ReadOnlyDataCollection
     */
    public function cookies(): ReadOnlyDataCollection
    {
        return $this->cookies;
    }

    /**
     * Returns the server collection
     *
     * @return ReadOnlyDataCollection
     */
    public function server(): ReadOnlyDataCollection
    {
        return $this->server;
    }

    /**
     * Returns the header's collection
     *
     * Built on the first call from the server vars, which most requests never read as headers
     *
     * @return ReadOnlyDataCollection
     */
    public function headers(): ReadOnlyDataCollection
    {
        return $this->headers ??= ReadOnlyDataCollection::of(HeaderDataCollection::normalize($this->server->values));
    }

    /**
     * Returns the values code computes while it handles the request, such as a flag that a middleware sets for a
     * later one
     *
     * The bag is the one mutable part of the request, and it is apart from the params: param() never reads it.
     * A PSR-7 bridge maps its values, with the named params, to the attributes of a ServerRequestInterface.
     * The router never clears it, so code that runs before the dispatch can fill it.
     *
     * @return DataCollection
     */
    public function attributes(): DataCollection
    {
        return $this->attributes ??= new DataCollection();
    }

    /**
     * Returns the file's collection
     *
     * @return ReadOnlyDataCollection
     */
    public function files(): ReadOnlyDataCollection
    {
        return $this->files;
    }

    /**
     * Gets the request body
     *
     * @return string|null
     */
    public function body(): ?string
    {
        // Only get it once
        if (null === $this->body) {
            // A failed read (false) gives an empty body; a body of "0" stays as it is
            $this->body = (string)@file_get_contents('php://input');
        }

        return $this->body;
    }

    /**
     * Returns all parameters (GET, POST, named, and cookies) that match the mask
     *
     * Takes an optional mask param that contains the names of any params
     * you'd like this method to exclude in the returned array
     *
     * @param string[]|null $mask The parameter mask array
     * @param boolean $fill_with_nulls Whether to fill the returned array
     *                                    with null values to match the given mask
     *
     * @return array<string|int, mixed>
     * @see DataCollection::all
     */
    public function params(?array $mask = null, bool $fill_with_nulls = true): array
    {
        /*
         * Make sure that each key in the mask has at least a
         * null value, so the key exists in the result
         */
        if (null !== $mask && $fill_with_nulls) {
            $filled = array_fill_keys($mask, null);
        } else {
            $filled = [];
        }

        // Merge our params in the cookies, get, post, named order (the last one wins).
        // Cookies come first, so a cookie can never override a GET or POST value with the same name.
        return array_merge(
            $filled,
            $this->cookies->all($mask, false),
            $this->params_get->all($mask, false),
            $this->params_post->all($mask, false),
            $this->params_named->all($mask, false) // Add our named params last
        );
    }

    /**
     * Return a request parameter, or $default if it doesn't exist
     *
     * @param string $key The name of the parameter to return
     * @param mixed $default The default value of the parameter if it contains no value
     *
     * @return mixed
     */
    public function param(string $key, mixed $default = null): mixed
    {
        return $this->lastParam($key) ?? $default;
    }

    /**
     * Returns the value params() holds for a key, without building the merged array
     *
     * The key is looked up in the named, POST, GET and cookie collections, in this order, so the first collection
     * that holds it gives the value that params() keeps as the last one. An integer key is the exception:
     * array_merge() renumbers integer keys, so for them the value comes from params() itself.
     *
     * @param string $key The name of the parameter
     *
     * @return mixed The value, or null when no collection holds the key
     */
    private function lastParam(string $key): mixed
    {
        if ((string)(int)$key === $key) {
            return $this->params()[$key] ?? null;
        }
        // Written out, not a loop over the four collections, so a call builds no array. isset() answers a hit at
        // once; array_key_exists() finds a key that holds null, which stops the lookup too, as params() keeps the
        // null of the last collection.
        $values = $this->params_named->values;
        if (isset($values[$key]) || array_key_exists($key, $values)) {
            return $values[$key];
        }
        $values = $this->params_post->values;
        if (isset($values[$key]) || array_key_exists($key, $values)) {
            return $values[$key];
        }
        $values = $this->params_get->values;
        if (isset($values[$key]) || array_key_exists($key, $values)) {
            return $values[$key];
        }

        return $this->cookies->values[$key] ?? null;
    }

    /**
     * Magic "__isset" method
     *
     * Allows the ability to arbitrarily check the existence of a parameter
     * from this instance while treating it as an instance property
     *
     * @param string $param The name of the parameter
     *
     * @return boolean
     */
    public function __isset(string $param)
    {
        return $this->lastParam($param) !== null;
    }

    /**
     * Magic "__get" method
     *
     * Allows the ability to arbitrarily request a parameter from this instance
     * while treating it as an instance property
     *
     * @param string $param The name of the parameter
     *
     * @return mixed
     */
    public function __get(string $param)
    {
        // lastParam() directly: param() would only add its null default
        return $this->lastParam($param);
    }

    /**
     * Refuses to set a parameter as a property
     *
     * The params are read-only. Without this method PHP would add a dynamic property, which would hide the
     * param that __get() gives. A value that code computes goes into attributes().
     *
     * @param string $param The name of the parameter
     * @param mixed $value The value of the parameter
     *
     * @return void
     * @throws ReadOnlyCollectionException Always
     */
    public function __set(string $param, mixed $value): void
    {
        throw ReadOnlyCollectionException::forRequestParam($param);
    }

    /**
     * Refuses to unset a parameter as a property
     *
     * @param string $param The name of the parameter
     *
     * @return void
     * @throws ReadOnlyCollectionException Always
     */
    public function __unset(string $param): void
    {
        throw ReadOnlyCollectionException::forRequestParam($param);
    }

    /**
     * Is the request secure?
     *
     * @return boolean
     */
    public function isSecure(): bool
    {
        // $_SERVER['HTTPS'] is non-empty for HTTPS requests, but some servers (IIS) set it to "off"
        // for plain HTTP, and "off" is a truthy string.
        $https = $this->server->get('HTTPS');

        return !empty($https) && (!is_string($https) || strtolower($https) !== 'off');
    }

    /**
     * Gets the request IP address
     *
     * @return string
     */
    public function ip(): string
    {
        return $this->server->get('REMOTE_ADDR');
    }

    /**
     * Gets the request user agent
     *
     * @return string
     */
    public function userAgent(): string
    {
        // HeaderDataCollection::normalize() maps the server key HTTP_USER_AGENT to "User-Agent"
        return (string)($this->headers()->get('User-Agent') ?? '');
    }

    /**
     * Gets the request URI
     *
     * @return string
     */
    public function uri(): string
    {
        return $this->server->values['REQUEST_URI'] ?? '/';
    }

    /**
     * Get the request's pathname
     *
     * @return string
     */
    public function pathname(): string
    {
        $uri = $this->uri();

        // Strip the query string from the URI
        return strstr($uri, '?', true) ?: $uri;
    }

    /**
     * Gets the request method or checks it against $is
     *
     * The method is returned as the server sent it; Router matches routes on it case-sensitively.
     * The check against $is ignores case.
     *
     * <code>
     * // POST request example
     * $request->httpMethod() // returns 'POST'
     * $request->httpMethod('post') // returns true
     * $request->httpMethod('get') // returns false
     * </code>
     *
     * @param string|null $is The method to check the current request method against
     * @param boolean $allow_override Whether to allow HTTP method overriding via header or params
     *
     * @return string|boolean
     */
    public function httpMethod(?string $is = null, bool $allow_override = true): bool|string
    {
        $method = $this->server->values['REQUEST_METHOD'] ?? HttpMethod::GET->name;

        // Override
        if ($allow_override && $method === HttpMethod::POST->name) {
            // Sources, in order: the X-HTTP-Method-Override header (or the legacy X_HTTP_METHOD_OVERRIDE
            // server key), then a POST or GET "_method" param. Cookies and named params are not read.
            // Only a known HTTP method is accepted, otherwise the request stays a POST.
            $override = $this->overrideHeader()
                ?? $this->server->get('X_HTTP_METHOD_OVERRIDE')
                ?? $this->params_post->get('_method')
                ?? $this->params_get->get('_method');

            if (is_string($override)) {
                $method = HttpMethod::tryFrom(strtoupper($override))->value ?? $method;
            }
        }

        // We're doing a check
        if (null !== $is) {
            return strcasecmp($method, $is) === 0;
        }

        return $method;
    }

    /**
     * Reads the X-HTTP-Method-Override header from the server vars, without building the headers
     *
     * The headers come from the read-only server vars, so this read gives what headers() would.
     * HeaderDataCollection::normalize() maps only the server key "http_x_http_method_override", in any case, to
     * this header, and keeps the last of the keys that differ only in case: so does array_change_key_case().
     *
     * @return mixed The header value, or null when the request has none
     */
    private function overrideHeader(): mixed
    {
        // A copy of the server vars, which only a POST request makes
        return array_change_key_case($this->server->values)['http_x_http_method_override'] ?? null;
    }

    /**
     * Adds to or modifies the current query string
     *
     * @param string|string[] $key The name of the query param
     * @param mixed|null $value The value of the query param
     *
     * @return string
     */
    public function query(string|array $key, mixed $value = null): string
    {
        $query = [];

        // QUERY_STRING is missing on some SAPIs (e.g. CLI); parse_str() does not accept null.
        parse_str(
            (string)($this->server()->get('QUERY_STRING') ?? ''),
            $query
        );

        if (is_array($key)) {
            $query = array_merge($query, $key);
        } else {
            $query[$key] = $value;
        }

        $request_uri = $this->uri();

        if (str_contains($request_uri, '?')) {
            $request_uri = strstr($request_uri, '?', true);
        }

        return $request_uri . (!empty($query) ? '?' . http_build_query($query) : null);
    }
}
