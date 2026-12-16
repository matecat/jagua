<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use InvalidArgumentException;
use JsonException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Tests\Support\Differential\ReferenceMatcher;
use Matecat\Jagua\Tests\Support\MateCatRouteTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
