<?php

declare(strict_types=1);

namespace Matecat\Jagua\Routes;

use Closure;
use Matecat\Jagua\Exceptions\InvalidRouteOrdinalException;

/**
 * Finds the routes that can match a request URI, for RouteMatcher. This is the Route FRP Algorithm
 * (Filter-and-Refine Principle), in two steps:
 * - Filter (this class): one preg_grep() over the route paths keeps every route whose path can match
 *   the URI. It may also keep a few that cannot, but it never drops one that can.
 * - Refine (RouteMatcher::match()): tests each kept route for real, with "===" for a static path and
 *   the compiled route regex for a dynamic one. A route kept by mistake costs one test, nothing else.
 *
 * Ordinal: the position of a route in registration order (0 for the first route registered, 1 for the
 * second, and so on). Every route is stored under its ordinal, so RouteMatcher::match() can merge
 * routes that come from different lists and sort them back into registration order with ksort().
 *
 * The index keeps the routes in three lists, all keyed by ordinal:
 * - $filterable: the routes the filter checks, that is every route except the two kinds below;
 * - $middleware: the routes with the path "*" (global or inside a namespace) and the negated routes;
 * - $regexRoutes: the custom-regex routes ("@...") that are not middleware.
 * The filter skips the last two lists: RouteMatcher::match() tests them on every request.
 *
 * Prefix groups: the literal prefix of a path is its leading segments that hold only plain text
 * ("api/v3/" for "/api/v3/projects/[i:id]"). A route can match a URI only if the URI starts with the
 * same segments. So the paths are grouped by literal prefix, and a search reads only the groups that
 * fit the URI instead of every path. The first search reads every path and the second one builds the
 * groups: a request that registers the routes and dispatches once, as under PHP-FPM, never pays for
 * them. exportCache() also builds them, and an index loaded with importCache() has them from the start.
 *
 * The filter pattern depends only on the number of URI segments. It compares the route path with the
 * URI one whole segment at a time. Wherever it cannot compare a segment that way (an optional part, a
 * regex char, and so on), it keeps the route: dropping a route by mistake would be a routing bug.
 *
 * Example: the pattern for a URI of two segments, such as "/a/7", with the named subpatterns of
 * PIECES written out. The subject is the key "a/7/" followed by the route path: "a/7//a/[i:id]".
 * Each step compares one route segment with the URI segment (\g{1}, \g{2}) or with a plain token.
 * Where a segment cannot be compared that way, "loose" (the second branch of each step) keeps the
 * route. The last two branches keep a route with no leading "/" and a route with a "|".
 *
 *     `^
 *     ([^/]*+)/
 *     ([^/]*+)/
 *     (?:
 *       (?:
 *         /(?>(?:\g{1}|\[[ahis]?(?::[A-Za-z_][A-Za-z0-9_]{0,31})?\])(?=/|\z))
 *         (?:
 *           /(?>(?:\g{2}|\[[ahis]?(?::[A-Za-z_][A-Za-z0-9_]{0,31})?\])(?=/|\z))
 *           \z
 *         | /(?:(?!(?:[^/\[\]?\\.+*^$(){}|\x60]*+|\[[ahis]?(?::[A-Za-z_][A-Za-z0-9_]{0,31})?\])(?=/|\z))
 *             |[^/]*+/(?:[?*+{]|\[[^\]]*+\]\?))
 *         )
 *       | /(?:(?!(?:[^/\[\]?\\.+*^$(){}|\x60]*+|\[[ahis]?(?::[A-Za-z_][A-Za-z0-9_]{0,31})?\])(?=/|\z))
 *           |[^/]*+/(?:[?*+{]|\[[^\]]*+\]\?))
 *       )
 *     | (?!/)
 *     | [^|]*+\|
 *     )`x
 *
 * It keeps "/a/[i:id]", "/a/7", "/[:x]/[i:n]" and "/a/*b?"; it drops "/a/b", "/x/[i:id]" and "/a".
 *
 * PIECES mirrors the route syntax of RouteRegexCompiler: the match types that never accept "/" and the
 * special chars. A change to that syntax must change PIECES too; FilterRefineRouteIndexTest and
 * DifferentialMatcherTest compare the filter with the compiled route regex.
 *
 * Route cache: exportCache() returns the state a cache file stores: the filterable paths, their prefix
 * groups and the next ordinal. importCache() loads that state into a new index, together with a closure
 * that creates the Route object of a cached path. The index creates ("builds") a cached route only when
 * a search first returns it, and keeps it: a request pays only for the routes it uses.
 * Middleware and custom-regex routes are not in the cache: the caller registers them again with
 * addRoute($route, $ordinal). So does a route the cache cannot build, such as a route with a closure
 * handler: its path is in the cache, and the live route goes back to that path's ordinal.
 *
 * @phpstan-type CacheState array{paths: array<int, string>, byPrefix: array<string, array<int, string>>, next: int}
 */
