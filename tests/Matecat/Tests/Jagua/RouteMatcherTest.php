<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Routes\MatchResult;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteFactory;
use Matecat\Jagua\Routes\RouteMatcher;
use PHPUnit\Framework\TestCase;
use InvalidArgumentException;
use Throwable;

/**
 * RouteMatcher keeps the middleware whose path and method match a URI, the other routes whose path matches,
 * and the params of the routes whose path and method both match.
 * The dispatch tests cover it through Router; DifferentialMatcherTest checks it against a reference matcher
 */
class RouteMatcherTest extends TestCase
{
    private FilterRefineRouteIndex $index;

    private RouteMatcher $matcher;

    protected function setUp(): void
    {
        $this->index = new FilterRefineRouteIndex();
        $this->matcher = new RouteMatcher($this->index);
    }

    /**
     * @throws Throwable
     */
    public function testAStaticPathMatchesWithNoParams(): void
    {
        $route = $this->add('/users', 'GET');

        $result = $this->match('/users', 'GET');

        $this->assertSame([0 => $route], $result->routes);
        $this->assertSame([0 => []], $result->params);
    }

    /**
     * @throws Throwable
     */
    public function testADynamicPathCapturesItsParams(): void
    {
        $this->add('/users/[i:id]', 'GET');

        $params = $this->match('/users/7', 'GET')->params;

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

        $result = $this->match('/users', 'GET');

        $this->assertSame([0 => $route], $result->routes);
        $this->assertSame([], $result->params);
    }

    /**
     * @throws Throwable
     */
    public function testAStaticPathMatchesWithItsNamespace(): void
    {
        $route = $this->add('/users', 'GET', '/api');

        $result = $this->match('/api/users', 'GET');
        $this->assertSame([0 => $route], $result->routes);
        $this->assertSame([0 => []], $result->params);
        $result = $this->match('/users', 'GET');
        $this->assertSame([], $result->routes);
        $this->assertSame([], $result->params);
    }

    /**
     * @throws Throwable
     */
    public function testAHeadRequestMatchesAGetRoute(): void
    {
        $this->add('/users', ['POST', 'GET']);

        $params = $this->match('/users', 'HEAD')->params;

        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAHeadRequestMatchesASingleGetRoute(): void
    {
        $this->add('/users', 'GET');

        $params = $this->match('/users', 'HEAD')->params;

        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAMethodInTheRouteListMatches(): void
    {
        $this->add('/users', ['POST', 'GET']);

        $params = $this->match('/users', 'GET')->params;

        $this->assertSame([0 => []], $params);
    }

    /**
     * @throws Throwable
     */
    public function testAMethodMissingFromTheRouteListHasNoParams(): void
    {
        $route = $this->add('/users', ['POST', 'PUT']);

        $result = $this->match('/users', 'GET');
        $this->assertSame([0 => $route], $result->routes);
        $this->assertSame([], $result->params);
    }

    /**
     * @throws Throwable
     */
    public function testTheMethodIsCaseSensitive(): void
    {
        $this->add('/users', 'GET');

        $params = $this->match('/users', 'get')->params;

        $this->assertSame([], $params);
    }

    /**
     * @throws Throwable
     */
    public function testANegatedRouteMatchesAnotherPath(): void
    {
        $route = $this->add('!/admin', 'GET');

        $result = $this->match('/users', 'GET');
        $this->assertSame([0 => $route], $result->middleware);
        $this->assertSame([0 => []], $result->params);

        $result = $this->match('/admin', 'GET');
        $this->assertSame([], $result->middleware);
        $this->assertSame([], $result->params);
    }

    /**
     * Middleware ("*" or negated) comes back apart from the other routes, so dispatch() can run it
     * first. Each list keeps the registration order and the registration ordinals as keys.
     *
     * @throws Throwable
     */
    public function testTheMiddlewareComesBackApartFromTheRoutes(): void
    {
        $star = $this->add('*', null);
        $get = $this->add('/users', 'GET');
        $negated = $this->add('!/admin', null);
        $post = $this->add('/users', 'POST');

        $result = $this->match('/users', 'GET');

        $this->assertSame([0 => $star, 2 => $negated], $result->middleware);
        $this->assertSame([1 => $get, 3 => $post], $result->routes);
        // $params is a lookup by ordinal: its key order is not part of the contract
        $this->assertEquals([0 => [], 1 => [], 2 => []], $result->params);
    }

    /**
     * A custom-regex route keeps its place in the registration order among the other routes.
     *
     * @throws Throwable
     */
    public function testACustomRegexRouteKeepsItsRegistrationOrder(): void
    {
        $regex = $this->add('@^/users$', 'GET');
        $static = $this->add('/users', 'GET');

        $this->assertSame([0 => $regex, 1 => $static], $this->match('/users', 'GET')->routes);
    }

    /**
     * Middleware with another method does not run, and it never feeds the 405 answer: it is dropped.
     *
     * @throws Throwable
     */
    public function testAMiddlewareWithAnotherMethodIsDropped(): void
    {
        $this->add('*', 'POST');
        $this->add('!/admin', 'POST');

        $result = $this->match('/users', 'GET');

        $this->assertSame([], $result->middleware);
        $this->assertSame([], $result->routes);
        $this->assertSame([], $result->params);
    }

    /**
     * @param string|list<string>|null $method
     *
     * @throws InvalidArgumentException
     */
    private function add(string $path, string|array|null $method, string $namespace = ''): Route
    {
        $route = (new RouteFactory($namespace))->build(static fn(): null => null, $path, $method);
        $this->index->addRoute($route);

        return $route;
    }

    /**
     * @throws Throwable
     */
    private function match(string $uri, string $requestMethod): MatchResult
    {
        return $this->matcher->match($uri, $requestMethod);
    }
}
