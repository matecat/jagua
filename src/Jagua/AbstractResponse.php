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
use Matecat\Jagua\DataCollection\HeaderDataCollection;
use Matecat\Jagua\DataCollection\ResponseCookieDataCollection;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Matecat\Jagua\Exceptions\UnstreamableOutputException;

/**
 * AbstractResponse
 */
abstract class AbstractResponse
{
    /**
     * The name PHP gives a buffer opened without a handler: chunk() can close it and write its content on
     */
    private const string PLAIN_BUFFER = 'default output handler';

    /**
     * The compression buffers that may be closed before they start, writing their content uncompressed
     *
     * PHP has no flag for "a handler that is safe to skip": these two send their Content-Encoding header
     * only when they first compress, so before that, closing them without running them changes nothing
     * the client sees.
     */
    private const array COMPRESSION_BUFFERS = ['ob_gzhandler', 'zlib output compression'];

    /**
     * The status line text of a new response, (string)new HttpStatus(200), written out so that the constructor
     * does not build it
     */
    private const string DEFAULT_STATUS = '200 OK';

    /**
     * Properties
     */

    /**
     * The HTTP version of the response
     *
     * @type string
     */
    protected string $protocolVersion = '1.1';

    /**
     * The response body
     *
     * @type string
     */
    protected string $body = '';

    /**
     * HTTP response status
     *
     * @type HttpStatus
     */
    protected HttpStatus $status;

    /**
     * The status this response chose by itself, as "code message", while the application has chosen none
     *
     * It is the default 200, or a code sendHeaders() adopted from PHP. While the status still reads the
     * same, sendHeaders() follows a status the application set with PHP's own http_response_code() or
     * header('HTTP/1.1 ...'). It is null once the application chose a status: with code(), with a
     * constructor code other than 200. Changing the object status() returns also counts as a choice,
     * because the status then no longer reads the same.
     *
     * @type string|null
     */
    private ?string $ownStatus = null;

    /**
     * HTTP response headers
     *
     * @type HeaderDataCollection
     */
    protected HeaderDataCollection $headers;

    /**
     * HTTP response cookies
     *
     * @type ResponseCookieDataCollection
     */
    protected ResponseCookieDataCollection $cookies;

    /**
     * Whether the response is "locked" from
     * any further modification
     *
     * @type boolean
     */
    protected bool $locked = false;

    /**
     * Whether the response has been sent
     *
     * @type boolean
     */
    protected bool $sent = false;

    /**
     * Whether chunk() has been called: the response is locked and its body goes out in pieces
     *
     * @type boolean
     */
    protected bool $chunked = false;

    /**
     * Whether chunk() may send the response to the client now
     *
     * Router::dispatch() sets it; see allowStreaming().
     *
     * @type boolean
     */
    private bool $streamingAllowed = true;

    /**
     * Whether chunk() may stream on any response while Router::dispatch() or Router::handle() runs; see
     * allowStreamingInDispatch()
     *
     * @type boolean
     */
    private static bool $streamingAllowedInDispatch = true;

    /**
     * The header lines at the first chunk() call, which are the ones the response sends; null before
     *
     * @var list<string>|null
     */
    private ?array $chunkedHeaders = null;

    /**
     * The cookies at the first chunk() call, which are the ones the response sends; null before
     *
     * @var list<ResponseCookie>|null
     */
    private ?array $chunkedCookies = null;

    /**
     * Whether chunk() kept the bottom output buffer open, and flushes it after every piece
     *
     * @type boolean
     */
    private bool $flushesBottomBuffer = false;


    /**
     * Methods
     */