final class FilterRefineRouteIndex
{
    /**
     * The version of the state exportCache() returns. The cache file stores it, and a cache of another
     * version is not loaded. Bump it when that state changes shape, or when the regexes that build the
     * prefix groups change: FilterRefineRouteIndexTest pins the md5 of those regexes to catch it.
     */
    public const int CACHE_FORMAT = 1;

    /** Only the first MAX_DEPTH segments of a URI go through the filter; the route regex checks the rest. */
    private const int MAX_DEPTH = 12;

    /**
     * The filter copies the first MAX_DEPTH segments of the URI (the "key") in front of every route path.
     * When the key is longer than this, the filter is skipped and every route goes to the refine step.
     */
    private const int MAX_KEY_BYTES = 1024;

    /**
     * The named subpatterns that every filter pattern shares. The x flag is on: spaces and "#" comments
     * are not part of the pattern. No backtick in here: it is the pattern delimiter.
     */
    private const string PIECES = <<<'REGEX'
        (?(DEFINE)
          # A plain "[type:name]" segment: a type that never accepts "/", a name PCRE accepts.
          (?<token> \[[ahis]?(?::[A-Za-z_][A-Za-z0-9_]{0,31})?\] )
          # The text of a segment with no special char of the route syntax.
          (?<literal> [^/\[\]?\\.+*^$(){}|\x60]*+ )
          # A whole segment: a literal or a plain token.
          (?<plain> (?:(?&literal)|(?&token))(?=/|\z) )
          # The walk cannot go on one whole segment at a time: this segment is not plain, or the next
          # one starts with an optional part or a quantifier that takes the "/" before it ("/ab/?cd").
          # The type of an optional part may hold "/" ("[a/b:n]?"), as RouteRegexCompiler accepts it.
          (?<loose> /(?:(?!(?&plain))|[^/]*+/(?:[?*+{]|\[[^\]]*+\]\?)) )
        )
        REGEX;

    /**
     * Matches the literal prefix of a path: its leading segments that hold only plain text, at most
     * MAX_DEPTH. It stops at the first segment with a parameter or a special char. It also stops before
     * a plain segment when the next segment can drop the "/" between them: "/ab/?cd" also matches
     * "/abcd" and "/ab/[:c]?d" also matches "/abd", so "ab/" is not a safe prefix there.
     */
    private const string LITERAL_PREFIX = '`\A(?:(?!(?&loose))/(?&literal)(?=/|\z)){0,' . self::MAX_DEPTH . '}+'
        . self::PIECES . '`x';

    /**
     * @var array<int, string> the full path (namespace . path) of each filterable route, by ordinal.
     *                         After importCache() it also holds the cached paths not built yet.
     */
    private array $paths = [];

    /**
     * @var array<int, Route> the Route object of each filterable route, by ordinal. After importCache()
     *                        a route is here only once it is built, or once the caller adds it again.
     */
    private array $filterable = [];

