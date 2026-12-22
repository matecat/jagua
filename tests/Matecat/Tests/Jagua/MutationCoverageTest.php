<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Exception;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\ResponseCookie;
use Matecat\Jagua\ServiceProvider;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Throwable;

/**
 * Tests written from Infection's escaped mutants.
 *
 * Each test pins a behavior that the suite executed but did not assert, selected
 * because it affects routing, HTTP semantics, error handling, validation or
 * security. Mutants on error-message wording, pure optimizations (index pruning,
 * regex cache, compiler fast path), fluent "return $this" and functions that
 * cannot be observed from the CLI (header(), setcookie(), flush()) are out of scope.
 */
class MutationCoverageTest extends AbstractJaguaTestCase
{
    // ---------------------------------------------------------------
    // Dispatch: HTTP method semantics
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testHeadMatchesRouteDeclaringGetInMethodArray(): void
    {
        $this->router->respond(['GET', 'POST'], '/res', function (): void {
            echo 'res';
        });
        $this->registerHttpErrorEcho();

        // HEAD responses carry no body: the match shows in the status code.
        $this->dispatchAndReturnOutput(MockRequestFactory::create('/res', 'HEAD'));

        $this->assertSame(200, $this->router->response()->code());
    }

    /**
     * @throws Throwable
     */
    public function testHeadDoesNotMatchMethodArrayWithoutGetOrHead(): void
    {
        $this->router->respond(['POST', 'PUT'], '/res', function (): void {
            echo 'res';
        });
        $this->registerHttpErrorEcho();

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/res', 'HEAD'));

        $this->assertSame(405, $this->router->response()->code());
        $this->assertSame('POST, PUT', $this->router->response()->headers()->get('Allow'));
    }

