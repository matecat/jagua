<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\DataCollection\ReadOnlyDataCollection;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * An optional param that is absent from the URI sets no key in the named params, whatever its
 * position in the route. So a GET or POST param with the same name stays visible.
 */
final class AbsentOptionalParamTest extends AbstractJaguaTestCase
{
    /**
     * @return array<string, array{string, string, array<string, string>, string}>
     */
    public static function routeProvider(): array
    {
        return [
            'absent before a literal' => [
                '/users/[i:id]?/posts', '/users/posts?id=7', ['id' => '7'], '{} id=7',
            ],
            'absent at the end' => [
                '/feed/[:format]?', '/feed?format=7', ['format' => '7'], '{} format=7',
            ],
            'absent before another param' => [
                '/a/[i:x]?/[i:y]', '/a/5?x=7', ['x' => '7'], '{"y":"5"} x=7',
            ],
            'present before another param' => [
                '/a/[i:x]?/[i:y]', '/a/4/5?x=7', ['x' => '7'], '{"x":"4","y":"5"} x=4',
            ],
            'absent group of a custom regex' => [
                '@^/c(?:/(?P<x>[0-9]+))?/(?P<y>[0-9]+)$', '/c/5?x=7', ['x' => '7'], '{"y":"5"} x=7',
            ],
            'custom regex group that matched the empty string' => [
                '@^/e/(?P<x>[a-z]*)/(?P<y>[0-9]+)$', '/e//5?x=7', ['x' => '7'], '{"x":"","y":"5"} x=',
            ],
        ];
    }

    /**
     * @param array<string, string> $query
     *
     * @throws Throwable
     */
    #[DataProvider('routeProvider')]
    public function testAnAbsentOptionalParamSetsNoKey(string $path, string $uri, array $query, string $expected): void
    {
        $name = (string)array_key_first($query);
        $this->router->respond('GET', $path, function (Request $request) use ($name): void {
            echo json_encode($request->paramsNamed()->all(), JSON_FORCE_OBJECT) . " $name=" . $request->param($name);
        });

        $this->assertSame($expected, $this->dispatchAndReturnOutput(MockRequestFactory::create($uri, 'GET', $query)));
    }

    /**
     * @throws Throwable
     */
    public function testAnAbsentOptionalParamKeepsTheValueSetByMiddleware(): void
    {
        $this->router->with('/m/[i:x]', function (Router $router): void {
            $router->respond(null, '*', function (Request $request): void {
                echo 'first x=' . $request->param('x') . ';';
            });
        });
        $this->router->respond('GET', '/m/[i:x]?/[i:y]', function (Request $request): void {
            echo 'second x=' . $request->param('x') . ' y=' . $request->param('y');
        });

        $this->assertSame(
            'first x=5;second x=5 y=5',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/m/5'))
        );
    }

    /**
     * Each matching route gives the request a new named params collection: the collection that middleware holds
     * keeps the values it had, and the route sees the params of both
     */
    public function testTheNamedParamsMiddlewareHoldsKeepTheirValues(): void
    {
        $held = null;
        $this->router->with('/m/[i:x]', function (Router $router) use (&$held): void {
            $router->respond(null, '*', function (Request $request) use (&$held): void {
                $held = $request->paramsNamed();
            });
        });
        $this->router->respond('GET', '/m/[i:x]/[i:y]', function (Request $request): void {
            echo json_encode($request->paramsNamed()->values);
        });

        $this->assertSame('{"x":"5","y":"6"}', $this->dispatchAndReturnOutput(MockRequestFactory::create('/m/5/6')));
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $held);
        $this->assertSame(['x' => '5'], $held->values);
    }
}