    /** @var array<int, Route> the middleware: path "*" (global or in a namespace) or negated, by ordinal */
    private array $middleware = [];

    /** @var array<int, Route> the custom-regex routes ("@...") that are not middleware, by ordinal */
    private array $regexRoutes = [];

    /**
     * @var array<string, array<int, string>>|null the paths grouped by literal prefix, then by ordinal;
     *                                              null until the second search, exportCache() or
     *                                              importCache() builds the groups
     */
    private ?array $pathsByPrefix = null;

    /** Whether a search already ran: from the second search on, the searches read the prefix groups. */
    private bool $searchedOnce = false;

    /** The ordinal the next registered route gets: every ordinal below it is in use. */
    private int $nextOrdinal = 0;

    /**
     * @var (Closure(int): Route)|null creates the Route object of a cached path, given its ordinal; null
     *                                 when no cache was imported
     */
    private ?Closure $build = null;

    /**
     * Whether $filterable holds a Route for every path, sorted by ordinal. If so, allFilterable() returns
     * $filterable as it is. importCache() and a route added at a given ordinal set it to false.
     */
    private bool $filterableComplete = true;

    /**
     * @var array<int, string> the filter pattern by number of URI segments; the key MAX_DEPTH + 1 holds
     *                         the pattern for a URI with more than MAX_DEPTH segments
     */
    private static array $patterns = [];

    /**
     * Whether the index is still new: no route was added and no cache was imported. Importing the cache
     * of a route file with no routes counts as an import.
     */
    public function isEmpty(): bool
    {
        return $this->nextOrdinal === 0 && $this->build === null;
    }

    /**
     * Adds a route.
     *
     * Without $ordinal, the route gets the next ordinal: this is normal registration.
     *
     * With $ordinal, the route goes back to the ordinal it had when the cache was written; the caller
     * does this after importCache(). The ordinal must be lower than the next ordinal, and no Route object
     * may be stored there yet. Then:
     * - if the cache has no path at that ordinal (the route was a middleware or a custom regex), the
     *   route is added there;
     * - if the cache has a path there that was never built (the cache cannot build the route, for
     *   example because its handler is a closure), only a plain route with exactly that full path is
     *   accepted.
     *
     * @param int|null $ordinal The ordinal the route had when the cache was written; null for the next one
     *
     * @return int The ordinal the route got
     * @throws InvalidRouteOrdinalException If the ordinal is out of range, already holds a Route object, or
     *                                      holds a cached path that is not the path of the route
     */
    public function addRoute(Route $route, ?int $ordinal = null): int
    {
        if ($ordinal === null) {
            $ordinal = $this->nextOrdinal++;
        } else {
            if ($ordinal < 0 || $ordinal >= $this->nextOrdinal || $this->holds($ordinal)) {
                throw new InvalidRouteOrdinalException(
                    'Cannot add a route at ordinal ' . $ordinal . ': it is out of range or already holds a route'
                );
            }
            if (isset($this->paths[$ordinal])) {
                $this->takeImportedPath($route, $ordinal);

                return $ordinal;
            }
            // The route may land before routes already in $filterable: allFilterable() must sort again.
            $this->filterableComplete = false;
        }

        // The routes the filter does not cover: the middleware (the path "*", global or inside a
        // namespace, and a negated route) and a custom regex. RouteMatcher::match() tests them on
        // every dispatch. A declared "/*" is a plain path: it matches only the URI "/*".
        if ($route->isMiddleware) {
            self::place($this->middleware, $ordinal, $route);

            return $ordinal;
        }
        if ($route->isCustomRegex) {
            self::place($this->regexRoutes, $ordinal, $route);

            return $ordinal;
        }

        $path = $route->namespace . $route->originalPath;
        $this->paths[$ordinal] = $path;
        $this->filterable[$ordinal] = $route;
        if ($this->pathsByPrefix !== null) {
            $this->group($ordinal, $path);
        }

        return $ordinal;
    }

