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
 * Finds the routes of one Router::dispatch() call
 *
 * addRoute() puts a route in the route index. match() asks the index for the routes whose path can
 * match the URI, adds the catch-all routes, and keeps the routes whose path matches.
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
     * Filters and returns the routes that match a given URI. This method combines
     * the candidates of the route index and the catch-all routes, applying
     * regex matching to determine matches for the specified URI.
     *
     * @param string $uri The URI to be matched against the routes.
     * @param string $requestMethod
     * @param array<int, array<int|string, string|null>> $matchedParams Filled with route ordinal => captured
     *                                                                params for every route whose path AND
     *                                                                method both match this request.
     * @return Route[] An associative array of route objects that match the given URI
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function match(string $uri, string $requestMethod, array &$matchedParams): array
    {
        /**
         * Applies the path rule to a route once its path was tested against the incoming $uri,
         * for the index candidates and for the regex catch-all routes alike.
         *
         * Returns whether the route matches the PATH (whatever the method). Routes that match the
         * path with another method are kept: they feed the "405 Method Not Allowed" handling.
         * It also records the captured params for the routes whose path AND method both match,
         * so the dispatch loop knows which routes to run.
         *
         * @param array<int|string, string|null> $params
         */
        $acceptPathMatch = function (
            Route $route,
            int $ordinal,
            bool $matched,
            array $params
        ) use (
            $requestMethod,
            &$matchedParams
        ): bool {
            // If the regex match result equals the route's negation flag, the route should not match:
            // - When $matched is true and the route is negated (isNegated = true), reject it.
            // - When $matched is false and the route is not negated (isNegated = false), reject it.
            // Only the opposite combinations are considered a valid path match.
            if ($matched === $route->isNegated) {
                return false;
            }

            // If the method matches too, record params and mark this URI as matched for the route.
            // matchesMethod(...) returns true if $requestMethod is permitted by $route->method
            // (supports arrays of methods and special HEAD/GET handling). It is checked only
            // after the path matched, so the routes rejected by path skip this work.
            if (self::matchesMethod($requestMethod, $route->method)) {
                $matchedParams[$ordinal] = $params;
            }

            return true;
        };

        // Keep the index candidates whose PATH matches the incoming $uri.
        $pathFilter = function (Route $route, int $ordinal) use ($uri, $acceptPathMatch) {
            // If the route is NOT dynamic (i.e., it has no parameter placeholders like [id]),
            // we consider it a valid/eligible match immediately without compiling a regex.
            // Negated routes are never index candidates: the index stores them as catch-alls.
            if ($route->isDynamic) {
                // Test the route's compiled regex against the URI and capture params if it matches.
                // An optional group absent from the URI is captured as null, whatever its position.
                $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $params, PREG_UNMATCHED_AS_NULL);
            } else {
                $params = [];
                $matched = $route->namespace ?
                    $route->namespace . $route->originalPath === $uri :
                    $route->originalPath === $uri;
            }

            return $acceptPathMatch($route, $ordinal, $matched, $params);
        };

        // The index returns every route whose path can match the URI (and may return some that
        // cannot). Keep every candidate whose PATH matches. The method is checked only after the
        // path matched: a route that matches the path with another method is kept and leads to a 405.
        $pathMatches = array_filter($this->index->findPossibleRoutes($uri), $pathFilter, ARRAY_FILTER_USE_BOTH);

        // Fetch the routes the filter does not cover; they are tested on every dispatch.
        $catchAllRoutes = $this->index->getCatchAllRoute();
        // Filter the catch-all routes down to those that:
        // 1) allow the incoming HTTP method, and
        // 2) are marked as matched for this URI (recording no regex params for catch-alls).
        $catchAllRoutes = array_filter(
            $catchAllRoutes,
            function (Route $route, int $ordinal) use ($uri, $requestMethod, &$matchedParams, $acceptPathMatch) {
                if ($route->isCustomRegex || $route->isNamespaceCatchAll || $route->isNegated) {
                    // Test the route's compiled regex against the URI and capture params if it matches.
                    // Same path rule as the index candidates: a plain route needs a match, a negated
                    // ("!/path" or "!@regex") route needs a non-match.
                    $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $params, PREG_UNMATCHED_AS_NULL);

                    return $acceptPathMatch($route, $ordinal, $matched, $params);
                }

                // matchesMethod(...) returns true if $requestMethod is permitted by $route->method
                // (supports arrays of methods and special HEAD/GET handling).
                $methodMatches = self::matchesMethod($requestMethod, $route->method);
                if ($methodMatches) {
                    $matchedParams[$ordinal] = [];
                }
                return $methodMatches;
            },
            ARRAY_FILTER_USE_BOTH
        );

        // Jagua, like klein.php, dispatches matched routes in the order they were registered: a catch-all
        // registered first runs first. Both sets are keyed by the registration ordinal the index
        // gives every route, so the keys never collide and ksort() restores that order.
        if ($catchAllRoutes === []) {
            return $pathMatches;
        }
        if ($pathMatches === []) {
            return $catchAllRoutes;
        }

        $matched = $pathMatches + $catchAllRoutes;
        ksort($matched);

        return $matched;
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
     * @param mixed $routeMethod The HTTP method(s) defined by the route. Can be a string,
     *                            an array of strings, or null if the route does not restrict methods.
     *
     * @return bool Returns true if the method matches, false if the method does not match,
     *               or null if the route does not restrict methods.
     */
    private static function matchesMethod(string $requestMethod, mixed $routeMethod): bool
    {
        // Determine if the incoming HTTP method matches the method(s) defined by a route.
        // Returns:
        // - true  => method matches
        // - false => method does not match
        // - true => when the method is NULL, route did not specify any method (i.e., matches any method),
        //   treated as true

        // If the route defines multiple allowed methods (e.g., ['GET', 'POST'])
        if (is_array($routeMethod)) {
            foreach ($routeMethod as $candidate) {
                // Exact, case-sensitive match: "GET" matches "GET", never "get"
                if ($candidate === $requestMethod) {
                    return true;
                }
                // Special-case: HTTP/1.1 allows servers to treat HEAD like GET without a body.
                // Consider HEAD matching routes that declare HEAD or GET.
                if (
                    $requestMethod == HttpMethod::HEAD->name &&
                    ($candidate == HttpMethod::HEAD->name || $candidate == HttpMethod::GET->name)
                ) {
                    return true;
                }
            }
            // None of the declared methods matched
            return false;
        }

        // Route did not specify a method: indicate "no constraint"
        if ($routeMethod === null) {
            return true;
        }

        // Single method declared: exact, case-sensitive match
        if ($requestMethod == $routeMethod) {
            return true;
        }

        // Allow HEAD requests to match routes that declare HEAD or GET
        if (
            $requestMethod == HttpMethod::HEAD->name &&
            ($routeMethod == HttpMethod::HEAD->name || $routeMethod == HttpMethod::GET->name)
        ) {
            return true;
        }

        // No match
        return false;
    }
}