    /**
     * Constructor
     *
     * Create a new AbstractResponse object with a dependency injected Headers instance
     *
     * @param ?string $body The response body's content
     * @param int $status_code The status code
     * @param array<string, string|array<string>> $headers The response header "hash"
     * @throws LockedResponseException If the response is locked
     */
    public function __construct(?string $body = null, int $status_code = 200, array $headers = [])
    {
        // A new response is never locked, so the fields are set without the checks of body() and code()
        $this->body = $body ?? '';
        $this->status = new HttpStatus($status_code);
        // The default status is not a choice, so sendHeaders() may still follow PHP's own
        $this->ownStatus = $status_code === 200 ? self::DEFAULT_STATUS : null;

        // Kept as given, as header() keeps them
        $this->headers = new HeaderDataCollection($headers);
        $this->cookies = new ResponseCookieDataCollection();
    }

    /**
     * Get (or set) the HTTP protocol version
     *
     * Simply calling this method without any arguments returns the current protocol version.
     * Calling with an integer argument, however, attempts to set the protocol version to what
     * was provided by the argument.
     *
     * @param string|null $protocol_version
     *
     * @return ($protocol_version is null ? string : static)
     * @throws LockedResponseException If the response is locked
     */
    public function protocolVersion(?string $protocol_version = null): string|static
    {
        if (null !== $protocol_version) {
            // Require that the response be unlocked before changing it
            $this->requireUnlocked();

            $this->protocolVersion = $protocol_version;

            return $this;
        }

        return $this->protocolVersion;
    }

    /**
     * Get (or set) the response's body content
     *
     * Simply calling this method without any arguments returns the current response body.
     * Calling with an argument, however, sets the response body to what was provided by the argument.
     *
     * @param string|null $body The body content string
     *
     * @return ($body is null ? string : static)
     * @throws LockedResponseException If the response is locked
     */
    public function body(?string $body = null): string|static
    {
        if (null !== $body) {
            // Require that the response be unlocked before changing it
            $this->requireUnlocked();

            $this->body = $body;

            return $this;
        }

        return $this->body;
    }

    /**
     * Returns the status object
     *
     * @return HttpStatus
     */
    public function status(): HttpStatus
    {
        return $this->status;
    }

    /**
     * Returns the header's collection
     *
     * @return HeaderDataCollection
     */
    public function headers(): HeaderDataCollection
    {
        return $this->headers;
    }

    /**
     * Returns the cookie's collection
     *
     * @return ResponseCookieDataCollection
     */
    public function cookies(): ResponseCookieDataCollection
    {
        return $this->cookies;
    }

    /**
     * Get (or set) the HTTP response code
     *
     * Simply calling this method without any arguments returns the current response code.
     * Calling with an integer argument, however, attempts to set the response code to what
     * was provided by the argument.
     *
     * @param int|null $code The HTTP status code to send
     *
     * @return ($code is null ? int : static)
     * @throws LockedResponseException If the response is locked
     */
    public function code(?int $code = null): int|static
    {
        if (null !== $code) {
            // Require that the response be unlocked before changing it
            $this->requireUnlocked();

            $this->status = new HttpStatus($code);
            $this->ownStatus = null;

            return $this;
        }

        return $this->status->getCode();
    }

    /**
     * Prepend a string to the response's content body
     *
     * @param string $content The string to prepend
     *
     * @return static
     * @throws LockedResponseException If the response is locked
     */
    public function prepend(string $content): static
    {
        // Require that the response be unlocked before changing it
        $this->requireUnlocked();

        $this->body = $content . $this->body;

        return $this;
    }

    /**
     * Append a string to the response's content body
     *
     * @param string $content The string to append
     *
     * @return static
     * @throws LockedResponseException If the response is locked
     */
    public function append(string $content): static
    {
        // Require that the response be unlocked before changing it
        $this->requireUnlocked();

        $this->body .= $content;

        return $this;
    }

    /**
     * Check if the response is locked
     *
     * @return boolean
     */
    public function isLocked(): bool
    {
        return $this->locked;
    }