    /**
     * Stores a route in $set at its ordinal and keeps $set sorted by ordinal. It sorts only when the route
     * lands before the last one, which only a route added at a given ordinal can do.
     *
     * @param array<int, Route> $set
     */
    private static function place(array &$set, int $ordinal, Route $route): void
    {
        $sort = $set !== [] && $ordinal < array_key_last($set);
        $set[$ordinal] = $route;
        if ($sort) {
            ksort($set);
        }
    }

    /**
     * Whether a Route object is stored at the ordinal, in any of the three lists. A cached path that was
     * never built does not count: a live route can still go there.
     */
    private function holds(int $ordinal): bool
    {
        return isset($this->filterable[$ordinal]) || isset($this->middleware[$ordinal])
            || isset($this->regexRoutes[$ordinal]);
    }

    /**
     * Stores the live route of a cached path that was never built: a route the cache cannot build, such
     * as a route with a closure handler. The route must be a plain route (not a middleware, not a custom
     * regex) with exactly the cached full path. $paths and the prefix groups already hold that path, so
     * they do not change.
     *
     * @throws InvalidRouteOrdinalException If the route is not a plain route with the cached path
     */
    private function takeImportedPath(Route $route, int $ordinal): void
    {
        $path = $this->paths[$ordinal];
        if ($route->isMiddleware || $route->isCustomRegex || $route->namespace . $route->originalPath !== $path) {
            throw new InvalidRouteOrdinalException(
                'Cannot add a route at ordinal ' . $ordinal . ': the cache has the path "' . $path
                . '" there, and only a plain route with that path can take it'
            );
        }
        $this->filterable[$ordinal] = $route;
    }

    /**
     * Returns the state a route cache file stores: the full path of each filterable route, the same
     * paths grouped by literal prefix, and the next ordinal. Middleware and custom-regex routes are not in
     * it. Builds the prefix groups first if no search did.
     *
     * @return CacheState
     */
    public function exportCache(): array
    {
        return ['paths' => $this->paths, 'byPrefix' => $this->groups(), 'next' => $this->nextOrdinal];
    }

    /**
     * Loads a state returned by exportCache() into a new, empty index.
     *
     * No Route object is created here. When a search first returns a cached path, the index calls $build
     * with its ordinal to create the Route, and keeps it. The searches use the cached prefix groups at once.
     *
     * The index keeps $build as long as it lives, with all it captures: $build must not hold the object that
     * owns the index, or the two make a reference cycle. If $build throws, the exception leaves the method that
     * called it (findPossibleRoutes(), routeAt() or allRoutes()); the routes created before it stay.
     *
     * @param CacheState $state
     * @param Closure(int): Route $build Creates the Route of the cached path at the given ordinal
     *
     * @throws InvalidRouteOrdinalException If the index is not empty: a route was added or a cache was
     *                                      imported, and the two sets of ordinals would mix
     */
    public function importCache(array $state, Closure $build): void
    {
        if (!$this->isEmpty()) {
            throw new InvalidRouteOrdinalException('A route cache is imported only into an empty route index');
        }
        $this->paths = $state['paths'];
        $this->pathsByPrefix = $state['byPrefix'];
        $this->nextOrdinal = $state['next'];
        $this->searchedOnce = true;
        $this->build = $build;
        $this->filterableComplete = false;
    }

    /**
     * Returns the route at an ordinal, from any of the three lists. A cached path not built yet is built
     * now.
     *
     * @throws InvalidRouteOrdinalException If nothing is stored at the ordinal
     */
    public function routeAt(int $ordinal): Route
    {
        return $this->filterable[$ordinal]
            ?? $this->middleware[$ordinal]
            ?? $this->regexRoutes[$ordinal]
            ?? $this->buildFilterable($ordinal);
    }

