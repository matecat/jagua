<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteFactory;
use Matecat\Jagua\Routes\RouteMatcher;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;
use Throwable;

/**
 * RouteMatcher keeps the routes whose path matches a URI, and the params of those whose method matches too.
 * The dispatch tests cover it through Router; DifferentialMatcherTest checks it against a reference matcher
 */
class RouteMatcherTest extends TestCase
{
    private RouteMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new RouteMatcher(new FilterRefineRouteIndex());
    }

    /**
     * @throws Throwable
     */
    public function testAStaticPathMatchesWithNoParams(): void
    {
        $route = $this->add('/users', 'GET');

        [$routes, $params] = $this->match('/users', 'GET');

        $this->assertSame([0 => $route], $routes);
        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testADynamicPathCapturesItsParams(): void
    {
        $this->add('/users/[i:id]', 'GET');

        [, $params] = $this->match('/users/7', 'GET');

        $this->assertSame('7', $params[0]['id']);
    }

    /**
     * A path match with another method is kept, so dispatch() can answer 405, but gets no params
     *
     * @throws Throwable
     */
    public function testAPathMatchWithAnotherMethodHasNoParams(): void
    {
        $route = $this->add('/users', 'POST');

        [$routes, $params] = $this->match('/users', 'GET');

        $this->assertSame([0 => $route], $routes);
        $this->assertSame([], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAStaticPathMatchesWithItsNamespace(): void
    {
        $route = $this->add('/users', 'GET', '/api');

        $this->assertSame([[0 => $route], [0 => []]], $this->match('/api/users', 'GET'));
        $this->assertSame([[], []], $this->match('/users', 'GET'));
    }

    /**
     * @throws Throwable
     */
    public function testAHeadRequestMatchesAGetRoute(): void
    {
        $this->add('/users', ['POST', 'GET']);

        [, $params] = $this->match('/users', 'HEAD');

        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAHeadRequestMatchesASingleGetRoute(): void
    {
        $this->add('/users', 'GET');

        [, $params] = $this->match('/users', 'HEAD');

        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAMethodInTheRouteListMatches(): void
    {
        $this->add('/users', ['POST', 'GET']);

        [, $params] = $this->match('/users', 'GET');

        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAMethodMissingFromTheRouteListHasNoParams(): void
    {
        $route = $this->add('/users', ['POST', 'PUT']);

        $this->assertSame([[0 => $route], []], $this->match('/users', 'GET'));
    }

    /**
     * @throws Throwable
     */
    public function testTheMethodIsCaseSensitive(): void
    {
        $this->add('/users', 'GET');

        [, $params] = $this->match('/users', 'get');

        $this->assertSame([], $params);
    }

    /**
     * @throws Throwable
     */
    public function testANegatedRouteMatchesAnotherPath(): void
    {
        $this->add('!/admin', 'GET');

        $this->assertSame([0 => []], $this->match('/users', 'GET')[1]);
        $this->assertSame([[], []], $this->match('/admin', 'GET'));
    }

    /**
     * @throws Throwable
     */
    public function testTheRoutesComeBackInRegistrationOrder(): void
    {
        $first = $this->add('*', null);
        $second = $this->add('/users', 'GET');
        $third = $this->add('*', 'GET');

        [$routes] = $this->match('/users', 'GET');

        $this->assertSame([0 => $first, 1 => $second, 2 => $third], $routes);
    }

    /**
     * @throws Throwable
     */
    public function testACatchAllWithAnotherMethodIsDropped(): void
    {
        $this->add('*', 'POST');

        $this->assertSame([[], []], $this->match('/users', 'GET'));
    }

    /**
     * @param string|list<string>|null $method
     *
     * @throws InvalidArgumentException
     */
    private function add(string $path, string|array|null $method, string $namespace = ''): Route
    {
        $route = (new RouteFactory($namespace))->build(static fn(): null => null, $path, $method);
        $this->matcher->addRoute($route);

        return $route;
    }

    /**
     * @return array{array<int, Route>, array<int, array<int|string, string|null>>}
     * @throws Throwable
     */
    private function match(string $uri, string $requestMethod): array
    {
        $params = [];
        $routes = $this->matcher->match($uri, $requestMethod, $params);

        return [$routes, $params];
    }
}
