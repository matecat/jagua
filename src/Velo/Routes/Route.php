<?php

/**
 * Velo - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/velo
 * @license         MIT
 */

declare(strict_types=1);

namespace Matecat\Velo\Routes;

use InvalidArgumentException;
use RuntimeException;
use Matecat\Velo\Exceptions\RegularExpressionCompilationException;
use Matecat\Velo\Exceptions\RoutePathCompilationException;
use Matecat\Velo\HttpMethod;

/**
 * Route
 *
 * Class to represent a route definition
 */
class Route
{

    /**
     * The namespace associated with the given context or functionality
     *
     * @type string
     */
    public readonly string $namespace;

    /**
     * The callback method to execute when the route is matched
     *
     * Any valid "callable" type is allowed
     *
     * @link http://php.net/manual/en/language.types.callable.php
     * @type callable
     */
    public readonly mixed $callback;

    /**
     * The URL path to match
     *
     * Allows for regular expression matching and/or basic string matching
     *
     * Examples:
     * - '/posts'
     * - '/posts/[:post_slug]'
     * - '/posts/[i:id]'
     *
     * @type string
     */
    public readonly string $path;

    /**
     * The original path of the route before any modification or processing
     *
     * @type string
     */
    public readonly string $originalPath;

    /**
     * @var string
     */
    private string $processedPath;

    /**
     * The HTTP method to match
     *
     * May either be represented as a string or an array containing multiple methods to match
     *
     * Examples:
     * - 'POST'
     * - array('GET', 'POST')
     *
     * @var string|string[]|null
     */
    public readonly string|array|null $method;

    /**
     * Whether to count this route as a match when counting total matches
     *
     * @type boolean
     */
    public readonly bool $countMatch;

    /**
     * The name of the route
     *
     * Mostly used for reverse routing
     *
     * @type ?string
     */
    protected ?string $name = null;

    /**
     * How many times setName() ran on a route whose name a RouteCollection indexed
     *
     * RouteCollection::prepareNamed() compares it with the count of its last build, so a route
     * named or renamed after that build is keyed again. A route not yet in a collection, such as
     * one Router::respond() returns, is keyed with its current name when it joins one.
     */
    private static int $nameChanges = 0;

    /**
     * Whether a RouteCollection holds this route in its name keys (by its name, or by its object hash
     * when unnamed), so setName() must mark the name keys stale
     *
     * The flag stays set when the route leaves the collection, and a clone copies it: a later
     * setName() then only makes the next prepareNamed() build the keys again.
     */
    private bool $isNameIndexed = false;

    /**
     * The regular expression pattern used for matching
     *
     * @type string
     */
    private string $regex;
    /**
     * Indicates if the condition is negated
     *
     * @type boolean
     */
    public readonly bool $isNegated;

    /**
     * The star path: it matches every request, or the namespace root in a namespace.
     * A null path is read as this value.
     *
     * @type string
     */
    public const string STAR_PATH = '*';
    /**
     * Indicates whether a custom regular expression is used
     *
     * @type boolean
     */
    public readonly bool $isCustomRegex;
    /**
     * Indicates if the custom regular expression is negated
     *
     * @type boolean
     */
    public readonly bool $isNegatedCustomRegex;

    /**
     * Indicates whether the route is dynamic (contains parameters)
     *
     * @type boolean
     */
    public readonly bool $isDynamic;

    /**
     * True for a "*" route registered inside a namespace (Router::with()): it matches
     * the namespace root and every path below it.
     *
     * @var bool
     */
    public readonly bool $isNamespaceCatchAll;

    /**
     * True when the route is middleware: its path is "*" (global or inside a namespace) or
     * negated ("!..."). Middleware runs on every request it matches; of the other routes,
     * dispatch runs only the first one whose path and method match.
     *
     * @var bool
     */
    public readonly bool $isMiddleware;

