<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Closure;
use InvalidArgumentException;
use JsonException;
use Matecat\Jagua\AbstractRouteFactory;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Tests\Support\Differential\ReferenceMatcher;
use Matecat\Jagua\Tests\Support\Differential\RouteCorpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Compares the route index of Router with the reference matcher, which tests every route.
 *
 * The index, FilterRefineRouteIndex, must return exactly the reference matches, in registration
 * order (decision D6).
 *
 * The routes are registered with no method, so the method never filters a route out.
 */
final class DifferentialMatcherTest extends TestCase
{
    /** At most this many differences are listed in a failure message. */
    private const int MAX_REPORTED = 20;

    /** URIs no table generates: a pattern as URI, control chars, empty segments, no leading "/". */
    private const array EXTRA_URIS = [
        '/users/[i:id]', '/[i:x]', "/users/7\n", "/users\n", '/users/a.b', '/a/b/c/d/e/f/g/h/i/j/k/l/m/n/o',
        '/users//', '///', 'users', 'users/7', '/users/%20', '/users/a b', '/users/é', '', '/',
    ];

    /**
     * @return iterable<string, array{list<array{string, string}>, int}>
     *
     * @throws JsonException
     */
    public static function tables(): iterable
    {
        yield 'features' => [RouteCorpus::featureTable(), 1];
        yield 'matecat' => [RouteCorpus::mateCatTable(), 2];
        for ($seed = 1; $seed <= 25; $seed++) {
            yield "fuzz-$seed" => [RouteCorpus::fuzzTable($seed), 100 + $seed];
        }
    }

    /**
     * The tables of tables(), each with its URIs, plus the fragile table. Every table also gets
     * EXTRA_URIS.
     *
     * @return iterable<string, array{list<array{string, string}>, list<string>}>
     *
     * @throws JsonException
     */
    public static function strictTables(): iterable
    {
        foreach (self::tables() as $name => [$table, $seed]) {
            yield $name => [$table, array_merge(RouteCorpus::uris($table, $seed), self::EXTRA_URIS)];
        }
        yield 'fragile' => [RouteCorpus::fragileTable(), array_merge(RouteCorpus::fragileUris(), self::EXTRA_URIS)];
    }

