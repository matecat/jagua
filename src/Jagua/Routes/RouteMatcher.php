<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Routes;

use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\HttpMethod;
use RuntimeException;

/**
 * Finds the routes that match a URI, for Router::match() (which Router::dispatch() calls)
 *
 * addRoute() puts a route in the route index. match() keeps the middleware whose path and method match,
 * asks the index for the routes whose path can match the URI, adds the custom-regex routes, and keeps
 * the routes whose path matches.
 *
 * A RouteMatcher lives as long as its Router, and its index keeps state between searches.
 *
 * @internal Router uses it; it is not part of the public API
 */
final class RouteMatcher
{
    /**
     * @param FilterRefineRouteIndex $index The route index. Give each Router its own: two routers that
     *                                      share one also share their routes
     */
    public function __construct(private readonly FilterRefineRouteIndex $index)
    {
    }

    /**
     * Add a route to the index, after the routes already there
     *
     * @param Route $route
     *
     * @return void
     */
    public function addRoute(Route $route): void
    {
        $this->index->addRoute($route);
    }

    /**
     * Finds the routes that match a request
     *
     * The middleware comes back apart from the other routes, so Router::dispatch() can run it first.
     * A middleware is kept only when its path and method both match: it never feeds the 405 answer.
     * Another route is kept when its path matches, whatever the method: a route that matches the
     * path with another method leads to the 405 answer and its Allow header.
     *
     * @param string $uri           The path of the request
     * @param string $requestMethod The method of the request, compared as the server sent it
     *
     * @return MatchResult The middleware and the routes keyed by registration ordinal, in registration
     *                     order, and the params of every route whose path and method both match
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function match(string $uri, string $requestMethod): MatchResult
    {
        $params = [];

        $middleware = [];
        foreach ($this->index->getMiddleware() as $ordinal => $route) {
            if (!self::matchesMethod($requestMethod, $route->method)) {
                continue;
            }
            // A global "*" matches every path, with no params. A namespaced "*" and a negated route
            // ("!/path" or "!@regex") test their compiled regex.
            $captured = [];
            if (($route->isNegated || $route->isNamespaceCatchAll) && !self::pathMatches($route, $uri, $captured)) {
                continue;
            }
            $middleware[$ordinal] = $route;
            $params[$ordinal] = $captured;
        }

        // The index returns every route whose path can match the URI, and may return some that
        // cannot: the loop keeps those whose path matches.
        $routes = [];
        foreach ($this->index->findPossibleRoutes($uri) as $ordinal => $route) {
            $captured = [];
            $matched = $route->isDynamic
                // An optional group absent from the URI is captured as null, whatever its position.
                ? self::pathMatches($route, $uri, $captured)
                // A static path matches when it equals the URI, namespace included: no regex is compiled.
                : $route->namespace . $route->originalPath === $uri;
            if ($matched) {
                self::keep($route, $ordinal, $captured, $requestMethod, $routes, $params);
            }
        }

        // The custom-regex routes are tested on every dispatch.
        $candidateMatched = $routes !== [];
        $regexMatched = false;
        foreach ($this->index->getRegexRoutes() as $ordinal => $route) {
            $captured = [];
            if (self::pathMatches($route, $uri, $captured)) {
                $regexMatched = true;
                self::keep($route, $ordinal, $captured, $requestMethod, $routes, $params);
            }
        }
        if ($candidateMatched && $regexMatched) {
            // Both sets are keyed by the registration ordinal the index gives every route, so the keys
            // never collide and ksort() restores the registration order. It sorts the matches only.
            ksort($routes);
        }

        return new MatchResult($middleware, $routes, $params);
    }

    /**
     * Keeps a route whose path matches, and its params when the method matches too. The method is
     * checked only after the path matched, so the routes rejected by path skip it.
     *
     * @param array<int|string, string|null>             $captured
     * @param array<int, Route>                          $routes
     * @param array<int, array<int|string, string|null>> $params
     */
    private static function keep(
        Route $route,
        int $ordinal,
        array $captured,
        string $requestMethod,
        array &$routes,
        array &$params
    ): void {
        $routes[$ordinal] = $route;
        if (self::matchesMethod($requestMethod, $route->method)) {
            $params[$ordinal] = $captured;
        }
    }

    /**
     * Tests the compiled regex of a route against the URI. A negated route ("!/path" or "!@regex")
     * matches when its regex does not.
     *
     * @param array<int|string, string|null>     $captured Filled with the params the regex captured
     * @param-out array<int|string, string|null> $captured
     *
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    private static function pathMatches(Route $route, string $uri, array &$captured): bool
    {
        return (bool)preg_match($route->getCompiledRegex(), $uri, $captured, PREG_UNMATCHED_AS_NULL)
            !== $route->isNegated;
    }

    /**
     * Determines if the incoming HTTP method matches the method(s) defined by a route.
     *
     * This method checks if the HTTP request method corresponds to the allowed method(s)
     * for the given route. The comparison is exact and case-sensitive (RFC 9110, section 9.1):
     * Route accepts only uppercase method names, and the request method is compared as the server
     * sent it, so a request method "get" matches no route. It handles multiple allowed methods,
     * and treats a HEAD request as matching routes that declare either HEAD or GET.
     *
     * @param string $requestMethod The HTTP method of the incoming request.
     * @param string|string[]|null $routeMethod The HTTP method(s) defined by the route: a string,
     *                                         an array of strings, or null if the route does not
     *                                         restrict methods.
     *
     * @return bool true if the route accepts the method (a null route method accepts every method),
     *              false otherwise.
     */
    private static function matchesMethod(string $requestMethod, string|array|null $routeMethod): bool
    {
        // A route with no method accepts every method
        if ($routeMethod === null) {
            return true;
        }

        $accepted = (array)$routeMethod;

        // Exact, case-sensitive match: "GET" matches "GET", never "get". HTTP/1.1 lets a server answer
        // HEAD like GET without a body, so a HEAD request also matches a route that declares GET.
        return in_array($requestMethod, $accepted, true)
            || ($requestMethod === HttpMethod::HEAD->name && in_array(HttpMethod::GET->name, $accepted, true));
    }
}