    /**
     * Constructor
     *
     * @param callable $callback
     * @param string|null $path
     * @param string|string[]|null $method
     * @param string|null $namespace
     * @param bool|null $count_match
     * @param string|null $name
     * @throws InvalidArgumentException If the provided HTTP method is not valid, or the path is "!*"
     */
    public function __construct(
        callable $callback,
        ?string $path = self::STAR_PATH,
        string|array|null $method = null,
        ?string $namespace = '',
        ?bool $count_match = true,
        ?string $name = null
    ) {
        // Initialize some properties (do not use setter and getter, for fast access use public readonly properties)
        $this->callback = $callback;
        $this->namespace = $namespace ?? '';
        $this->name = $name;
        $this->originalPath = $path ?? '';

        // Determine whether there is a "countable" match condition for this route.
        // Prefer an explicitly provided $count_match flag if set;
        // otherwise, consider the given $path (or a STAR_PATH fallback) and
        // set countMatch to true only when it is not the STAR_PATH.
        $this->countMatch = $count_match ?? ($path ?? self::STAR_PATH) !== static::STAR_PATH;

        // Validate the method (a string such as 'POST', or an array of them) against the HttpMethod enum.
        // Names are case-sensitive: 'get' throws InvalidArgumentException, like any invalid method.
        // Allow null, otherwise expect an array or a string.
        // No method, or one valid name, is the common case and is settled here: a method call
        // per route costs more than the check. validateMethod() handles arrays and the errors.
        if ($method === null) {
            $this->method = null;
        } elseif (is_string($method) && HttpMethod::tryFrom($method) !== null) {
            $this->method = $method;
        } else {
            $this->method = $this->validateMethod($method);
        }

        // Peek at the first two characters of the compiled path string, if present.
        // These are used to detect negation "!" and custom-regex "@" prefixes.
        $first = $path[0] ?? null;
        $second = $path[1] ?? null;

        // Flag if the path is a negated pattern (starts with "!").
        $this->isNegated = $first == '!';

        // "!*" would mean "no URI": after the "!" the "*" is a literal asterisk that no URI
        // equals, so the negation made the route run on every request. Refuse it.
        if ($path === '!' . self::STAR_PATH) {
            throw new InvalidArgumentException('The route path "!*" never matches a URI; it is not allowed.');
        }

        // Set true when the route path is a negated custom-regex pattern, i.e. it starts with "!@"
        // - $this->isNegated is true if the first character is "!"
        // - $second == '@' confirms the custom-regex marker follows the negation
        $this->isNegatedCustomRegex = $this->isNegated && $second == '@';

        // Custom regex if it starts with "@" or is a negated custom regex ("!@")
        $this->isCustomRegex = ($first === '@') || $this->isNegatedCustomRegex;

        // A namespaced "*" route matches the namespace root and everything below it.
        // It is indexed as a catch-all and always checked with its compiled regex.
        $this->isNamespaceCatchAll = $this->namespace !== ''
            && ($path ?? self::STAR_PATH) === self::STAR_PATH;

        // Middleware: a "*" route (global or namespaced) or a negated route. Dispatch runs every
        // middleware that matches, and only the first of the other routes.
        $this->isMiddleware = $this->isNegated || ($path ?? self::STAR_PATH) === self::STAR_PATH;

        $this->isDynamic =
            !$this->isCustomRegex &&
            (
                str_contains($path ?? '', '[') ||
                str_contains($path ?? '', '?') ||
                str_contains($this->namespace, '[') ||
                str_contains($this->namespace, '?')
            );

        // Normalize/compile the incoming path into a fully qualified path or regex,
        // based on the current namespace and special syntaxes (e.g., "@regex", "!@negated-regex", or STAR_PATH).
        // A plain route (not negated, no custom regex, not a namespaced "*") is the namespace
        // followed by the path: build it here, since the call per route costs more than the join.
        $this->processedPath = ($this->isNegated || $this->isCustomRegex || $this->isNamespaceCatchAll)
            ? RouteRegexCompiler::processPathString(
                $this->namespace,
                $path ?? self::STAR_PATH,
                $this->isNegated,
                $this->isCustomRegex,
                $this->isNegatedCustomRegex
            )
            : $this->namespace . ($path ?? self::STAR_PATH);

        $this->path = ltrim($this->processedPath, '^/');
    }

    /**
     * Get the name
     *
     * @return string|null
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * Set the name
     *
     * An override must call parent::setName(), or RouteCollection::prepareNamed() keeps stale name keys.
     *
     * @param ?string $name
     *
     * @return static
     */
    public function setName(?string $name = null): static
    {
        $this->name = $name;
        if ($this->isNameIndexed) {
            self::$nameChanges++;
        }
        return $this;
    }

    /**
     * How many times setName() ran on a route whose name a RouteCollection indexed
     *
     * @return int
     */
    public static function nameChanges(): int
    {
        return self::$nameChanges;
    }

    /**
     * Mark the route as held in the name keys of a RouteCollection, so a later setName() marks them stale
     *
     * @internal Called by RouteCollection when it keys the route by its name, or by its object hash when unnamed
     * @return void
     */
    public function markNameIndexed(): void
    {
        $this->isNameIndexed = true;
    }

    /**
     * @type boolean
     */
    private bool $isCompiled = false;