    /**
     * @throws Throwable
     */
    public function testAllowHeaderListsMethodsOfAllRoutesOnThePath(): void
    {
        $this->router->respond('GET', '/res', function (): void {
        });
        $this->router->respond('POST', '/res', function (): void {
        });
        $this->router->respond('GET', '/res', function (): void {
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('405', $this->dispatchAndReturnOutput(MockRequestFactory::create('/res', 'DELETE')));
        $this->assertSame('GET, POST', $this->router->response()->headers()->get('Allow'));
    }

    /**
     * A custom-regex route that does not match the URI must not turn a 404 into a 405.
     *
     * @throws Throwable
     */
    public function testNonMatchingCustomRegexRouteDoesNotCauseMethodNotAllowed(): void
    {
        $this->router->respond('GET', '@^/re$', function (): void {
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/other', 'POST')));
        $this->assertNull($this->router->response()->headers()->get('Allow'));
    }

    // ---------------------------------------------------------------
    // Dispatch: route matching
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testNegatedDynamicRouteDoesNotFireOnMatchingUri(): void
    {
        $this->router->respond(path: '!/users/[i:id]', callback: function (): void {
            echo 'not-user';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/users/5')));
        // A negated route alone does not answer the request
        $this->assertSame('not-user404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/other')));
    }

    /**
     * A static path whose second character is "@" is not a custom regex.
     *
     * @throws Throwable
     */
    public function testStaticPathWithAtSignIsMatchedLiterally(): void
    {
        $this->router->respond(path: '/@me', callback: function (): void {
            echo 'me';
        });
        $this->registerHttpErrorEcho();

        $this->assertSame('me', $this->dispatchAndReturnOutput(MockRequestFactory::create('/@me')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/x@me')));
    }

    /**
     * @throws Throwable
     */
    public function testNamespacedCustomRegexAnchoring(): void
    {
        $this->router->with('/ns', function (): void {
            $this->router->respond(path: '@^/posts$', callback: function (): void {
                echo 'anchored;';
            });
            $this->router->respond(path: '@/tags$', callback: function (): void {
                echo 'floating;';
            });
            $this->router->respond(path: '!@/foo', callback: function (): void {
                echo 'not-foo;';
            });
        });
        $this->registerHttpErrorEcho();

        // "@^..." anchors right after the namespace
        // The negated route is middleware: it runs first
        $this->assertSame('not-foo;anchored;', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/posts')));
        $this->assertSame('not-foo;404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/a/posts')));
        // "@/..." may appear deeper, but the leading "/" of the pattern is kept
        $this->assertSame(
            'not-foo;floating;',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/a/tags'))
        );
        $this->assertSame('not-foo;404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/atags')));
        // "!@/foo" keeps its leading "/" too: "/ns/xfoo" does not match, so the route fires (alone: 404)
        $this->assertSame('not-foo;404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/xfoo')));
        $this->assertSame('404', $this->dispatchAndReturnOutput(MockRequestFactory::create('/ns/foo')));
    }

    /**
     * Named params already on the Request must not leak into a route that captures none.
     *
     * @throws Throwable
     */
    public function testDispatchResetsNamedParamsOfTheRequest(): void
    {
        $this->router->respond(path: '/plain', callback: function (Request $request): void {
            echo var_export($request->param('id'), true);
        });

        $request = MockRequestFactory::create('/plain')->withParamsNamed(['id' => 'stale']);

        $this->assertSame('NULL', $this->dispatchAndReturnOutput($request));
    }

    // ---------------------------------------------------------------
    // Error handling
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testUnhandledExceptionSetsStatus500(): void
    {
        $this->router->respond(callback: function (): void {
            throw new Exception('boom');
        });

        try {
            $this->router->dispatch(MockRequestFactory::create('/'));
            $this->fail('UnhandledException expected');
        } catch (UnhandledException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(500, $this->router->response()->code());
    }

    /**
     * @throws Throwable
     */
    public function testErrorCallbackLocksTheResponse(): void
    {
        $this->router->onError(function (): bool {
            echo 'handled';

            return true;
        });
        $this->router->respond(callback: function (): void {
            throw new Exception('boom');
        });

        $this->assertSame('handled', $this->dispatchAndReturnOutput(MockRequestFactory::create('/')));
        $this->assertTrue($this->router->response()->isLocked());
    }

    /**
     * A string error callback is a redirect target. Error callbacks form a stack, so the
     * last one registered runs, and it is the only one.
     *
     * @throws Throwable
     */
    public function testStringErrorCallbackRedirectsToLastRegisteredTargetAndLocks(): void
    {
        $this->router->onError('/first');
        $this->router->onError('/second');
        $this->router->respond(callback: function (): void {
            throw new Exception('boom');
        });

        $this->dispatchAndReturnOutput(MockRequestFactory::create('/'));

        $this->assertSame(302, $this->router->response()->code());
        $this->assertSame('/second', $this->router->response()->headers()->get('Location'));
        $this->assertTrue($this->router->response()->isLocked());
        $this->assertSame(['info' => ['boom']], $this->router->service()->flashes());

        session_destroy();
    }

    // ---------------------------------------------------------------
    // Request
    // ---------------------------------------------------------------

    public function testMethodOverrideAppliesOnlyToPost(): void
    {
        $get = MockRequestFactory::create('/', 'GET', ['_method' => 'DELETE']);
        $this->assertSame('GET', $get->httpMethod());

        $post = MockRequestFactory::create('/', 'POST', ['_method' => 'delete']);
        $this->assertSame('DELETE', $post->httpMethod());
        $this->assertSame('POST', $post->httpMethod(null, false));
    }

    public function testParamsMaskWithoutNullFillOmitsMissingKeys(): void
    {
        $request = MockRequestFactory::create('/', 'GET', ['a' => '1']);

        $this->assertSame(['a' => '1'], $request->params(['a', 'missing'], false));
        $this->assertSame(['a' => '1', 'missing' => null], $request->params(['a', 'missing']));
    }

    /**
     * @throws \Random\RandomException
     */
    public function testRequestIdIsHashedByDefault(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string)(new Request())->id());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{13}$/', (string)(new Request())->id(false));
    }

