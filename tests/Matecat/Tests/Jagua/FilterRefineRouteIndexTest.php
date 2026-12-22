<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Closure;
use InvalidArgumentException;
use JsonException;
use Matecat\Jagua\Exceptions\InvalidRouteOrdinalException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Tests\Support\Differential\ReferenceMatcher;
use Matecat\Jagua\Tests\Support\MateCatRouteTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use RuntimeException;
use Throwable;

/**
 * The filter step of the Route FRP Algorithm. The candidates it returns go to the refine step of
 * RouteMatcher::match(), so a test here checks which routes are kept, never a dispatch.
 */
final class FilterRefineRouteIndexTest extends TestCase
{
    /**
     * @throws InvalidArgumentException
     */
    public function testTheRoutesTheFilterDoesNotCover(): void
    {
        $index = new FilterRefineRouteIndex();
        $router = new Router(routeIndex: $index);
        foreach (['*', '/*', '@^/re/\d+$', '!/login', '/plain'] as $path) {
            $router->respond(null, $path, static fn() => null);
        }
        $router->with('/ns', static function (Router $k): void {
            $k->respond(null, '*', static fn() => null);
            $k->respond(null, '/in', static fn() => null);
        });

        // Middleware: a "*" path, global or inside a namespace, and a negated route. A declared "/*" is
        // a plain path, filtered like "/plain"
        $middleware = $index->getMiddleware();
        $this->assertSame(['*', '!/login', '/ns*'], self::fullPaths($middleware));
        $this->assertSame([0, 3, 5], array_keys($middleware));
        // A custom regex is not middleware, and the filter cannot read it
        $regexRoutes = $index->getRegexRoutes();
        $this->assertSame(['@^/re/\d+$'], self::fullPaths($regexRoutes));
        // One registration ordinal keys every set: "/*" is 1, "/plain" is 4, "/ns/in" is 6.
        $this->assertSame([2], array_keys($regexRoutes));
        // The filter cannot read "/*" segment by segment, so it keeps it for the refine step
        $candidates = self::search($index, '/ns/in');
        $this->assertSame(['/*', '/ns/in'], self::fullPaths($candidates));
        $this->assertSame([1, 6], array_keys($candidates));
    }