    /**
     * Require that the response is unlocked
     *
     * Throws an exception if the response is locked,
     * preventing any methods from mutating the response
     * when it's locked
     *
     * @return static
     * @throws LockedResponseException  If the response is locked
     */
    public function requireUnlocked(): static
    {
        if ($this->isLocked()) {
            throw new LockedResponseException('Response is locked');
        }

        return $this;
    }

    /**
     * Lock the response from further modification
     *
     * @return static
     */
    public function lock(): static
    {
        $this->locked = true;

        return $this;
    }

    /**
     * Unlock the response from further modification
     *
     * @return static
     */
    public function unlock(): static
    {
        $this->locked = false;

        return $this;
    }

    /**
     * Generates an HTTP compatible status header line string
     *
     * Creates the string based off of the response's properties
     *
     * @return string
     */
    protected function httpStatusLine(): string
    {
        return sprintf('HTTP/%s %s', $this->protocolVersion, $this->status);
    }

    /**
     * Build one "Name: value" header line, safe to pass to header()
     *
     * PHP refuses (and drops) a header line holding CR or LF, so a value such as a redirect
     * URL built from user input could make the whole header disappear. In the value, CR, LF
     * and NUL are percent-encoded instead, so the header is always sent and a redirect URL
     * such as "/\n/evil.example" stays a same-site path ("/%0A/evil.example"), not "//evil.example".
     * In the name they are stripped.
     *
     * @param string $key
     * @param mixed $value
     * @return string
     */
    private function headerLine(string $key, mixed $value): string
    {
        $unsafe = ["\r", "\n", "\0"];

        return str_replace($unsafe, '', $key) . ': ' . str_replace($unsafe, ['%0D', '%0A', '%00'], (string)$value);
    }

    /**
     * The header lines to send, each safe to pass to header()
     *
     * A list value (two Set-Cookie headers, say) gives one line per value. A chunked response sends the
     * headers it had at its first chunk, whether it streamed then or not.
     *
     * @return list<string>
     */
    private function headerLines(): array
    {
        if ($this->chunkedHeaders !== null) {
            return $this->chunkedHeaders;
        }

        $lines = [];
        foreach ($this->headers as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $lines[] = $this->headerLine($key, $one);
            }
        }

