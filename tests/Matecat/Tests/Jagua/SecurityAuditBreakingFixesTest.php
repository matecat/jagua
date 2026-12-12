<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use InvalidArgumentException;
use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\ResponseCookie;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\ServiceProvider;
use Matecat\Jagua\Validator;
use LogicException;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Throwable;

/**
 * Regression tests for the security audit items whose fix changes behavior:
 * M14, M15, M17, L21, L22, L26, L28, L29, L31. The CHANGELOG lists each change.
 */
class SecurityAuditBreakingFixesTest extends AbstractJaguaTestCase
{
    // ---------------------------------------------------------------
    // M14: HTTP method override
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{
     *     array<string, string>, array<string, string>, array<string, string>, array<string, string>, string
     * }>
     */
    public static function overrideProvider(): array
    {
        $header = 'HTTP_X_HTTP_METHOD_OVERRIDE';
        $legacy = 'X_HTTP_METHOD_OVERRIDE';
        $delete = ['_method' => 'DELETE'];

        // [server, get, post, cookies, expected method]
        return [
            'real header' => [[$header => 'put'], [], [], [], 'PUT'],
            'legacy key' => [[$legacy => 'PATCH'], [], [], [], 'PATCH'],
            'real header wins over legacy key' => [[$header => 'PUT', $legacy => 'PATCH'], [], [], [], 'PUT'],
            'header wins over _method' => [[$header => 'PUT'], [], $delete, [], 'PUT'],
            'legacy key wins over _method' => [[$legacy => 'PATCH'], [], $delete, [], 'PATCH'],
            'POST _method wins over GET _method' => [[], ['_method' => 'PUT'], $delete, [], 'DELETE'],
            'GET _method' => [[], ['_method' => 'delete'], [], [], 'DELETE'],
            'cookie is ignored' => [[], [], [], $delete, 'POST'],
            'markup in _method' => [[], [], ['_method' => '<script>'], [], 'POST'],
            'unknown verb in _method' => [[], [], ['_method' => 'PURGE'], [], 'POST'],
            'invalid header does not fall back to _method' => [[$header => 'PURGE'], [], $delete, [], 'POST'],
        ];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $get
     * @param array<string, string> $post
     * @param array<string, string> $cookies
     */
    #[DataProvider('overrideProvider')]
    public function testPostMethodOverride(
        array $server,
        array $get,
        array $post,
        array $cookies,
        string $expected
    ): void {
        $request = new Request($get, $post, $cookies, ['REQUEST_METHOD' => 'POST'] + $server);

        $this->assertSame($expected, $request->httpMethod());
    }

    public function testNamedParamCannotOverrideTheMethod(): void
    {
        $request = new Request([], [], [], ['REQUEST_METHOD' => 'POST']);
        $request->paramsNamed()->set('_method', 'DELETE');

        $this->assertSame('POST', $request->httpMethod());
    }

    public function testOverrideStillAppliesOnlyToPost(): void
    {
        $request = new Request(['_method' => 'DELETE'], [], [], [
            'REQUEST_METHOD' => 'GET',
            'HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT',
        ]);

        $this->assertSame('GET', $request->httpMethod());
    }

    // ---------------------------------------------------------------
    // M15: cookies no longer override GET and POST in params()
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    public static function paramOverCookieProvider(): array
    {
        return [
            'GET wins over cookie' => [['role' => 'user'], []],
            'POST wins over cookie' => [[], ['role' => 'user']],
        ];
    }

    /**
     * @param array<string, string> $get
     * @param array<string, string> $post
     */
    #[DataProvider('paramOverCookieProvider')]
    public function testParamWinsOverCookie(array $get, array $post): void
    {
        $request = new Request($get, $post, ['role' => 'admin']);

        $this->assertSame('user', $request->param('role'));
    }

    public function testCookieIsStillReadWhenNoGetOrPostParam(): void
    {
        $request = new Request(['a' => '1'], [], ['session' => 'abc']);

        $this->assertSame('abc', $request->param('session'));
        $this->assertSame(['session' => 'abc', 'a' => '1'], $request->params());
    }

    // ---------------------------------------------------------------
    // M17: markdown() substitutes only real specifiers
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string, array<mixed>, string}>
     */
    public static function markdownArgsProvider(): array
    {
        return [
            'stray percent before a space' => ['discount 50% off', ['x'], 'discount 50% off'],
            'more specifiers than args' => ['100% sure %s and %d', ['a'], '100% sure a and %d'],
            'double percent' => ['%s is 100%%', ['x'], 'x is 100%'],
            'positional' => ['%2$s %1$s', ['a', 'b'], 'b a'],
            'positional does not move the counter' => ['%2$s %s', ['a', 'b'], 'b a'],
            'zero padding and width' => ['[%05d]', [42], '[00042]'],
            'left align' => ['[%-3s]', ['a'], '[a  ]'],
            'plus flag and precision' => ['%+.2f', [2.5], '+2.50'],
            'hex' => ['**%X**', [205], '<strong>CD</strong>'],
            'args are still HTML-encoded' => ['Hi %s', ['<b>'], 'Hi &lt;b&gt;'],
            'string keys are used in order' => ['%s-%s', ['x' => 'a', 'y' => 'b'], 'a-b'],
            'link URL from an arg is scheme-checked' => ['[click](%s)', ['javascript:alert(1)'], 'click'],
            'link URL from an arg keeps its parentheses' => [
                '[wiki](%s)',
                ['https://a.com/Foo_(bar)'],
                '<a href="https://a.com/Foo_(bar)" rel="noopener noreferrer">wiki</a>',
            ],
            'an arg cannot add the URL of a template link' => [
                '[click]%s',
                ['(https://a.com)'],
                '[click](https://a.com)',
            ],
            '%c is HTML-encoded' => ['%c%cb%c', [60, 60, 62], '&lt;&lt;b&gt;'],
            'safe link URL from an arg' => [
                '[click](%s)',
                ['https://a.com/x?y=1&z=2'],
                '<a href="https://a.com/x?y=1&amp;z=2" rel="noopener noreferrer">click</a>',
            ],
            'Markdown in an arg stays text' => [
                '%s',
                ['**b** [x](https://a.com)'],
                '**b** [x](https://a.com)',
            ],
        ];
    }