    /**
     * The default index finds every route the reference matches, with the same params, in dispatch
     * order: the middleware first, then the other routes, each in registration order.
     *
     * @param list<array{string, string}> $table
     * @param list<string>                $uris
     *
     * @throws InvalidArgumentException
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    #[DataProvider('strictTables')]
    public function testTheDefaultIndexEqualsTheReference(array $table, array $uris): void
    {
        [$router, $routes] = self::register($table);
        $reference = new ReferenceMatcher($routes);
        $match = self::matcherInDispatchOrder($router, $routes);

        $differences = [];
        foreach ($uris as $uri) {
            $expected = $reference->match($uri);
            $actual = $match($uri);
            // Dispatch order: the middleware first, then the other routes, each in registration order
            $ordinals = array_keys($actual);
            $inOrder = $ordinals;
            usort(
                $inOrder,
                static fn(int $a, int $b): int => [!$routes[$a]->isMiddleware, $a] <=> [!$routes[$b]->isMiddleware, $b]
            );
            if ($ordinals !== $inOrder) {
                $differences[] = sprintf('%s: routes %s not in dispatch order', $uri, json_encode($ordinals));
            }
            ksort($actual);
            if ($actual !== $expected) {
                $differences[] = sprintf(
                    '%s: index %s, reference %s',
                    $uri,
                    json_encode($actual),
                    json_encode($expected)
                );
            }
        }

        self::assertSame(
            [],
            array_slice($differences, 0, self::MAX_REPORTED),
            sprintf('%d differences over %d URIs', count($differences), count($uris))
        );
    }

    /**
     * "/users/new" is also a match of "/users/[:name]" and of the other "/users/" routes. The
     * reference and the index return them all.
     *
     * @throws InvalidArgumentException
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function testTheDefaultIndexReturnsEveryMatch(): void
    {
        $table = [
            ['', '/users/[:name]'],
            ['', '/users/new'],
            ['', '/users/[a:slug]'],
            ['', '/users/[i:id]'],
            ['', '*'],
        ];
        [$router, $routes] = self::register($table);
        $expected = [0 => ['name' => 'new'], 1 => [], 2 => ['slug' => 'new'], 4 => []];

        self::assertSame($expected, (new ReferenceMatcher($routes))->match('/users/new'));
        self::assertSame($expected, self::indexMatcher($router, $routes)('/users/new'));
    }

    /**
     * @throws InvalidArgumentException
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    public function testTheReferenceAppliesNegationAndNamespaces(): void
    {
        $table = [
            ['', '!/login'],
            ['', '!@^/admin'],
            ['/api', '*'],
            ['/api', '/[i:id]'],
            ['', '@^/api/(?<rest>.+)$'],
        ];
        [, $routes] = self::register($table);
        $reference = new ReferenceMatcher($routes);

        self::assertSame(
            [0 => [], 1 => [], 2 => [], 3 => ['id' => '7'], 4 => ['rest' => '7']],
            $reference->match('/api/7')
        );
        self::assertSame([1 => []], $reference->match('/login'));
        self::assertSame([0 => []], $reference->match('/admin/x'));
    }

    public function testTheCorpusIsDeterministic(): void
    {
        $table = RouteCorpus::fuzzTable(7);

        self::assertSame($table, RouteCorpus::fuzzTable(7));
        self::assertSame(RouteCorpus::uris($table, 3), RouteCorpus::uris($table, 3));
        self::assertNotSame($table, RouteCorpus::fuzzTable(8));
    }

    public function testTheSamplesCoverOptionalPartsAndEveryValueShape(): void
    {
        $samples = RouteCorpus::samples('/users/[i:id]/posts/[i:post]?');

        self::assertContains('/users/42/posts/42', $samples);
        self::assertContains('/users/42/posts', $samples);
        self::assertContains('/users/abc/posts/abc', $samples);
        self::assertContains('/feed', RouteCorpus::samples('/feed/[:format]?'));
        self::assertContains('/feed/xyz', RouteCorpus::samples('/feed/[:format]?'));
        self::assertContains('/odd/', RouteCorpus::samples('/odd[/:sep]?'));
        self::assertContains('/users', RouteCorpus::samples('/users/?'));
        self::assertContains('/users/', RouteCorpus::samples('/users/?'));
    }

    /**
     * Registers the table on a new Router, with no method and a no-op callback.
     *
     * The routes come from a factory that records each one it builds: routes() is never called, so
     * every match runs on a Router that holds only pending routes, as in production.
     *
     * @param list<array{string, string}> $table
     *
     * @return array{Router, list<Route>}
     *
     * @throws InvalidArgumentException
     */
    private static function register(array $table): array
    {
        $factory = new class extends AbstractRouteFactory {
            /** @var list<Route> */
            public array $built = [];

            /** @throws InvalidArgumentException */
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                return $this->built[] = $this->newRoute($callback, $path, $method, $name);
            }
        };
        $router = new Router(routeFactory: $factory);
        foreach ($table as [$namespace, $path]) {
            $register = static function (Router $k) use ($path): void {
                $k->respond(null, $path, static fn() => null);
            };
            if ($namespace === '') {
                $register($router);
            } else {
                $router->with($namespace, $register);
            }
        }

        return [$router, $factory->built];
    }

    /**
     * The path matches of Router's index for a URI, as route ordinal => named params, by ordinal.
     *
     * @param list<Route> $routes
     *
     * @return Closure(string): array<int, array<string, string>>
     */
    private static function indexMatcher(Router $router, array $routes): Closure
    {
        $match = self::matcherInDispatchOrder($router, $routes);

        return static function (string $uri) use ($match): array {
            $out = $match($uri);
            ksort($out);

            return $out;
        };
    }

    /**
     * The path matches of Router's index for a URI, as route ordinal => named params, in the order
     * dispatch() runs them.
     *
     * @param list<Route> $routes
     *
     * @return Closure(string): array<int, array<string, string>>
     */
    private static function matcherInDispatchOrder(Router $router, array $routes): Closure
    {
        $ordinals = [];
        foreach ($routes as $ordinal => $route) {
            $ordinals[spl_object_id($route)] = $ordinal;
        }

        return static function (string $uri) use ($router, $ordinals): array {
            $result = $router->match($uri, 'GET');
            $out = [];
            foreach ($result->inRunOrder() as $key => $route) {
                $out[$ordinals[spl_object_id($route)]] = ReferenceMatcher::namedParams($result->params[$key] ?? []);
            }

            return $out;
        };
    }
}
