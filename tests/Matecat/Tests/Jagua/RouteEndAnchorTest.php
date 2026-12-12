<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Routes\RouteRegexCompiler;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

/**
 * The end of a route ("$" in its regex) is the end of the URI: a URI with a trailing newline
 * no longer matches a route that ends there. Every route regex carries the "D" modifier
 * (PCRE_DOLLAR_ENDONLY), the custom "@regex" and "!@regex" routes included.
 */
final class RouteEndAnchorTest extends AbstractJaguaTestCase
{
    /**
     * Route path, URI, expected output ("404" when no route matches).
     *
     * @return array<string, array{string, string, string}>
     */
    public static function routeProvider(): array
    {
        return [
            'int param, plain URI' => ['/users/[i:id]', '/users/42', 'hit {"id":"42"}'],
            'int param, trailing newline' => ['/users/[i:id]', "/users/42\n", '404'],
            'any param keeps the newline in its value' => ['/users/[:name]', "/users/abc\n", 'hit {"name":"abc\n"}'],
            'absent optional param, trailing newline' => ['/feed/[:format]?', "/feed\n", '404'],
            'greedy param, trailing newline' => ['/files/[*:path]', "/files/a/b\n", '404'],
            'static route, trailing newline (unchanged)' => ['/users', "/users\n", '404'],
            'custom regex, plain URI' => ['@^/re/[0-9]+$', '/re/12', 'hit {}'],
            'custom regex, trailing newline' => ['@^/re/[0-9]+$', "/re/12\n", '404'],
            'custom regex without end anchor (unchanged)' => ['@/contains', "/x/contains\n", 'hit {}'],
            'custom regex accepting the newline explicitly' => ['@^/re/[0-9]+\n?$', "/re/12\n", 'hit {}'],
            'custom regex with the multiline option (unchanged)' => ['@(?m)^/re/[0-9]+$', "/re/12\n", 'hit {}'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('routeProvider')]
    public function testTheEndOfARouteIsTheEndOfTheUri(string $path, string $uri, string $expected): void
    {
        $this->registerHttpErrorEcho();
        $this->router->respond('GET', $path, function (Request $request): void {
            echo 'hit ' . json_encode($request->paramsNamed()->all(), JSON_FORCE_OBJECT);
        });

        $this->assertSame($expected, $this->dispatchAndReturnOutput(MockRequestFactory::create($uri)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function negatedRouteProvider(): array
    {
        return [
            'negated path' => ['!/login', "/login\n"],
            'negated custom regex' => ['!@^/admin$', "/admin\n"],
        ];
    }

    /**
     * A negated route fires on every URI its path does not match: a trailing newline is now one.
     *
     * @throws Throwable
     */
    #[DataProvider('negatedRouteProvider')]
    public function testANegatedRouteFiresOnATrailingNewline(string $path, string $uri): void
    {
        $this->router->respond('GET', $path, function (): void {
            echo 'negated';
        });
        $this->router->respond('GET', '*', function (): void {
            echo '+any';
        });

        $this->assertSame('negated+any', $this->dispatchAndReturnOutput(MockRequestFactory::create($uri)));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function namespaceCatchAllProvider(): array
    {
        return [
            'static namespace, root' => ['/ns', '/ns', 'ns404'],
            'static namespace, below' => ['/ns', '/ns/a/b', 'ns404'],
            'static namespace, trailing newline' => ['/ns', "/ns\n", '404'],
            'dynamic namespace, root' => ['/org/[i:id]', '/org/42', 'ns {"id":"42"}404'],
            'dynamic namespace, below' => ['/org/[i:id]', '/org/42/x', 'ns {"id":"42"}404'],
            'dynamic namespace, trailing newline' => ['/org/[i:id]', "/org/42\n", '404'],
            'dynamic namespace, other prefix' => ['/org/[i:id]', '/org/42x', '404'],
        ];
    }

    /**
     * The "*" route of a namespace accepts the namespace root or anything below it, and still
     * only that once its regex ends with the "D" modifier. A "*" route does not count as a
     * match, so the dispatch still ends with a 404 after it.
     *
     * @throws Throwable
     */
    #[DataProvider('namespaceCatchAllProvider')]
    public function testANamespaceCatchAllEndsAtTheEndOfTheUri(string $namespace, string $uri, string $expected): void
    {
        $this->registerHttpErrorEcho();
        $this->router->with($namespace, function (Router $router): void {
            $router->respond('GET', '*', function (Request $request): void {
                $params = $request->paramsNamed()->all();

                echo 'ns' . ($params === [] ? '' : ' ' . json_encode($params));
            });
        });

        $this->assertSame($expected, $this->dispatchAndReturnOutput(MockRequestFactory::create($uri)));
    }

    /**
     * @throws RuntimeException
     */
    public function testTheCompiledRegexCarriesTheDollarEndOnlyModifier(): void
    {
        $this->assertSame('`^/a/b$`D', RouteRegexCompiler::compileRouteRegexp('/a/b', false));
        $this->assertSame(
            '`^/a(?:/(?P<id>[0-9]++))$`D',
            RouteRegexCompiler::compileRouteRegexp('/a/[i:id]', true)
        );
    }
}