    /**
     * Returns every route of the three lists. Builds every cached path not built yet.
     *
     * @return array<int, Route> keyed by ordinal, sorted by ordinal
     */
    public function allRoutes(): array
    {
        $all = $this->middleware + $this->regexRoutes + $this->allFilterable();
        ksort($all);

        return $all;
    }

    /**
     * Creates the Route of the cached path at an ordinal through $build, and keeps it in $filterable.
     *
     * @throws InvalidRouteOrdinalException If no cached path is at the ordinal
     */
    private function buildFilterable(int $ordinal): Route
    {
        if ($this->build === null || !isset($this->paths[$ordinal])) {
            throw new InvalidRouteOrdinalException('No route at ordinal ' . $ordinal . ' in the route index');
        }

        return $this->filterable[$ordinal] = ($this->build)($ordinal);
    }

    /**
     * Returns every filterable route, sorted by ordinal. After importCache() or a route added at a given
     * ordinal, the first call builds the cached paths not built yet and sorts; later calls return
     * $filterable as it is.
     *
     * @return array<int, Route> keyed by ordinal
     */
    private function allFilterable(): array
    {
        if (!$this->filterableComplete) {
            foreach (array_keys($this->paths) as $ordinal) {
                if (!isset($this->filterable[$ordinal])) {
                    $this->buildFilterable($ordinal);
                }
            }
            ksort($this->filterable);
            $this->filterableComplete = true;
        }

        return $this->filterable;
    }

    /**
     * Returns the paths grouped by literal prefix, and groups them on the first call.
     *
     * @return array<string, array<int, string>>
     */
    private function groups(): array
    {
        if ($this->pathsByPrefix === null) {
            $this->pathsByPrefix = [];
            foreach ($this->paths as $ordinal => $path) {
                $this->group($ordinal, $path);
            }
        }

        return $this->pathsByPrefix;
    }

    /** Adds the path to the group of its literal prefix. */
    private function group(int $ordinal, string $path): void
    {
        $this->pathsByPrefix[self::literalPrefix($path)][$ordinal] = $path;
    }

    /**
     * Returns the literal prefix of a path: its leading plain-text segments, at most MAX_DEPTH, each
     * followed by "/". "api/v3/" for "/api/v3/projects/[i:id]", "" for "/[:lang]/home". A route can match
     * a URI only if the URI segments start with this prefix. A path with a "|" anywhere has no prefix: the
     * "|" splits the whole route regex into alternatives, so "/a/x/b|c?" also matches "/".
     */
    private static function literalPrefix(string $path): string
    {
        if (str_contains($path, '|')) {
            return '';
        }

        // "/api/v3" gives "api/v3/". On a PCRE error the path goes to "", which every URI reads.
        if (preg_match(self::LITERAL_PREFIX, $path, $m) !== 1 || $m[0] === '') {
            return '';
        }

        return substr($m[0], 1) . '/';
    }

    /**
     * Returns the paths whose literal prefix the URI segments start with: only they can match the URI.
     * Groups the paths first if no search, exportCache() or importCache() did.
     *
     * @param list<string> $segments The URI split on "/"; $segments[0] is "".
     * @param int          $depth    The number of URI segments to read, at most MAX_DEPTH.
     *
     * @return array<int, string> The paths keyed by ordinal, not sorted.
     */
    private function pathsWithPrefixOf(array $segments, int $depth): array
    {
        $groups = $this->pathsByPrefix ?? $this->groups();
        $paths = $groups[''] ?? [];
        $prefix = '';
        for ($i = 1; $i <= $depth; $i++) {
            $prefix .= $segments[$i] . '/';
            if (isset($groups[$prefix])) {
                // The first group is shared, not copied.
                $paths = $paths === [] ? $groups[$prefix] : $paths + $groups[$prefix];
            }
        }

        return $paths;
    }