    public function testAnEmptyIndexHasNoCandidates(): void
    {
        $index = new FilterRefineRouteIndex();

        $this->assertSame([], self::search($index, '/x'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testTheCandidatesComeInRegistrationOrder(): void
    {
        $index = self::index(['/a/b', '/a/[i:id]', '/x/y', '/a/[*:rest]']);

        $this->assertSame(['/a/b', '/a/[i:id]', '/a/[*:rest]'], self::fullPaths(self::search($index, '/a/b')));
        $this->assertSame([], self::search($index, '/nope'));
    }

    /**
     * The candidates come from the group of each literal prefix of the URI ("", "a/", "a/x/"); they
     * still come in registration order.
     *
     * @throws InvalidArgumentException
     */
    public function testTheCandidatesOfSeveralPrefixesComeInRegistrationOrder(): void
    {
        $index = self::index(['/[:l]/x', '/a/[:y]', '/a/x', '/b/x', '/[:z]/[:w]']);

        $this->assertSame(['/[:l]/x', '/a/[:y]', '/a/x', '/[:z]/[:w]'], self::candidatePaths($index, '/a/x'));
        $this->assertSame([0, 1, 2, 4], array_keys(self::search($index, '/a/x')));
    }

    /**
     * A route added between the first and the second search is grouped with the others; a route
     * added after the paths are grouped goes to its group.
     *
     * @throws InvalidArgumentException
     */
    #[DataProvider('searchesBeforeTheNewRoutes')]
    public function testARouteAddedAfterTheSearchesIsACandidate(int $searches): void
    {
        $index = new FilterRefineRouteIndex();
        $router = new Router(routeIndex: $index);
        $router->respond(null, '/a/[:x]', static fn() => null);
        for ($i = 0; $i < $searches; $i++) {
            $index->findPossibleRoutes('/a/x');
        }
        $router->respond(null, '/a/x', static fn() => null);
        $router->respond(null, '/b/x', static fn() => null);

        $this->assertSame(['/a/[:x]', '/a/x'], self::candidatePaths($index, '/a/x'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function searchesBeforeTheNewRoutes(): array
    {
        return ['one search, not grouped' => [1], 'two searches, grouped' => [2]];
    }

    /**
     * The filter compares bytes: a UTF-8 char never holds the byte of "/" or of a special char.
     *
     * @throws InvalidArgumentException
     */
    public function testUnicodeSegmentsAreCompared(): void
    {
        $index = self::index(['/café/[:x]', '/日本/[:city]', '/[:l]/東京', '/日本語/[:city]']);

        $this->assertSame(['/日本/[:city]', '/[:l]/東京'], self::candidatePaths($index, '/日本/東京'));
        $this->assertSame(['/café/[:x]'], self::candidatePaths($index, '/café/menu'));
        $this->assertSame([], self::candidatePaths($index, '/cafe/menu'));
    }

    /**
     * The route matches the raw REQUEST_URI path: a literal UTF-8 segment needs a UTF-8 URI, while a
     * param takes a percent-encoded segment and gets it decoded.
     *
     * @throws Throwable
     */
    public function testUnicodeRoutesDispatch(): void
    {
        $dispatch = static function (string $uri): string {
            $router = new Router();
            $router->respond('GET', '/café/[:x]', static fn($request) => 'café:' . $request->param('x'));
            $router->respond('GET', '/città/[:name]', static fn($request) => 'città:' . $request->param('name'));
            $router->onHttpError(static fn(int $code, Router $k) => $k->response()->body((string)$code));

            $request = new Request([], [], [], ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET']);
            $router->dispatch($request, capture: Router::DISPATCH_CAPTURE_AND_RETURN);
            $body = $router->response()->body();

            return is_string($body) ? $body : '';
        };

        $this->assertSame('café:menù', $dispatch('/café/menù'));
        $this->assertSame('città:東京', $dispatch('/città/%E6%9D%B1%E4%BA%AC'));
        $this->assertSame('404', $dispatch('/caf%C3%A9/menu'));
    }

    /**
     * Each pair is a route that matches the URI although the filter cannot compare them one whole
     * segment at a time. Without the matching rule of the pattern, the route would be lost.
     *
     * @return array<string, array{string, string}>
     */
    public static function guardWitnesses(): array
    {
        $pairs = [
            // "|" can split the whole route regex.
            ['/a/x/b|c?', '/'],
            // No leading "/".
            ['[*:r]', '/'],
            ['.b?', '/'],
            // A segment that is not plain.
            ['/a/[*:r]', '/a/a'],
            ['/a/[**:r]', '/a/a'],
            ['/[i:id]?[*:r]', '/'],
            ['/a(/b)?', '/a'],
            ['/a/.b?', '/a/a'],
            ['/a/[:x].[:y]?', '/a/a'],
            ['/a/b?', '/a/'],
            ['/a.b/c?', '/a/b/'],
            ['/(a/b)?/c', '//c'],
            ['/a/[i:x]-?[i:y]?-[:z]', '/a/7--z'],
            ['/a/[\d{2}:y]', '/a/42'],
            // The next segment starts with "?".
            ['/a//?b', '/a/b'],
            ['/a/b/?', '/a/b'],
            ['/a/?/?b', '/ab'],
            ['/ab/?cd', '/abcd'],
            ['/x/a/?/?b', '/x/ab'],
            ['/[:x]/?y', '/x.y'],
            // The next segment starts with "*" or "{".
            ['/a/*b?', '/a'],
            ['/a/{0}b?', '/a'],
            ['/a/{0,1}b?', '/a'],
            // The next segment starts with an optional token.
            ['/a/[i:x]?', '/a'],
            ['/a/b/[:x]?-c', '/a/b-c'],
            // The type of the optional token holds a "/".
            ['/a/[a/b:n]?', '/a'],
            ['/a/[.+/.+:n]?', '/a'],
            // A "[*:]" or "[**:]" param can be empty or hold a "/".
            ['/a/[*:r]', '/a//'],
            ['/a/[**:r]', '/a//'],
        ];

        $cases = [];
        foreach ($pairs as [$path, $uri]) {
            $cases["$path on $uri"] = [$path, $uri];
        }

        return $cases;
    }

    /**
     * @throws InvalidArgumentException
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    #[DataProvider('guardWitnesses')]
    public function testARouteTheFilterCannotCompareIsKept(string $path, string $uri): void
    {
        $index = self::index([$path]);
        $candidates = self::search($index, $uri);

        $this->assertSame([$path], self::fullPaths($candidates));
        $this->assertNotNull(ReferenceMatcher::pathMatch(array_values($candidates)[0], $uri));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOnlyTheFirstTwelveSegmentsFilter(): void
    {
        $twelve = '/a/b/c/d/e/f/g/h/i/j/k/l';
        $index = self::index([
            $twelve,
            $twelve . '/m',
            $twelve . '/m/n',
            $twelve . '/[i:n]',
            '/a/b/c/d/e/f/g/h/i/j/k/x/m',
            '/a/b',
            '/a/b/[*:rest]',
        ]);
        $longer = [$twelve . '/m', $twelve . '/m/n', $twelve . '/[i:n]', '/a/b/[*:rest]'];

        $this->assertSame([$twelve, '/a/b/[*:rest]'], self::candidatePaths($index, $twelve));
        $this->assertSame($longer, self::candidatePaths($index, $twelve . '/m'));
        $this->assertSame($longer, self::candidatePaths($index, $twelve . '/m/n'));
        $this->assertSame([], self::candidatePaths($index, '/'));
        $this->assertSame(['/a/b'], self::candidatePaths($index, '/a/b'));
        $this->assertSame(['/a/b/[*:rest]'], self::candidatePaths($index, '/a/b/'));
    }

    /**
     * Upper bounds, so a refreshed fixture does not fail this test for a harmless reason.
     *
     * @return array<string, array{string, int}>
     */
    public static function mateCatUris(): array
    {
        return [
            'jobs stats' => ['/api/v3/jobs/42/abc123/stats', 6],
            'translate' => ['/translate/proj/en-US-it-IT/123-1-abcdef', 1],
            'project urls' => ['/api/v2/projects/7/pwd/urls', 1],
            'quality report' => ['/api/app/jobs/42/abc/quality-report/segments', 2],
            'not found' => ['/nope/not/found', 0],
            'user metadata' => ['/api/v2/user/metadata', 2],
            'root' => ['/', 1],
        ];
    }

    /**
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    #[DataProvider('mateCatUris')]
    public function testTheFilterKeepsFewMateCatRoutes(string $uri, int $most): void
    {
        $index = new FilterRefineRouteIndex();
        (new MateCatRouteTable())->build($index);

        $this->assertCount(2, $index->getMiddleware());
        $this->assertSame([], $index->getRegexRoutes());
        $this->assertLessThanOrEqual($most, count(self::search($index, $uri)));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAPcreLimitKeepsEveryRoute(): void
    {
        $index = self::index(['/a/b', '/a/[i:id]', '/x/y', '/a/[*:rest]']);
        $matching = ['/a/b', '/a/[i:id]', '/a/[*:rest]'];

        // The pattern is compiled with JIT first, then the limits change.
        $this->assertSame($matching, self::candidatePaths($index, '/a/b'));
        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');
            $this->assertSame(['/a/b', '/a/[i:id]', '/x/y', '/a/[*:rest]'], self::candidatePaths($index, '/a/b'));
        } finally {
            ini_restore('pcre.jit');
            ini_restore('pcre.backtrack_limit');
        }
        $this->assertSame($matching, self::candidatePaths($index, '/a/b'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAPcreLimitOnAnImportedIndexBuildsEveryRoute(): void
    {
        $built = [];
        $index = self::imported(['/a/b', '/x/[:name]', '/[:one]'], $built);

        // The pattern is compiled with JIT first, then the limits change.
        $this->assertSame([0], array_keys($index->findPossibleRoutes('/a/b')));
        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '1');
            $this->assertSame(['/a/b', '/x/[:name]', '/[:one]'], self::fullPaths($index->findPossibleRoutes('/a/b')));
        } finally {
            ini_restore('pcre.jit');
            ini_restore('pcre.backtrack_limit');
        }
        $this->assertSame([0, 1, 2], $built);
    }

    /**
     * A URI segment that is the token text itself matches both the URI segment and the token. The walk
     * must not try both: on 12 segments that is 2^12 walks, and the fallback would keep every route.
     *
     * @throws InvalidArgumentException
     */
    public function testAUriOfTokenTextsDoesNotBacktrack(): void
    {
        $tokens = '';
        for ($i = 1; $i <= 12; $i++) {
            $tokens .= '/[:a' . $i . ']';
        }
        $index = self::index([$tokens . '/x']);

        try {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '10000');
            $this->assertSame([], self::candidatePaths($index, $tokens));
        } finally {
            ini_restore('pcre.jit');
            ini_restore('pcre.backtrack_limit');
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAKeyOverTheCapKeepsEveryRoute(): void
    {
        $index = self::index(['/a/b', '/x/[:name]', '/[:one]']);

        $this->assertSame(['/[:one]'], self::candidatePaths($index, '/' . str_repeat('a', 1023)));
        $this->assertSame(
            ['/a/b', '/x/[:name]', '/[:one]'],
            self::candidatePaths($index, '/' . str_repeat('a', 1024))
        );
        $this->assertSame([], self::candidatePaths($index, str_repeat('/ab', 3000)));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAUriWithNoLeadingSlashDropsOnlyThePlainRoutes(): void
    {
        $index = self::index(['/a/b', '/a/[i:id]', 'users/[i:id]', '[*:rest]', '/a/b?', '/']);
        $kept = ['users/[i:id]', '[*:rest]', '/a/b?'];

        $this->assertSame($kept, self::candidatePaths($index, ''));
        $this->assertSame($kept, self::candidatePaths($index, 'users/7'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testImportedIndexBuildsOnlyTheHitRoutes(): void
    {
        $built = [];
        $index = self::imported(['/a', '/b/[i:id]'], $built);

        $this->assertSame([1], array_keys($index->findPossibleRoutes('/b/7')));
        $this->assertSame([1], $built);
        $this->assertSame('/b/[i:id]', $index->routeAt(1)->originalPath);
        $this->assertSame([1], $built);
    }

    /**
     * A cache written by an older index must not be loaded. CACHE_FORMAT, stored in the cache file, must
     * change whenever the index regexes change.
     */
    public function testCacheFormatTracksTheIndexRegexes(): void
    {
        $prefix = (new ReflectionClassConstant(FilterRefineRouteIndex::class, 'LITERAL_PREFIX'))->getValue();
        $pieces = (new ReflectionClassConstant(FilterRefineRouteIndex::class, 'PIECES'))->getValue();
        $this->assertIsString($prefix);
        $this->assertIsString($pieces);

        $this->assertSame(1, FilterRefineRouteIndex::CACHE_FORMAT);
        $this->assertSame(
            'c8cc5343580b992d84c966c729f8af60',
            md5($prefix . $pieces),
            'the index regexes changed: bump CACHE_FORMAT and update this hash'
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testTheExportHoldsThePathsTheirGroupsAndTheNextOrdinal(): void
    {
        $source = self::index(['/a', '*', '/b/[i:id]', '@^/x']);
        $expected = [
            'paths' => [0 => '/a', 2 => '/b/[i:id]'],
            'byPrefix' => ['a/' => [0 => '/a'], 'b/' => [2 => '/b/[i:id]']],
            'next' => 4,
        ];

        // The export builds the groups; a second search builds the same ones
        $searched = self::index(['/a', '*', '/b/[i:id]', '@^/x']);
        self::search($searched, '/a');
        $this->assertSame($expected, $source->exportCache());
        $this->assertSame($expected, $searched->exportCache());
        // An imported index exports what it imported
        $this->assertSame($expected, self::imported(['/a', '*', '/b/[i:id]', '@^/x'])->exportCache());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testImportedIndexReturnsEveryRouteInOrderOnAnOverlongKey(): void
    {
        $built = [];
        $index = self::imported(['/a/b', '/x/[:name]', '/[:one]'], $built);
        $uri = '/' . str_repeat('x', 2000);

        $first = $index->findPossibleRoutes($uri);
        $second = $index->findPossibleRoutes($uri);
        $this->assertSame([0, 1, 2], array_keys($first));
        $this->assertSame($first, $second);
        $this->assertSame([0, 1, 2], $built);
    }

    /**
     * Middleware and custom-regex routes are not in the cache: the caller adds them again at their
     * ordinals, in any order, and each list stays sorted by ordinal.
     *
     * @throws InvalidArgumentException
     */
    public function testPlacedMiddlewareAndRegexRoutesKeepOrdinalOrder(): void
    {
        $index = new FilterRefineRouteIndex();
        $index->importCache(['paths' => [], 'byPrefix' => [], 'next' => 4], self::noBuild());
        $index->addRoute(new Route(fn() => null, '*'), 2);
        $index->addRoute(new Route(fn() => null, '!/login'), 0);
        $index->addRoute(new Route(fn() => null, '@^/y'), 3);
        $index->addRoute(new Route(fn() => null, '@^/x'), 1);

        $this->assertSame([0, 2], array_keys($index->getMiddleware()));
        $this->assertSame([1, 3], array_keys($index->getRegexRoutes()));
        $this->assertSame('@^/x', $index->routeAt(1)->originalPath);
        $this->assertSame('*', $index->routeAt(2)->originalPath);
    }

    /**
     * A plain route added after the import, at an ordinal the cache has no path for, goes into its prefix
     * group, so the searches find it.
     *
     * @throws InvalidArgumentException
     */
    public function testAPlacedPlainRouteIsACandidate(): void
    {
        $index = self::imported(['/a', '*', '/c']);
        $overlong = '/' . str_repeat('x', 2000);
        $this->assertSame([0, 2], array_keys($index->findPossibleRoutes($overlong)));
        $index->addRoute(new Route(fn() => null, '/b'), 1);

        $this->assertSame([1], array_keys(self::search($index, '/b')));
        // A key over the cap returns every route: the added one comes back at its ordinal
        $this->assertSame([0, 1, 2], array_keys($index->findPossibleRoutes($overlong)));
    }

    /**
     * addRoute() returns the ordinal the route got: the next one, or the one given. The route cache
     * records each route under it.
     *
     * @throws InvalidArgumentException
     */
    public function testAddRouteReturnsTheOrdinal(): void
    {
        $live = new FilterRefineRouteIndex();
        $this->assertSame(0, $live->addRoute(new Route(fn() => null, '/a')));
        $this->assertSame(1, $live->addRoute(new Route(fn() => null)));
        $this->assertSame(2, $live->addRoute(new Route(fn() => null, '@^/x')));

        $index = self::imported(['/a', '*', '/c', '*']);
        $this->assertSame(1, $index->addRoute(new Route(fn() => null), 1));
        $this->assertSame(2, $index->addRoute(new Route(fn() => null, '/c'), 2));
        $this->assertSame(3, $index->addRoute(new Route(fn() => null, '/d'), 3));
    }

    /**
     * An imported index uses the cached prefix groups from its first search, so no search reads every
     * path: a path missing from the groups is never found.
     */
    public function testAnImportedIndexSearchesTheGroupsAtOnce(): void
    {
        $index = new FilterRefineRouteIndex();
        // A path left out of the groups is a path no search reads
        $index->importCache(['paths' => [0 => '/a'], 'byPrefix' => [], 'next' => 1], self::noBuild());

        $this->assertSame([], $index->findPossibleRoutes('/a'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAGivenOrdinalMustBeInRangeAndHoldNoRoute(): void
    {
        $built = [];
        $index = self::imported(['/a', '*', '/c'], $built);
        $index->addRoute(new Route(fn() => null, '*'), 1);
        // A search builds the route at 2, so ordinal 2 now holds a Route object
        self::search($index, '/c');

        foreach ([3, -1, 1, 2] as $ordinal) {
            try {
                $index->addRoute(new Route(fn() => null, '/z'), $ordinal);
                $this->fail('ordinal ' . $ordinal . ' was accepted');
            } catch (InvalidRouteOrdinalException $e) {
                $this->assertSame(
                    'Cannot add a route at ordinal ' . $ordinal . ': it is out of range or already holds a route',
                    $e->getMessage()
                );
            }
        }
        $this->assertSame([2], $built);
        $this->assertSame([0, 1, 2], array_keys($index->allRoutes()));
    }

    /**
     * The cache cannot rebuild a route with a closure handler, but it keeps the route's path. On a warm
     * request the route file adds the live route again at its ordinal: the index stores it there without
     * building anything, and the searches return that exact object.
     *
     * @throws InvalidArgumentException
     */
    public function testALiveRouteTakesItsImportedPathBack(): void
    {
        $built = [];
        $index = self::imported(['/a', '/ping', '/b'], $built);
        $live = new Route(fn() => 'live', '/ping');
        $index->addRoute($live, 1);

        $this->assertSame([1 => $live], self::search($index, '/ping'));
        $this->assertSame($live, $index->routeAt(1));
        $this->assertSame(['/a', '/ping', '/b'], self::fullPaths($index->allRoutes()));
        $this->assertSame([0, 2], $built);
        // The export is the same as the one of the original index
        $this->assertSame(self::index(['/a', '/ping', '/b'])->exportCache(), $index->exportCache());

        $this->expectException(InvalidRouteOrdinalException::class);
        $this->expectExceptionMessage('Cannot add a route at ordinal 1: it is out of range or already holds a route');
        $index->addRoute(new Route(fn() => 'again', '/ping'), 1);
    }

    /**
     * A cached path accepts only a plain route with exactly that full path. Any other route means the
     * cache was written for another route file.
     *
     * @param list<string> $placed the namespace and the path of the route added, then the cached path at
     *                             its ordinal
     *
     * @throws InvalidArgumentException
     */
    #[DataProvider('routesThatAreNotTheImportedPath')]
    public function testAnImportedPathRefusesAnotherRoute(array $placed): void
    {
        $index = self::imported([$placed[2], '/b']);

        $this->expectException(InvalidRouteOrdinalException::class);
        $this->expectExceptionMessage('Cannot add a route at ordinal 0: the cache has the path "' . $placed[2]
            . '" there, and only a plain route with that path can take it');
        $index->addRoute(new Route(fn() => null, $placed[1], namespace: $placed[0]), 0);
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function routesThatAreNotTheImportedPath(): array
    {
        return [
            'another path' => [['', '/z', '/ns/a']],
            'another namespace' => [['/x', '/a', '/ns/a']],
            'a middleware' => [['', '*', '/ns/a']],
            // "/ns" . "*" gives the cached text "/ns*", but a namespaced "*" is a middleware, not a plain route
            'a middleware with the same text' => [['/ns', '*', '/ns*']],
            'a custom regex' => [['', '@^/ns/a', '/ns/a']],
        ];
    }

    /**
     * The full path is namespace . path: a route registered as "/a" inside with('/ns') takes back the
     * cached path "/ns/a".
     *
     * @throws InvalidArgumentException
     */
    public function testAnImportedPathTakesItsRouteBackFromANamespace(): void
    {
        $index = self::imported(['/ns/a']);
        $live = new Route(fn() => null, '/a', namespace: '/ns');
        $index->addRoute($live, 0);

        $this->assertSame([0 => $live], self::search($index, '/ns/a'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAllRoutesMergesTheThreeSetsByOrdinal(): void
    {
        $index = self::index(['*', '/a', '@^/x']);

        $this->assertSame(['*', '/a', '@^/x'], self::fullPaths($index->allRoutes()));
        $this->assertSame([0, 1, 2], array_keys($index->allRoutes()));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testRouteAtAnOrdinalWithNoRouteThrows(): void
    {
        $index = self::imported(['/a', '*']);

        $this->expectException(InvalidRouteOrdinalException::class);
        $this->expectExceptionMessage('No route at ordinal 1 in the route index');
        $index->routeAt(1);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testIsEmptyUntilARouteIsAddedOrAStateImported(): void
    {
        $index = new FilterRefineRouteIndex();
        $this->assertTrue($index->isEmpty());
        $index->addRoute(new Route(fn() => null, '*'));
        $this->assertFalse($index->isEmpty());

        $this->assertFalse(self::imported(['*'])->isEmpty());
        // A route file with no route still gives a cache
        $this->assertFalse(self::imported([])->isEmpty());
    }

    /**
     * An import replaces the whole state: after a route was added, or after an earlier import, it would
     * mix two route files.
     *
     * @param Closure(FilterRefineRouteIndex): void $fill
     */
    #[DataProvider('indexesThatAreNotEmpty')]
    public function testAStateIsImportedOnlyIntoAnEmptyIndex(Closure $fill): void
    {
        $index = new FilterRefineRouteIndex();
        $fill($index);

        $this->expectException(InvalidRouteOrdinalException::class);
        $this->expectExceptionMessage('A route cache is imported only into an empty route index');
        $index->importCache(
            ['paths' => [0 => '/a'], 'byPrefix' => ['a/' => [0 => '/a']], 'next' => 1],
            self::noBuild()
        );
    }

    /**
     * @return array<string, array{Closure(FilterRefineRouteIndex): mixed}>
     */
    public static function indexesThatAreNotEmpty(): array
    {
        $empty = ['paths' => [], 'byPrefix' => [], 'next' => 0];

        return [
            'a route added' => [static fn(FilterRefineRouteIndex $index) => $index->addRoute(
                new Route(static fn() => null, '/old')
            )],
            'a state imported' => [static fn(FilterRefineRouteIndex $index) => $index->importCache(
                ['paths' => [0 => '/first'], 'byPrefix' => ['first/' => [0 => '/first']], 'next' => 1],
                self::noBuild()
            )],
            'an empty state imported' => [static fn(FilterRefineRouteIndex $index) => $index->importCache(
                $empty,
                self::noBuild()
            )],
        ];
    }

    /**
     * The route cache must not change routing: an imported index finds what the live index finds.
     *
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    #[DataProvider('mateCatUris')]
    public function testAnImportedIndexFindsWhatTheLiveIndexFinds(string $uri, int $most): void
    {
        $live = new FilterRefineRouteIndex();
        (new MateCatRouteTable())->build($live);
        $state = $live->exportCache();
        $paths = $state['paths'];
        $imported = new FilterRefineRouteIndex();
        $imported->importCache(
            $state,
            static fn(int $ordinal): Route => new Route(static fn() => null, $paths[$ordinal])
        );

        $found = self::search($imported, $uri);
        $this->assertSame(array_keys(self::search($live, $uri)), array_keys($found));
        $this->assertSame(self::fullPaths(self::search($live, $uri)), self::fullPaths($found));
        $this->assertLessThanOrEqual($most, count($found));
        $this->assertSame($state, $imported->exportCache());
    }

    /**
     * Registers $paths on an index, exports it, and imports the export into a new index, which it returns.
     * The build closure of the new index appends each ordinal it builds to $built.
     *
     * @param list<string> $paths
     * @param list<int>    $built
     *
     * @throws InvalidArgumentException
     */
    private static function imported(array $paths, array &$built = []): FilterRefineRouteIndex
    {
        $state = self::index($paths)->exportCache();
        $index = new FilterRefineRouteIndex();
        $paths = $state['paths'];
        $index->importCache($state, static function (int $ordinal) use ($paths, &$built): Route {
            $built[] = $ordinal;
            return new Route(static fn() => null, $paths[$ordinal]);
        });

        return $index;
    }

    /**
     * @return Closure(int): Route
     */
    private static function noBuild(): Closure
    {
        return static fn(int $ordinal): Route => self::fail('built ' . $ordinal);
    }

    /**
     * @param list<string> $paths
     *
     * @throws InvalidArgumentException
     */
    private static function index(array $paths): FilterRefineRouteIndex
    {
        $index = new FilterRefineRouteIndex();
        $router = new Router(routeIndex: $index);
        foreach ($paths as $path) {
            $router->respond(null, $path, static fn() => null);
        }

        return $index;
    }

    /**
     * Searches twice: the first search reads every path, the next ones the paths grouped by literal
     * prefix. Both must give the same candidates.
     *
     * @return array<int, Route>
     */
    private static function search(FilterRefineRouteIndex $index, string $uri): array
    {
        $first = $index->findPossibleRoutes($uri);
        self::assertSame($first, $index->findPossibleRoutes($uri));

        return $first;
    }

    /**
     * @return list<string>
     */
    private static function candidatePaths(FilterRefineRouteIndex $index, string $uri): array
    {
        return self::fullPaths(self::search($index, $uri));
    }

    /**
     * @param array<array-key, Route> $routes
     *
     * @return list<string>
     */
    private static function fullPaths(array $routes): array
    {
        return array_values(array_map(static fn(Route $route) => $route->namespace . $route->originalPath, $routes));
    }
}