    /**
     * @param array<mixed> $args
     */
    #[DataProvider('markdownArgsProvider')]
    public function testMarkdownArgs(string $template, array $args, string $expected): void
    {
        $this->assertSame($expected, ServiceProvider::markdown($template, $args));
    }

    public function testMarkdownWithoutArgsLeavesPercentAlone(): void
    {
        $this->assertSame('100%% %s', ServiceProvider::markdown('100%% %s'));
    }

    // ---------------------------------------------------------------
    // L22: an exception thrown by an onError handler
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{bool, int}>
     */
    public static function throwingHandlerProvider(): array
    {
        return [
            'the response becomes a 500' => [false, 500],
            'a locked response is left as the route made it' => [true, 202],
        ];
    }

    /**
     * The handler's exception still leaves dispatch() unchanged (rethrowing is a supported way to
     * hand the error to an outer handler); only the response code changes.
     *
     * @throws Throwable
     */
    #[DataProvider('throwingHandlerProvider')]
    public function testExceptionFromErrorHandlerPropagates(bool $lock, int $expectedCode): void
    {
        $this->router->onError(function (): void {
            throw new LogicException('handler failed');
        });
        $this->router->respond(callback: function (Request $request, Response $response) use ($lock): void {
            if ($lock) {
                $response->code(202);
                $response->lock();
            }
            throw new RuntimeException('route failed');
        });

        try {
            $this->router->dispatch(null, null, false);
            $this->fail('The handler exception must leave dispatch()');
        } catch (LogicException $e) {
            $this->assertSame('handler failed', $e->getMessage());
        }

        $this->assertSame($expectedCode, $this->router->response()->code());
    }

    /**
     * With no error handler, an exception from a route that locked the response gives the
     * UnhandledException, not a LockedResponseException from setting the 500.
     *
     * @throws Throwable
     */
    public function testUnhandledExceptionKeepsALockedResponse(): void
    {
        $this->router->respond(callback: function (Request $request, Response $response): void {
            $response->code(202);
            $response->lock();
            throw new RuntimeException('route failed');
        });

        try {
            $this->router->dispatch(null, null, false);
            $this->fail('UnhandledException expected');
        } catch (UnhandledException $e) {
            $this->assertSame('route failed', $e->getMessage());
        }

        $this->assertSame(202, $this->router->response()->code());
    }