    public function testHeadersCollectOnlyHttpAndContentServerKeys(): void
    {
        $request = new Request([], [], [], [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'example.com',
            'CONTENT_TYPE' => 'text/plain',
            'SERVER_NAME' => 'srv',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.1',
        ]);

        $this->assertSame(
            ['Host' => 'example.com', 'Content-Type' => 'text/plain', 'X-Forwarded-For' => '10.0.0.1'],
            $request->headers()->all()
        );
    }

    // ---------------------------------------------------------------
    // Response
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testFileReplacesBodyDetectsMimeTypeAndDisablesCache(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'router');
        $this->assertNotFalse($path);
        file_put_contents($path, "plain text content\n");

        try {
            $response = new Response('previous body');

            ob_start();
            $response->file($path, 'report.txt');
            $output = (string)ob_get_clean();

            $this->assertSame("plain text content\n", $output);
            $this->assertSame('text/plain', $response->headers()->get('Content-Type'));
            $this->assertSame('attachment; filename="report.txt"', $response->headers()->get('Content-Disposition'));
            $this->assertSame('no-cache', $response->headers()->get('Pragma'));
            $this->assertSame('no-store, no-cache', $response->headers()->get('Cache-Control'));
        } finally {
            unlink($path);
        }
    }

    /**
     * @throws Throwable
     */
    public function testCookieDefaults(): void
    {
        $response = new Response();

        $response->cookie('session_like', 'v');
        /** @var ResponseCookie $session */
        $session = $response->cookies()->get('session_like');
        $this->assertSame(0, $session->getExpire());
        $this->assertSame('/', $session->getPath());
        $this->assertFalse($session->getSecure());
        $this->assertFalse($session->getHttpOnly());

        $before = time();
        $response->cookie('persistent', 'v', null);
        /** @var ResponseCookie $persistent */
        $persistent = $response->cookies()->get('persistent');
        $thirtyDays = 3600 * 24 * 30;
        $this->assertGreaterThanOrEqual($before + $thirtyDays, $persistent->getExpire());
        $this->assertLessThanOrEqual(time() + $thirtyDays, $persistent->getExpire());

        $bare = new ResponseCookie('bare');
        $this->assertSame(0, $bare->getExpire());
        $this->assertFalse($bare->getSecure());
        $this->assertFalse($bare->getHttpOnly());

        // An explicit null "secure" flag means "not secure"
        $response->cookie('null_secure', 'v', 0, '/', null, null);
        /** @var ResponseCookie $nullSecure */
        $nullSecure = $response->cookies()->get('null_secure');
        $this->assertFalse($nullSecure->getSecure());
    }

    /**
     * @throws Throwable
     */
    public function testRedirectDefaultsTo302(): void
    {
        $response = new Response();
        $response->redirect('/target');

        $this->assertSame(302, $response->code());
    }

    // ---------------------------------------------------------------
    // markdown(): XSS hardening
    // ---------------------------------------------------------------

    public function testMarkdownBlocksDangerousSchemesCaseInsensitively(): void
    {
        $this->assertSame('x', ServiceProvider::markdown('[x](JavaScript:void0)'));
        $this->assertSame('x', ServiceProvider::markdown('[x](DATA:text/html,hi)'));
    }

    public function testMarkdownAllowsSchemeNameInsideSafeUrl(): void
    {
        $this->assertSame(
            '<a href="https://example.com/?q=javascript:1" rel="noopener noreferrer">x</a>',
            ServiceProvider::markdown('[x](https://example.com/?q=javascript:1)')
        );
    }

    public function testMarkdownEscapesArguments(): void
    {
        $this->assertSame(
            'Hi &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;',
            ServiceProvider::markdown('Hi %s', ['<script>alert("x")</script>'])
        );
    }

    // ---------------------------------------------------------------
    // Validation
    // ---------------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testIsNullAcceptsEmptyAndMissingValues(): void
    {
        $this->router->respond(callback: function (Request $_request, Response $_response, ServiceProvider $service): void {
            $service->validateParam('empty')->isNull();
            $service->validateParam('missing')->isNull();
            echo 'valid';
        });

        $this->assertSame(
            'valid',
            $this->dispatchAndReturnOutput(MockRequestFactory::create('/', 'GET', ['empty' => '']))
        );
    }
}
