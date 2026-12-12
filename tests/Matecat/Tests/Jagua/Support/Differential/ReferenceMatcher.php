<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Support\Differential;

use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Routes\Route;
use RuntimeException;

/**
 * The reference for the route index: it tests EVERY route against the URI, with no index, and
 * returns every route whose PATH matches, in registration order, with its captured params.
 *
 * It applies the path rule of Router::filterMatchingRoutes() to each route on its own:
 * - a static route matches when namespace . path === URI;
 * - a dynamic, custom-regex, negated or namespaced "*" route runs its compiled regex, and a
 *   negated route matches when the regex does NOT match;
 * - a plain "*" route matches every URI.
 *
 * Params are the named (string-keyed) captures, raw (not URL-decoded), exactly as Router records
 * them before dispatch() decodes them. The method is not checked: Router checks it after the path
 * with either index, so the path match is what they must agree on.
 *
 * This is the multi-match semantics of decision D6: a route index is correct when it returns
 * exactly these matches.
 */
final class ReferenceMatcher
{
    /**
     * @param list<Route> $routes the routes, in registration order
     */
    public function __construct(private readonly array $routes)
    {
    }

    /**
     * @return array<int, array<string, string>> route ordinal => named params, ordinals ascending
     *
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function match(string $uri): array
    {
        $matches = [];
        foreach ($this->routes as $ordinal => $route) {
            $params = self::pathMatch($route, $uri);
            if ($params !== null) {
                $matches[$ordinal] = $params;
            }
        }

        return $matches;
    }

    /**
     * The named params when the route's path matches the URI, or null when it does not.
     *
     * @return array<string, string>|null
     *
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public static function pathMatch(Route $route, string $uri): ?array
    {
        $special = $route->isCustomRegex || $route->isNegated || $route->isNamespaceCatchAll;

        if (!$special && $route->originalPath === Route::STAR_PATH) {
            // A plain "*" route: always a path match, no params. Router never runs its regex.
            return [];
        }

        if (!$special && !$route->isDynamic) {
            return $route->namespace . $route->originalPath === $uri ? [] : null;
        }

        $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $captures, PREG_UNMATCHED_AS_NULL);
        if ($matched === $route->isNegated) {
            return null;
        }

        return self::namedParams($captures);
    }

    /**
     * An optional group absent from the URI (null) gives no key.
     *
     * @param array<int|string, string|null> $captures
     *
     * @return array<string, string>
     */
    public static function namedParams(array $captures): array
    {
        $named = [];
        foreach ($captures as $key => $value) {
            if (is_string($key) && $value !== null) {
                $named[$key] = $value;
            }
        }

        return $named;
    }
}