    // ---------------------------------------------------------------
    // L29: isLen() counts characters
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string, int, ?int, bool}>
     */
    public static function lenProvider(): array
    {
        return [
            'one accented char is length 1' => ['é', 1, null, true],
            'one accented char is not length 2' => ['é', 2, null, false],
            'multibyte word in range' => ['naïve', 5, 5, true],
            'emoji is one char' => ["\u{1F600}", 1, null, true],
            'ASCII is unchanged' => ['abc', 3, null, true],
            'ASCII range is unchanged' => ['abcd', 1, 3, false],
        ];
    }

    #[DataProvider('lenProvider')]
    public function testIsLenCountsCharacters(string $str, int $min, ?int $max, bool $valid): void
    {
        $this->assertSame($valid, self::validationPasses(fn() => (new Validator($str))->isLen($min, $max)));
    }

    // ---------------------------------------------------------------
    // L28: response cookies carry SameSite, Lax by default
    // ---------------------------------------------------------------

    /**
     * @throws InvalidArgumentException
     */
    public function testResponseCookieIsLaxByDefault(): void
    {
        $this->assertSame('Lax', (new ResponseCookie('a'))->getSameSite());
        $this->assertSame('Strict', (new ResponseCookie('a', same_site: 'Strict'))->getSameSite());
        $this->assertSame('', (new ResponseCookie('a'))->setSameSite('')->getSameSite());
    }

    /**
     * @throws Throwable
     */
    public function testResponseCookieHelperSetsSameSite(): void
    {
        $response = new Response();
        $response->cookie('a', '1');
        $response->cookie('b', '2', samesite: 'Strict');
        $response->cookies()->set('c', '3');

        $this->assertSame('Lax', $response->cookies()->get('a')->getSameSite());
        $this->assertSame('Strict', $response->cookies()->get('b')->getSameSite());
        $this->assertSame('Lax', $response->cookies()->get('c')->getSameSite());
    }

    /**
     * @throws Throwable
     */
    #[RunInSeparateProcess]
    public function testSentCookieCarriesSameSite(): void
    {
        // CLI headers can only be observed through Xdebug: calibrate first, skip if not recorded.
        header('X-Probe: 1');
        if (!function_exists('xdebug_get_headers') || !in_array('X-Probe: 1', xdebug_get_headers(), true)) {
            $this->markTestSkipped('Sent headers cannot be observed without Xdebug');
        }

        $response = new Response();
        $response->cookie('a', '1', path: '/', httponly: true);
        $response->cookie('b', '2', path: '', samesite: '');
        $response->sendCookies(true);

        $headers = xdebug_get_headers();
        $this->assertContains('Set-Cookie: a=1; path=/; HttpOnly; SameSite=Lax', $headers);
        $this->assertContains('Set-Cookie: b=2', $headers);
    }

    // ---------------------------------------------------------------
    // L31: startSession() with a session that is already active
    // ---------------------------------------------------------------

    #[RunInSeparateProcess]
    public function testStartSessionReturnsTheIdOfAnActiveSession(): void
    {
        $old = error_reporting(E_ALL ^ E_WARNING);
        session_start();
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());

        $this->assertSame(session_id(), (new ServiceProvider())->startSession());

        session_destroy();
        error_reporting($old);
    }

    #[RunInSeparateProcess]
    public function testStartSessionStartsASessionClosedForWriting(): void
    {
        $old = error_reporting(E_ALL ^ E_WARNING);
        session_start();
        $id = session_id();
        session_write_close();
        // The ID survives the close, but the session is no longer active.
        $this->assertSame($id, session_id());
        $this->assertSame(PHP_SESSION_NONE, session_status());

        $this->assertSame($id, (new ServiceProvider())->startSession());
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());

        session_destroy();
        error_reporting($old);
    }

    // ---------------------------------------------------------------
    // L21: two routes with the same name
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testDuplicateRouteNameFailsTheNameLookup(): void
    {
        $this->router->respond('GET', '/users/[i:id]', fn() => 'users')->setName('profile');
        $this->router->respond('GET', '/admin/[i:id]', fn() => 'admin')->setName('profile');

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/1'));
        $this->assertSame('users', $this->router->response()->body());

        $this->expectException(DuplicateRouteNameException::class);
        $this->expectExceptionMessage(
            'Route name "profile" is used by two routes: "/users/[i:id]" and "/admin/[i:id]".'
        );

        $this->router->getPathFor('profile');
    }

    /**
     * Dispatch leaves the name keys alone; routes() builds them.
     *
     * @throws Throwable
     */
    public function testDispatchDoesNotBuildTheRouteNameKeys(): void
    {
        $routes = new RouteCollection();
        $router = new Router(routes: $routes);
        $route = $router->respond('GET', '/users/[i:id]', fn() => 'users')->setName('profile');

        $router->dispatch(MockRequestFactory::create('/users/1'), null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->assertNull($routes->get('profile'));
        $this->assertSame($route, $router->routes()->get('profile'));
    }

    /**
     * @throws Throwable
     */
    public function testRoutesRefusesDuplicateRouteNames(): void
    {
        $this->router->respond('GET', '/users/[i:id]', fn() => 'users')->setName('profile');
        $this->router->respond('GET', '/admin/[i:id]', fn() => 'admin')->setName('profile');

        $this->expectException(DuplicateRouteNameException::class);

        $this->router->routes();
    }

    /**
     * A route named after the name keys were built is keyed at the next lookup.
     *
     * @throws Throwable
     */
    public function testRouteNamedAfterTheNameKeysWereBuiltIsFound(): void
    {
        $route = $this->router->respond('GET', '/users/[i:id]', fn() => 'users');
        $this->router->routes();

        $route->setName('profile');

        $this->assertSame('/users/7', $this->router->getPathFor('profile', ['id' => '7']));
    }

    /**
     * A route renamed after the name keys were built loses its old name.
     *
     * @throws Throwable
     */
    public function testRouteRenamedAfterTheNameKeysWereBuiltLosesItsOldName(): void
    {
        $route = $this->router->respond('GET', '/users/[i:id]', fn() => 'users')->setName('old');
        $this->assertSame('/users/1', $this->router->getPathFor('old', ['id' => '1']));

        $route->setName('new');

        $this->assertSame('/users/2', $this->router->getPathFor('new', ['id' => '2']));
        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('No such route with name: old');
        $this->router->getPathFor('old');
    }

    /**
     * A duplicate made by setName() after the name keys were built is still refused.
     *
     * @throws Throwable
     */
    public function testDuplicateRouteNameSetAfterTheNameKeysWereBuiltIsRefused(): void
    {
        $this->router->respond('GET', '/users/[i:id]', fn() => 'users')->setName('profile');
        $admin = $this->router->respond('GET', '/admin/[i:id]', fn() => 'admin');
        $this->router->routes();

        $admin->setName('profile');

        $this->expectException(DuplicateRouteNameException::class);

        $this->router->getPathFor('profile', ['id' => '1']);
    }

    /**
     * A name taken after the names were prepared is refused at the next prepareNamed().
     *
     * @throws Throwable
     */
    public function testDuplicateRouteNameAddedAfterPreparingIsRefused(): void
    {
        $routes = new RouteCollection();
        $routes->addRoute(new Route(fn() => null, '/a', name: 'x'));
        $routes->prepareNamed();
        $routes->addRoute(new Route(fn() => null, '/b', name: 'x'));

        $this->expectException(DuplicateRouteNameException::class);

        $routes->prepareNamed();
    }

    /**
     * @throws Throwable
     */
    public function testDistinctOrMissingRouteNamesArePrepared(): void
    {
        $same = new Route(fn() => null, '/a', name: 'a');
        $routes = new RouteCollection([
            'one' => $same,
            'two' => $same,
            'three' => new Route(fn() => null, '/b', name: 'b'),
            'four' => new Route(fn() => null, '/c'),
            'five' => new Route(fn() => null, '/c'),
        ]);

        $routes->prepareNamed();

        $this->assertSame($same, $routes->get('a'));
        $this->assertSame('/b', $routes->get('b')->originalPath);
        $this->assertCount(4, $routes->all());
    }

    // ---------------------------------------------------------------
    // L26: the "!*" route path is refused
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testNegatedCatchAllIsRefusedAtRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The route path "!*" never matches a URI; it is not allowed.');

        $this->router->respond('GET', '!*', fn() => null);
    }

    /**
     * The other negated paths are still allowed and still negated.
     *
     * @throws Throwable
     */
    public function testOtherNegatedPathsStillWork(): void
    {
        $this->router->respond('GET', '!/login', function (): void {
            echo '[not-login]';
        });
        $this->router->respond('GET', '*', function (): void {
            echo '[all]';
        });

        $this->assertSame('[all]', $this->dispatchAndReturnOutput(MockRequestFactory::create('/login')));
        $this->assertSame('[not-login][all]', $this->dispatchAndReturnOutput(MockRequestFactory::create('/home')));
    }
}
