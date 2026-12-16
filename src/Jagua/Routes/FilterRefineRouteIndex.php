<?php

declare(strict_types=1);

namespace Matecat\Jagua\Routes;

/**
 * Route index of the Route FRP Algorithm (Filter-and-Refine Principle).
 *
 * Filter: one preg_grep() over the full path of every route (of the prefix groups of the URI from the
 * second search on, see below), with a pattern that depends only on the number of URI segments. It
 * keeps every route whose path can match the URI, and may keep some that cannot.
 * Refine: RouteMatcher::match() tests each candidate ("===" for a static route, the
 * compiled regex for a dynamic one), so a route kept by mistake costs one test and nothing else.
 *
 * Prefix groups: from the second search on, preg_grep() reads only the paths whose literal prefix
 * (the leading whole literal segments: "api/v3/" for "/api/v3/projects/[i:id]") is a prefix of the
 * URI segments. The second search builds the groups, so a request that registers the routes and
 * dispatches once, as under PHP-FPM, does not pay for them.
 *
 * A route dropped by mistake would be a routing bug. So each pattern keeps a route whenever it
 * cannot compare the route with the URI one whole segment at a time.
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
 * The filter does not cover the middleware and the custom-regex routes: the index keeps them in two
 * lists of their own, and RouteMatcher::match() tests them on every dispatch.
 *
 * Every route, in any of the three sets, is keyed by its registration ordinal: RouteMatcher::match()
 * merges the candidates with the custom-regex routes and restores registration order with ksort().
 */
final class FilterRefineRouteIndex
{
    /** Longer URIs: the first MAX_DEPTH segments filter, the rest is left to the route regex. */
    private const int MAX_DEPTH = 12;

    /**
     * The key (the first MAX_DEPTH segments of the URI) is copied in front of every route path.
     * With a longer key the filter is skipped and every route goes to the refine step.
     */
    private const int MAX_KEY_BYTES = 1024;

    /**
     * The pieces of every pattern (x flag: spaces and "#" comments are not part of the pattern).
     * No backtick in here: it is the pattern delimiter.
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
     * The leading whole literal segments, at most MAX_DEPTH. The walk stops where the filter
     * pattern would be loose: at a segment that is not literal, or before a segment that takes the
     * "/" in front of it ("/ab/?cd" also matches "/abcd", "/ab/[:c]?d" also "/abd").
     */
    private const string LITERAL_PREFIX = '`\A(?:(?!(?&loose))/(?&literal)(?=/|\z)){0,' . self::MAX_DEPTH . '}+'
        . self::PIECES . '`x';

    /** @var array<int, string> namespace . path of each route in $filterable, same keys */
    private array $paths = [];

    /** @var array<int, Route> the routes the filter compares with the URI, by registration ordinal */
    private array $filterable = [];

    /** @var array<int, Route> the middleware ("*" or negated), by registration ordinal */
    private array $middleware = [];

    /** @var array<int, Route> the custom-regex routes that are not middleware, by registration ordinal */
    private array $regexRoutes = [];

    /** @var array<string, array<int, string>>|null the paths by literal prefix; null until the second search */
    private ?array $pathsByPrefix = null;

    /** Whether findPossibleRoutes() already read every path once. */
    private bool $searchedOnce = false;

    /** The registration ordinal of the next route; it keys $filterable, $middleware and $regexRoutes. */
    private int $nextOrdinal = 0;

    /** @var array<int, string> pattern by depth; MAX_DEPTH + 1 for a URI longer than MAX_DEPTH segments */
    private static array $patterns = [];

    public function addRoute(Route $route): void
    {
        $ordinal = $this->nextOrdinal++;

        // The routes the filter does not cover: the middleware (the path "*", global or inside a
        // namespace, and a negated route) and a custom regex. RouteMatcher::match() tests them on
        // every dispatch. A declared "/*" is a plain path: it matches only the URI "/*".
        if ($route->isMiddleware) {
            $this->middleware[$ordinal] = $route;

            return;
        }
        if ($route->isCustomRegex) {
            $this->regexRoutes[$ordinal] = $route;

            return;
        }

        $path = $route->namespace . $route->originalPath;
        $this->paths[$ordinal] = $path;
        $this->filterable[$ordinal] = $route;
        if ($this->pathsByPrefix !== null) {
            $this->group($ordinal, $path);
        }
    }

    /** Adds the path to the group of its literal prefix. */
    private function group(int $ordinal, string $path): void
    {
        $this->pathsByPrefix[self::literalPrefix($path)][$ordinal] = $path;
    }

    /**
     * The leading literal segments of a path, at most MAX_DEPTH, each followed by "/": "api/v3/"
     * for "/api/v3/projects/[i:id]", "" for "/[:lang]/home". A route can match a URI only if this
     * prefix is also a prefix of the URI segments. A "|" anywhere splits the whole route regex into
     * alternatives ("/a/x/b|c?" also matches "/"): such a path has no prefix.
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
     * The paths whose literal prefix is a prefix of the URI segments: only they can match. Groups
     * the paths by literal prefix on its first call, which is the second search.
     *
     * @param list<string> $segments The URI split on "/"; $segments[0] is "".
     * @param int          $depth    The number of URI segments to read, at most MAX_DEPTH.
     *
     * @return array<int, string> The paths keyed by registration ordinal, not in order.
     */
    private function pathsWithPrefixOf(array $segments, int $depth): array
    {
        if ($this->pathsByPrefix === null) {
            $this->pathsByPrefix = [];
            foreach ($this->paths as $ordinal => $path) {
                $this->group($ordinal, $path);
            }
        }

        $paths = $this->pathsByPrefix[''] ?? [];
        $prefix = '';
        for ($i = 1; $i <= $depth; $i++) {
            $prefix .= $segments[$i] . '/';
            if (isset($this->pathsByPrefix[$prefix])) {
                // The first group is shared, not copied.
                $paths = $paths === [] ? $this->pathsByPrefix[$prefix] : $paths + $this->pathsByPrefix[$prefix];
            }
        }

        return $paths;
    }

    /**
     * @return array<int, Route> The middleware: the path "*", global or inside a namespace, and the
     *                           negated routes, keyed by registration ordinal, in registration order.
     */
    public function getMiddleware(): array
    {
        return $this->middleware;
    }

    /**
     * @return array<int, Route> The custom-regex routes ("@...") that are not middleware, keyed by
     *                           registration ordinal, in registration order. A negated custom regex
     *                           ("!@...") is middleware.
     */
    public function getRegexRoutes(): array
    {
        return $this->regexRoutes;
    }

    /**
     * @return array<int, Route> The routes whose path can match the URI, in registration order. It
     *                           holds every route whose path matches; the middleware and the
     *                           custom-regex routes are not in it.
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
                return $this->filterable;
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
            return $this->filterable;
        }

        // The groups give the paths out of order; sorting the few hits is cheaper than the paths.
        ksort($hits);
        // Walks the hits only: array_intersect_key() would walk every filterable route.
        $candidates = [];
        foreach (array_keys($hits) as $ordinal) {
            $candidates[$ordinal] = $this->filterable[$ordinal];
        }

        return $candidates;
    }

    /**
     * The pattern for a URI of $depth segments; $longer: the URI goes on after them. The subject is
     * the key ("seg1/seg2/.../") followed by the route path.
     * PIECES comes last: placed first, its groups would take the numbers of the URI segments.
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