        return $lines;
    }

    /**
     * Send our HTTP headers
     *
     * @param boolean $cookies_also Whether to also send the cookies after sending the normal headers
     * @param boolean $override Whether to override the check if headers have already been sent
     *
     * @return static
     */
    public function sendHeaders(bool $cookies_also = true, bool $override = false): static
    {
        // @codeCoverageIgnoreStart
        if (headers_sent() && !$override) {
            return $this;
        }
        // @codeCoverageIgnoreEnd

        // Send our HTTP status line, unless the application chose no status here (the status still
        // reads as the one this response chose by itself) and set one with PHP's own functions:
        // then adopt that one, so code() reports it. The adoption follows PHP's current code, so a
        // reset to 200 also drops an earlier one.
        $nativeCode = http_response_code();
        $adopted = $this->ownStatus === (string)$this->status && is_int($nativeCode);
        if ($adopted) {
            $this->status = new HttpStatus($nativeCode);
            $this->ownStatus = (string)$this->status;
        }
        if (!$adopted || $nativeCode === 200) {
            header($this->httpStatusLine());
        }

        foreach ($this->headerLines() as $line) {
            header($line, false);
        }

        if ($cookies_also) {
            $this->sendCookies($override);
        }

        return $this;
    }

    /**
     * Send our HTTP response cookies
     *
     * @param boolean $override Whether to override the check if headers have already been sent
     *
     * @return static
     */
    public function sendCookies(bool $override = false): static
    {
        // @codeCoverageIgnoreStart
        if (headers_sent() && !$override) {
            return $this;
        }
        // @codeCoverageIgnoreEnd

        // Iterate through our Cookies data collection and set each cookie natively
        /* @var $cookie ResponseCookie */
        foreach ($this->chunkedCookies ?? $this->cookies as $cookie) {
            // Use the built-in PHP "setcookie" function. The options form is the only one that
            // can send SameSite; an empty path, domain or SameSite sends no attribute.
            setcookie($cookie->getName(), $cookie->getValue(), [
                'expires' => $cookie->getExpire(),
                'path' => $cookie->getPath(),
                'domain' => $cookie->getDomain(),
                'secure' => $cookie->getSecure(),
                'httponly' => $cookie->getHttpOnly(),
                'samesite' => $cookie->getSameSite(),
            ]);
        }

        return $this;
    }

    /**
     * Send our body's contents
     *
     * @return static
     */
    public function sendBody(): static
    {
        echo $this->body;

        return $this;
    }

    /**
     * Send the response and lock it
     *
     * @param boolean $override Whether or not to override the check if the response has already been sent
     *
     * @return static
     * @throws ResponseAlreadySentException If the response has already been sent
     */
    public function send(bool $override = false): static
    {
        if ($this->sent && !$override) {
            throw new ResponseAlreadySentException('Response has already been sent');
        }

        // Send our response data
        $this->sendHeaders();
        $this->sendBody();

        // Lock the response from further modification
        $this->lock();

        // Mark as sent
        $this->sent = true;

        // If there running FPM, tell the process manager to finish the server request/response handling
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        return $this;
    }

    /**
     * Check if the response has been sent
     *
     * @return boolean
     */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /**
     * Check if chunk() has been called
     *
     * @return boolean
     */
    public function isChunked(): bool
    {
        return $this->chunked;
    }

    /**
     * Set whether chunk() may send the response to the client now
     *
     * Router::dispatch() calls it before any route runs: it allows streaming only when the caller
     * sends the response (send_response), captures the output with DISPATCH_NO_CAPTURE or
     * DISPATCH_CAPTURE_AND_PREPEND, and the request is not HEAD. When streaming is not allowed,
     * chunk() locks the response and writes its pieces into the output buffers, where dispatch()
     * handles them like any other output: it sends nothing and flushes nothing.
     * Router::handle() calls it too, and never allows streaming. It opens no output buffer, so
     * chunk() writes its pieces to the buffer the caller opened, or straight to the output.
     * While dispatch() or handle() runs, chunk() on any other response follows the same rule (see
     * allowStreamingInDispatch()).
     *
     * @internal
     * @param bool $allowed
     * @return static
     */
    public function allowStreaming(bool $allowed): static
    {
        $this->streamingAllowed = $allowed;

        return $this;
    }

    /**
     * Set whether chunk() may stream on any response, until the next call
     *
     * Router::dispatch() and Router::handle() set it while they run, so a response their routes chunk
     * follows the rule of their response, whenever it was created. A response
     * keeps the rule its first chunk() call followed.
     *
     * @internal
     * @param bool $allowed
     * @return bool The previous setting
     */
    public static function allowStreamingInDispatch(bool $allowed): bool
    {
        $previous = self::$streamingAllowedInDispatch;
        self::$streamingAllowedInDispatch = $allowed;

        return $previous;
    }

    /**
     * Check if chunk() may send the response to the client now
     *
     * @internal
     * @return bool
     */
    public function isStreamingAllowed(): bool
    {
        return $this->streamingAllowed && self::$streamingAllowedInDispatch;
    }

    /**
     * Stream the response: send the body and the given piece now and flush them to the client
     *
     * The first call opens the stream. It checks the open output buffers, sends the status line
     * and the headers, closes the buffers the stream does not keep, writes their content, then
     * locks the response. Every call writes the body, empties it, writes $str and flushes.
     * The web server frames the body (chunked transfer or a closed connection), so this method
     * writes no framing.
     *
     * The output reaches the client as PHP would write it: every buffer that stays open runs its
     * handler on everything written after it. Only the bottom buffer (level 1) can stay open, because
     * only the top buffer can be flushed:
     * - a buffer without a handler, or whose handler PHP disabled after it failed, is closed and its
     *   content is written on;
     * - above the bottom, a compression buffer (ob_gzhandler, zlib.output_compression) that has not
     *   compressed anything yet is closed without running it, so its content is written on uncompressed;
     * - the bottom buffer stays open when it has a handler or cannot be removed: it is flushed after
     *   every piece, so ob_gzhandler or zlib.output_compression there compresses the whole stream.
     * Any other buffer (one that cannot be removed, or whose handler changes the content, above the
     * bottom) makes chunk() throw UnstreamableOutputException before it changes anything.
     *
     * Router::dispatch() decides whether the response may stream: see allowStreaming().
     *
     * The stream ends with the request, or earlier with send(), which under PHP-FPM closes the
     * connection. Set the status code, the headers and the cookies before the first call: they are
     * sent then. code() throws after it, and later changes to the headers and the cookies are not
     * sent, also when the response does not stream.
     *
     * @param string|null $str A piece of the body to send now
     * @return static
     * @throws UnstreamableOutputException If the open output buffers cannot carry the stream
     */
    public function chunk(?string $str = null): static
    {
        if (!$this->chunked) {
            // Check every buffer before changing anything: a stack the stream cannot pass throws here
            $keepBottom = $this->isStreamingAllowed() && self::streamKeepsBottomBuffer();
            // The rule of the first call holds for the whole stream
            $this->streamingAllowed = $this->isStreamingAllowed();

            // A streamed response sends its headers now. One that cannot stream keeps these, so it
            // sends the same ones later.
            // As strings: a Stringable value changed later must not change what is sent
            $this->chunkedHeaders = $this->headerLines();
            $this->chunkedCookies = array_values(
                array_map(static fn(ResponseCookie $cookie) => clone $cookie, $this->cookies->all())
            );
            if ($this->streamingAllowed) {
                $this->sendHeaders();

                $pending = '';
                while (ob_get_level() > ($keepBottom ? 1 : 0)) {
                    $pending = ob_get_clean() . $pending;
                }
                echo $pending;

                $this->flushesBottomBuffer = $keepBottom;
            }

            $this->lock();
            $this->chunked = true;
        }

        if ($this->body !== '') {
            $this->sendBody();
            // The response is locked, so body('') would throw: write the property
            $this->body = '';
        }

        if ($str !== null) {
            echo $str;
        }

        if ($this->streamingAllowed) {
            // Flush the kept buffer only when it holds something: zlib cannot sync-flush twice with
            // nothing in between, so ob_gzhandler would fail, PHP would disable it, and the stream
            // would end without its gzip trailer
            if ($this->flushesBottomBuffer && ob_get_level() === 1 && ob_get_length() > 0) {
                ob_flush();
            }
            flush();
        }

        return $this;
    }

    /**
     * Check that a stream can pass through the open output buffers, without changing them
     *
     * @return bool Whether the bottom buffer stays open, to be flushed after every piece
     * @throws UnstreamableOutputException If a buffer above the bottom cannot be removed or changes
     *                                     the content, or the bottom buffer stays open and cannot be flushed
     */
    private static function streamKeepsBottomBuffer(): bool
    {
        $keepBottom = false;

        foreach (ob_get_status(true) as $index => $status) {
            $level = $index + 1;
            $name = $status['name'];
            $flags = $status['flags'];
            $removable = ($flags & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0;
            // A handler that failed once is disabled: PHP passes the content through it unchanged
            $plain = $name === self::PLAIN_BUFFER || ($flags & PHP_OUTPUT_HANDLER_DISABLED) !== 0;

            if ($level === 1) {
                if ($removable && $plain) {
                    continue;
                }
                if (($flags & PHP_OUTPUT_HANDLER_FLUSHABLE) === 0) {
                    throw new UnstreamableOutputException(
                        "The bottom output buffer (\"$name\") must stay open and cannot be flushed: chunk() cannot stream through it"
                    );
                }
                $keepBottom = true;
                continue;
            }

            if (!$removable || !($plain || self::isUnstartedCompressionBuffer($name, $flags))) {
                throw new UnstreamableOutputException(
                    "The output buffer at level $level (\"$name\") "
                    . ($removable ? 'changes the content' : 'cannot be removed')
                    . ': chunk() cannot stream through it. Close it before streaming.'
                );
            }
        }

        return $keepBottom;
    }

    /**
     * Check that a buffer is a compression buffer that has not compressed anything yet
     *
     * ob_get_clean() closes such a buffer without sending a Content-Encoding header, so its content
     * can be written on uncompressed. chunk() and Router::dispatch() share this rule.
     *
     * @internal
     * @param string $name The buffer name, as ob_get_status() reports it
     * @param int $flags The buffer flags, as ob_get_status() reports them
     * @return bool
     */
    public static function isUnstartedCompressionBuffer(string $name, int $flags): bool
    {
        return in_array($name, self::COMPRESSION_BUFFERS, true) && ($flags & PHP_OUTPUT_HANDLER_STARTED) === 0;
    }

    /**
     * Sets a response header
     *
     * Example: header('Set-Cookie', ['a=1', 'b=2']) sends two Set-Cookie lines.
     *
     * @param string $key The name of the HTTP response header
     * @param mixed $value The value to set the header with; a list sends one header line per value
     *
     * @return static
     */
    public function header(string $key, mixed $value): static
    {
        $this->headers->set($key, $value);

        return $this;
    }

    /**
     * Sets a response cookie
     *
     * @param string $key The name of the cookie
     * @param string|null $value The value to set the cookie with
     * @param int|null $expiry The time that the cookie should expire
     * @param string|null $path The path of which to restrict the cookie
     * @param string|null $domain The domain of which to restrict the cookie
     * @param boolean $secure Flag of whether the cookie should only be sent over a HTTPS connection
     * @param boolean $httponly Flag of whether the cookie should only be accessible over the HTTP protocol
     * @param string $samesite The SameSite attribute ("Lax", "Strict", "None"), or "" to send none
     *
     * @return static
     * @throws InvalidArgumentException If the name, the expiry, the path or the domain is one PHP cannot send
     */
    public function cookie(
        string $key,
        ?string $value = null,
        ?int $expiry = 0,
        ?string $path = '/',
        ?string $domain = null,
        ?bool $secure = false,
        bool $httponly = false,
        string $samesite = 'Lax'
    ): static {
        if (null === $expiry) {
            $expiry = time() + (3600 * 24 * 30);
        }

        $this->cookies->set(
            $key,
            new ResponseCookie($key, $value ?? '', $expiry, $path, $domain, $secure, $httponly, $samesite)
        );

        return $this;
    }

    /**
     * Tell the browser not to cache the response
     *
     * @return static
     */
    public function noCache(): static
    {
        $this->header('Pragma', 'no-cache');
        $this->header('Cache-Control', 'no-store, no-cache');

        return $this;
    }

    /**
     * Redirects the request to another URL
     *
     * @param string $url The URL to redirect to
     * @param int $code The HTTP status code to use for redirection
     *
     * @return static
     * @throws LockedResponseException If the response is locked
     */
    public function redirect(string $url, int $code = 302): static
    {
        $this->code($code);
        $this->header('Location', $url);
        $this->lock();

        return $this;
    }


    /**
     * Converts the given object to a JSON representation.
     *
     * @param mixed $object The data to be encoded as JSON.
     * @param ?string $jsonp_prefix Optional JSONP prefix to wrap the JSON response.
     * @return static Returns the current instance for method chaining.
     */
    abstract public function json(mixed $object, ?string $jsonp_prefix = null): static;
}