    /**
     * @return array<int, Route> The middleware: the routes with the path "*" (global or inside a
     *                           namespace) and the negated routes, keyed by ordinal, sorted by ordinal.
     */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    /**
     * @return array<int, Route> The custom-regex routes ("@...") that are not middleware, keyed by
     *                           ordinal, sorted by ordinal. A negated custom regex ("!@...") is
     *                           middleware.
     */
    public function getRegexRoutes(): array
    {
        return $this->regexRoutes;
    }

    /**
     * The filter step: returns the filterable routes whose path can match the URI.
     *
     * It returns every route whose path matches the URI, and maybe a few that do not: RouteMatcher tests
     * them. It never returns the middleware or the custom-regex routes. When the URI is too long for the
     * filter (see MAX_KEY_BYTES) or the regex engine hits a limit, it returns every filterable route.
     * A cached path it returns is built first.
     *
     * @return array<int, Route> keyed by ordinal, sorted by ordinal
     */
    public function findPossibleRoutes(string $uri): array
    {
        if ($this->paths === []) {
            return [];
        }

        if (!str_starts_with($uri, '/')) {
            // Not a real request path. A chain of plain segments needs its leading "/": drop those routes.
            $hits = preg_grep('`^(?:/(?&plain))++\z' . self::PIECES . '`x', $this->paths, PREG_GREP_INVERT);
        } else {
            $segments = explode('/', $uri, self::MAX_DEPTH + 2);
            $depth = min(count($segments) - 1, self::MAX_DEPTH);
            $longer = isset($segments[$depth + 1]);
            $key = implode('/', array_slice($segments, 1, $depth)) . '/';
            if (strlen($key) > self::MAX_KEY_BYTES) {
                return $this->allFilterable();
            }

            if ($this->searchedOnce) {
                $paths = $this->pathsWithPrefixOf($segments, $depth);
                if ($paths === []) {
                    return [];
                }
            } else {
                $this->searchedOnce = true;
                $paths = $this->paths;
            }

            $pattern = self::$patterns[$depth + (int)$longer] ??= self::pattern($depth, $longer);
            $hits = preg_grep($pattern, substr_replace($paths, $key, 0, 0));
        }

        // preg_grep() stops at the first subject that hits a PCRE limit and returns what it has so far.
        if ($hits === false || preg_last_error() !== PREG_NO_ERROR) {
            return $this->allFilterable();
        }

        // The groups give the paths out of order; sorting the few hits is cheaper than the paths.
        ksort($hits);
        // Walks the hits only: array_intersect_key() would walk every filterable route.
        $candidates = [];
        foreach (array_keys($hits) as $ordinal) {
            $candidates[$ordinal] = $this->filterable[$ordinal] ?? $this->buildFilterable($ordinal);
        }

        return $candidates;
    }

    /**
     * Returns the filter pattern for a URI of $depth segments. $longer: the URI has more segments after
     * these (it has more than MAX_DEPTH). The pattern runs on the key ("seg1/seg2/.../") followed by the
     * route path. PIECES comes last: placed first, its groups would take the numbers \g{1}, \g{2}, ...
     * that refer to the URI segments.
     */
    private static function pattern(int $depth, bool $longer): string
    {
        $key = '';
        $walk = $longer ? '(?=/)' : '\z';
        for ($i = $depth; $i >= 1; $i--) {
            $key = '([^/]*+)/' . $key;
            // Atomic: when the URI segment is the token text itself, both branches end at the same "/",
            // so trying the other one again can only repeat the same walk (2^depth on a hostile URI).
            $walk = '(?: /(?>(?:\g{' . $i . '}|(?&token))(?=/|\z)) ' . $walk . ' | (?&loose) )';
        }

        // The last two: a route with no leading "/", and a "|" that can split the whole route regex.
        return '`^' . $key . ' (?: ' . $walk . ' | (?!/) | [^|]*+\| ) ' . self::PIECES . '`x';
    }
}