    /**
     * Compiles the route path into a regular expression and caches it.
     *
     * @return string Returns the compiled regex.
     * @throws RoutePathCompilationException If the route path cannot be compiled
     * @throws RuntimeException
     */
    public function getCompiledRegex(): string
    {
        if ($this->isCompiled) {
            return $this->regex;
        }

        // Build the regex if it wasn't cached.
        $this->regex = $this->compileRegexp();
        $this->isCompiled = true;
        return $this->regex;
    }

    /**
     * Magic "__invoke" method
     *
     * The __invoke() method is called when a script tries to call an object as a function.
     *
     * Allows the ability to arbitrarily call this instance like a function.
     * All arguments are passed to the callback method
     *
     * @return mixed
     */
    public function __invoke(): mixed
    {
        return call_user_func_array(
            $this->callback,
            func_get_args()
        );
    }

    /**
     * Validates HTTP method(s) against the HttpMethod enum.
     *
     * Method names are case-sensitive (RFC 9110, section 9.1): only the uppercase names are valid,
     * so "get" throws.
     *
     * @param string|string[]|null $method The HTTP method(s) to validate.
     * @return string|string[]|null The method for a string, a list of methods for an array, or null if unconstrained.
     *
     * @throws InvalidArgumentException If any method string is not a valid uppercase HTTP method.
     */
    private function validateMethod(string|array|null $method): string|array|null
    {
        if ($method === null) {
            return null;
        }

        // Single method string: one enum lookup, zero allocations
        if (is_string($method)) {
            return self::validMethodName($method);
        }

        // Array of methods: validate each element via the enum
        $out = [];
        /** @var string|mixed $m */
        foreach ($method as $m) {
            if (!is_string($m)) {
                throw new InvalidArgumentException('Invalid HTTP method array structure');
            }
            $out[] = self::validMethodName($m);
        }

        return $out;
    }

    /**
     * @throws InvalidArgumentException If the name is not a valid uppercase HTTP method.
     */
    private static function validMethodName(string $method): string
    {
        return (HttpMethod::tryFrom($method)
            ?? throw new InvalidArgumentException("Invalid HTTP method: $method (methods are case-sensitive)"))->value;
    }

    /**
     * Compiles the route path into a regular expression.
     *
     * Converts a user-defined route path into a regex pattern. If the route path
     * is already a custom regex, it wraps the path with PCRE delimiters. Otherwise,
     * it compiles the path to a fully anchored regex. Additionally, the method
     * validates that the resulting regex is properly formatted and can be compiled
     * by the PCRE engine. Throws an exception if the validation fails.
     *
     * @return string
     * @throws RoutePathCompilationException If the route path cannot be compiled
     * @throws RuntimeException
     */
    private function compileRegexp(): string
    {
        // Build the regex if it wasn't cached.
        // If the path is already a user-supplied regex, just wrap it with backticks as PCRE delimiters.
        // The D modifier makes "$" match only at the very end of the URI, not before a trailing "\n".
        if ($this->isCustomRegex) {
            $regex = '`' . $this->processedPath . '`D';
        } elseif ($this->isNamespaceCatchAll) {
            // Compile the namespace itself (it may hold params, e.g. "/org/[i:id]"), then
            // accept the namespace root or anything below it: "/ns", "/ns/", "/ns/a/b".
            // No end anchor after "/", but "/nsfoo" is still rejected.
            // For this route isDynamic reflects the namespace alone (the path is "*").
            // A trailing "/" of the namespace ("/api/", "/") is dropped first, as the suffix adds it back.
            $namespaceRegex = RouteRegexCompiler::compileRouteRegexp(rtrim($this->namespace, '/'), $this->isDynamic);
            // Replace the "$`D" end anchor added by compileRouteRegexp() with the root-or-below suffix.
            $regex = substr($namespaceRegex, 0, -3) . '(?:/|$)`D';
        } else {
            // Otherwise, compile a human-readable route (with parameters) into a fully anchored regex.
            // Example result: `^/users/(?P<id>\d+)$`D
            $regex = RouteRegexCompiler::compileRouteRegexp($this->processedPath, $this->isDynamic);
        }

        // Validate every kind of route the same way: an invalid regex (e.g. the custom "@/foo(")
        // must fail here with a clear compilation error, not later as a TypeError when preg_match()
        // fails on every dispatch.
        try {
            RouteRegexCompiler::validateRegularExpression($regex);
        } catch (RegularExpressionCompilationException $e) {
            throw RoutePathCompilationException::createFromRoute($this, $e);
        }

        return $regex;
    }
}
