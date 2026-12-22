<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/jagua
 * @license         MIT
 */

namespace Matecat\Jagua\Tests;

use ArrayObject;
use Exception;
use Matecat\Jagua\App;
use Matecat\Jagua\Exceptions\DispatchHaltedException;
use Matecat\Jagua\Exceptions\DuplicateServiceException;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\HttpMethod;
use Matecat\Jagua\Router;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\ServiceProvider;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Matecat\Jagua\Tests\Mocks\TestClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Error;
use InvalidArgumentException;
use RuntimeException;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use stdClass;

/**
 * RoutingTest
 */
class RoutingTest extends \Matecat\Jagua\Tests\AbstractJaguaTestCase
{

    /**
     * @throws InvalidArgumentException
     */
    public function testBasic(): void
    {
        $this->expectOutputString('x');

        $this->router->respond(
            path: '/',
            callback: function () {
                echo 'x';
            }
        );
        $this->router->respond(
            path: '/something',
            callback: function () {
                echo 'y';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create()
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testCallable(): void
    {
        $this->expectOutputString('okok');

        $this->router->respond(path: '/', callback: [TestClass::class, 'get']);
        $this->router->respond(path: '/string', callback: TestClass::class . '::get');

        $this->router->dispatch(
            MockRequestFactory::create()
        );
        $this->router->dispatch(
            MockRequestFactory::create('/string')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testCallbackArguments(): void
    {
        // Create expected objects
        $expected_objects = [
            'request' => null,
            'response' => null,
            'service' => null,
            'app' => null,
            'router' => null,
        ];
        $num_of_args = 0;

        $this->router->respond(
            callback: function ($a, $b, $c, $d, $e) use (&$expected_objects, &$num_of_args) {
                $num_of_args = func_num_args();
                $expected_objects['request'] = $a;
                $expected_objects['response'] = $b;
                $expected_objects['service'] = $c;
                $expected_objects['app'] = $d;
                $expected_objects['router'] = $e;
            }
        );

        $this->router->dispatch();

        $this->assertSame(5, $num_of_args);
        $this->assertTrue($expected_objects['request'] instanceof Request);
        $this->assertTrue($expected_objects['response'] instanceof Response);
        $this->assertTrue($expected_objects['service'] instanceof ServiceProvider);
        $this->assertTrue($expected_objects['app'] instanceof App);
        $this->assertTrue($expected_objects['router'] instanceof Router);

        $this->assertSame($expected_objects['request'], $this->router->request());
        $this->assertSame($expected_objects['response'], $this->router->response());
        $this->assertSame($expected_objects['service'], $this->router->service());
        $this->assertSame($expected_objects['app'], $this->router->app());
        $this->assertSame($expected_objects['router'], $this->router);
    }

    /**
     * @throws InvalidArgumentException
     * @throws DuplicateServiceException
     */
    public function testAppReference(): void
    {
        $this->expectOutputString('ab');

        // App is final and has no properties of its own: the callbacks share their state through a service
        $router_one = new App();
        $router_one->register('state', static fn(): stdClass => (object)['value' => '']);

        $router = new Router(null, $router_one);
        $router->respond(
            path: '*',
            callback: function ($request, $response, $service, $app) {
                $app->state->value = 'a';
            }
        );
        $router->respond(
            path: '*',
            callback: function ($request, $response, $service, $app) {
                $app->state->value .= 'b';
            }
        );
        $router->respond(
            path: '/',
            callback: function ($request, $response, $service, $app) {
                print $app->state->value;
            }
        );

        $router->dispatch(
            MockRequestFactory::create()
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchOutput(): void
    {
        $expected_output = [
            'returned1' => 'alright!',
            'returned2' => 'woot!',
        ];

        $this->router->respond(
            callback: function () use ($expected_output) {
                return $expected_output['returned1'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                return $expected_output['returned2'];
            }
        );

        $this->router->dispatch();

        // Expect our output to match our ECHO'd output
        $this->expectOutputString(
            $expected_output['returned1'] . $expected_output['returned2']
        );

        // Make sure our response body matches the concatenation of what we returned in each callback
        $this->assertSame(
            $expected_output['returned1'] . $expected_output['returned2'],
            $this->router->response()->body()
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchOutputNotSent(): void
    {
        $this->router->respond(
            callback: function () {
                return 'test output';
            }
        );

        $this->router->dispatch(null, null, false);

        $this->expectOutputString('');

        $this->assertSame(
            'test output',
            $this->router->response()->body()
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchOutputCaptured(): void
    {
        $expected_output = [
            'echoed' => 'yup',
            'returned' => 'nope',
        ];

        $this->router->respond(
            callback: function () use ($expected_output) {
                echo $expected_output['echoed'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                return $expected_output['returned'];
            }
        );

        $output = $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_RETURN);

        // Make sure nothing actually printed to the screen
        $this->expectOutputString('');

        // Make sure our returned output matches what we ECHO'd
        $this->assertSame($expected_output['echoed'], $output);

        // Make sure our response body matches what we returned
        $this->assertSame($expected_output['returned'], $this->router->response()->body());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchOutputReplaced(): void
    {
        $expected_output = [
            'echoed' => 'yup',
            'returned' => 'nope',
        ];

        $this->router->respond(
            callback: function () use ($expected_output) {
                echo $expected_output['echoed'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                return $expected_output['returned'];
            }
        );

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_REPLACE);

        // Make sure nothing actually printed to the screen
        $this->expectOutputString('');

        // Make sure our response body matches what we echoed
        $this->assertSame($expected_output['echoed'], $this->router->response()->body());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchOutputPrepended(): void
    {
        $expected_output = [
            'echoed' => 'yup',
            'returned' => 'nope',
            'echoed2' => 'sure',
        ];

        $this->router->respond(
            callback: function () use ($expected_output) {
                echo $expected_output['echoed'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                return $expected_output['returned'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                echo $expected_output['echoed2'];
            }
        );

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_PREPEND);

        // Make sure nothing actually printed to the screen
        $this->expectOutputString('');

        // Make sure our response body matches what we echoed
        $this->assertSame(
            $expected_output['echoed'] . $expected_output['echoed2'] . $expected_output['returned'],
            $this->router->response()->body()
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchOutputAppended(): void
    {
        $expected_output = [
            'echoed' => 'yup',
            'returned' => 'nope',
            'echoed2' => 'sure',
        ];

        $this->router->respond(
            callback: function () use ($expected_output) {
                echo $expected_output['echoed'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                return $expected_output['returned'];
            }
        );
        $this->router->respond(
            callback: function () use ($expected_output) {
                echo $expected_output['echoed2'];
            }
        );

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_APPEND);

        // Make sure nothing actually printed to the screen
        $this->expectOutputString('');

        // Make sure our response body matches what we echoed
        $this->assertSame(
            $expected_output['returned'] . $expected_output['echoed'] . $expected_output['echoed2'],
            $this->router->response()->body()
        );
    }

    /**
     * @throws Throwable
     */
    public function testDispatchWithoutACaptureModePrependsTheOutputToTheBody(): void
    {
        $this->router->respond(callback: function () {
            echo 'echoed;';
        });
        $this->router->respond(callback: function () {
            return 'body;';
        });

        $this->router->dispatch(null, null, false);

        $this->expectOutputString('');
        $this->assertSame('echoed;body;', $this->router->response()->body());
    }

    /**
     * @return array<string, array{string, int, int, string, string}> request method, capture mode, buffers the
     *     route runs in, output sent, body of the response
     */
    public static function dispatchBufferProvider(): array
    {
        return [
            'no capture' => ['GET', Router::DISPATCH_NO_CAPTURE, 0, 'echoed;body;', 'body;'],
            'prepend' => ['GET', Router::DISPATCH_CAPTURE_AND_PREPEND, 1, 'echoed;body;', 'echoed;body;'],
            'unknown mode' => ['GET', 99, 1, 'echoed;body;', 'echoed;body;'],
            'no capture, HEAD' => ['HEAD', Router::DISPATCH_NO_CAPTURE, 1, '', ''],
        ];
    }

    /**
     * When dispatch() sends the response, only the default mode on a request that is not HEAD opens no
     * output buffer: what a route writes with echo goes out at once, before the response. Any other
     * dispatch keeps the output in a buffer, and a HEAD request drops it
     *
     * @throws Throwable
     */
    #[DataProvider('dispatchBufferProvider')]
    public function testOnlyTheDefaultModeOnARequestThatIsNotHeadSendsTheOutputWithoutABuffer(
        string $method,
        int $capture,
        int $buffers,
        string $output,
        string $body
    ): void {
        $level = ob_get_level();
        $levelInRoute = null;
        $this->router->respond(callback: function () use (&$levelInRoute) {
            $levelInRoute = ob_get_level();
            echo 'echoed;';

            return 'body;';
        });

        $this->expectOutputString($output);
        $this->router->dispatch(MockRequestFactory::create('/', $method), null, true, $capture);

        $this->assertSame($level + $buffers, $levelInRoute);
        $this->assertSame($body, $this->router->response()->body());
    }

    /**
     * Without a capture mode, the output of an after dispatch callback goes out at once too, after the output
     * of the route and before the body of the response
     *
     * @throws Throwable
     */
    public function testTheAfterDispatchOutputOfADispatchWithoutACaptureModeGoesOutBeforeTheBody(): void
    {
        $level = ob_get_level();
        $levelInCallback = null;
        $this->router->respond(callback: function () {
            echo 'route;';

            return 'body;';
        });
        $this->router->afterDispatch(function () use (&$levelInCallback) {
            $levelInCallback = ob_get_level();
            echo 'after;';
        });

        $this->expectOutputString('route;after;body;');
        $this->router->dispatch();

        $this->assertSame($level, $levelInCallback);
        $this->assertSame('body;', $this->router->response()->body());
    }

    /**
     * @return array<string, array{int, string}> capture mode, output sent
     */
    public static function exceptionOutputProvider(): array
    {
        return [
            'no capture' => [Router::DISPATCH_NO_CAPTURE, 'partial;'],
            'prepend' => [Router::DISPATCH_CAPTURE_AND_PREPEND, ''],
        ];
    }

    /**
     * An exception that leaves dispatch() discards the output of the route when a buffer holds it. Without a
     * buffer the output has gone out already
     *
     * @throws Throwable
     */
    #[DataProvider('exceptionOutputProvider')]
    public function testAnExceptionLeavingDispatchDiscardsOnlyTheBufferedOutput(int $capture, string $output): void
    {
        $level = ob_get_level();
        $this->router->respond(callback: function () {
            echo 'partial;';
            throw new RuntimeException('failed');
        });

        $this->expectOutputString($output);
        try {
            $this->router->dispatch(null, null, true, $capture);
            $this->fail('The exception should leave dispatch()');
        } catch (RuntimeException $e) {
            $this->assertSame('failed', $e->getMessage());
            $this->assertSame($level, ob_get_level());
        }
    }

    /**
     * @return array<string, array{int, string, ?string}> capture mode, body, value returned by dispatch()
     */
    public static function captureModesProvider(): array
    {
        return [
            'no capture' => [Router::DISPATCH_NO_CAPTURE, 'outer;inner;body;', null],
            'return' => [Router::DISPATCH_CAPTURE_AND_RETURN, 'body;', 'outer;inner;'],
            'replace' => [Router::DISPATCH_CAPTURE_AND_REPLACE, 'outer;inner;', null],
            'prepend' => [Router::DISPATCH_CAPTURE_AND_PREPEND, 'outer;inner;body;', null],
            'append' => [Router::DISPATCH_CAPTURE_AND_APPEND, 'body;outer;inner;', null],
            'unknown' => [99, 'outer;inner;body;', null],
        ];
    }

    /**
     * A route that leaves its own output buffer open: every capture mode keeps the output of
     * both buffers, in the order it was written
     *
     * @throws Throwable
     */
    #[DataProvider('captureModesProvider')]
    public function testEveryCaptureModeKeepsTheOutputOfNestedBuffersInOrder(
        int $capture,
        string $body,
        ?string $returned
    ): void {
        $this->router->respond(callback: function () {
            echo 'outer;';
            ob_start();
            echo 'inner;';

            return 'body;';
        });

        $output = $this->router->dispatch(null, null, false, $capture);

        $this->expectOutputString('');
        $this->assertSame($returned, $output);
        $this->assertSame($body, $this->router->response()->body());
    }

    /**
     * @throws Throwable
     */
    public function testALockedResponseGetsTheOutputAfterItsBody(): void
    {
        $this->router->respond(callback: function (Request $request, Response $response) {
            $response->body('body;');
            echo 'echoed;';
            $response->lock();
        });

        $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_PREPEND);

        // The output can no longer join the body: it is written after the response is sent
        $this->expectOutputString('body;echoed;');
    }

    /**
     * @throws Throwable
     */
    public function testCaptureAndReturnRunsTheAfterDispatchCallbacksAndSendsNothing(): void
    {
        $this->router->respond(callback: function () {
            echo 'echoed;';
        });
        $afterDispatchRan = false;
        $this->router->afterDispatch(function () use (&$afterDispatchRan): void {
            $afterDispatchRan = true;
        });

        $output = $this->router->dispatch(null, null, true, Router::DISPATCH_CAPTURE_AND_RETURN);

        $this->expectOutputString('');
        $this->assertSame('echoed;', $output);
        $this->assertTrue($afterDispatchRan);
        $this->assertFalse($this->router->response()->isSent());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchResponseReplaced(): void
    {
        $expected_body = 'You SHOULD see this';
        $expected_code = 201;

        $expected_append = ' and this is appended';

        $this->router->respond(
            path: '*',
            callback: function ($request, $response) {
                // Set our response code
                $response->code(569);

                return 'This should disappear';
            }
        );
        $this->router->respond(
            path: '/',
            callback: function () use ($expected_body, $expected_code) {
                return new Response($expected_body, $expected_code);
            }
        );
        // Code that runs after the route goes in afterDispatch(): it sees the replacing response
        $this->router->afterDispatch(function (Router $router) use ($expected_append) {
            $router->response()->append($expected_append);
        });

        $this->router->dispatch(null, null, false, Router::DISPATCH_CAPTURE_AND_RETURN);

        // The middleware runs first and writes to the first response; the route then replaces it,
        // so the code 569 does not survive
        $this->assertSame(
            $expected_body . $expected_append,
            $this->router->response()->body()
        );
        $this->assertSame(
            $expected_code,
            $this->router->response()->code()
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testCatchallImplicit(): void
    {
        $this->expectOutputString('b');

        $this->router->respond(
            path: '/one',
            callback: function () {
                echo 'a';
            }
        );
        $this->router->respond(
            callback: function () {
                echo 'b';
            }
        );
        $this->router->respond(
            path: '/two',
            callback: function () {
            }
        );
        $this->router->respond(
            path: '/three',
            callback: function () {
                echo 'c';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/two')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testCatchallAsterisk(): void
    {
        $this->expectOutputString('b');

        $this->router->respond(
            path: '/one',
            callback: function () {
                echo 'a';
            }
        );
        $this->router->respond(
            path: '*',
            callback: function () {
                echo 'b';
            }
        );
        $this->router->respond(
            path: '/two',
            callback: function () {
            }
        );
        $this->router->respond(
            path: '/three',
            callback: function () {
                echo 'c';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/two')
        );
    }

    /**
     * A catch-all registered BEFORE concrete routes runs first: middleware runs
     * before every other route.
     *
     * @throws InvalidArgumentException
     */
    public function testCatchallRegisteredFirstRunsBeforeConcreteRoute(): void
    {
        $this->expectOutputString('AB');

        $this->router->respond(
            callback: function () {
                echo 'A';
            }
        );
        $this->router->respond(
            method: 'GET',
            path: '/two',
            callback: function () {
                echo 'B';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/two')
        );
    }

    /**
     * The converse: a catch-all registered AFTER a concrete route still runs
     * first, wherever it is registered.
     *
     * @throws InvalidArgumentException
     */
    public function testCatchallRegisteredLastRunsBeforeConcreteRoute(): void
    {
        // Middleware runs before every other route, wherever it is registered
        $this->expectOutputString('AB');

        $this->router->respond(
            method: 'GET',
            path: '/two',
            callback: function () {
                echo 'B';
            }
        );
        $this->router->respond(
            callback: function () {
                echo 'A';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/two')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testCatchallImplicitTriggers404(): void
    {
        $this->expectOutputString("b404\n");

        $this->router->onHttpError(
            function ($code) {
                if (404 === $code) {
                    echo "404\n";
                }
            }
        );

        $this->router->respond(
            callback: function () {
                echo 'b';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testRegex(): void
    {
        $this->expectOutputString('zz');

        $this->router->respond(
            path: '@/bar',
            callback: function () {
                echo 'z';
            }
        );

        $this->router->respond(
            path: '@/[0-9]s',
            callback: function () {
                echo 'z';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/bar')
        );
        $this->router->dispatch(
            MockRequestFactory::create('/8s')
        );
        $this->router->dispatch(
            MockRequestFactory::create('/88s')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testRegexNegate(): void
    {
        $this->expectOutputString("y");

        $this->router->respond(
            path: '!@/foo',
            callback: function () {
                echo 'y';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/bar')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testNormalNegate(): void
    {
        $this->expectOutputString('');

        $this->router->respond(
            path: '!/foo',
            callback: function () {
                echo 'y';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/foo')
        );
    }

    /**
     * @throws InvalidCallableException
     */
    public function testNamespaceNegate(): void
    {
        $this->expectOutputString('');

        $this->router->with(
            '/test/namespace',
            function (): void {
                $this->router->respond(
                    path: '!/foo',
                    callback: function () {
                        echo 'y';
                    }
                );
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/test/namespace/foo')
        );
    }

    /**
     * @throws InvalidCallableException
     */
    public function testNamespaceRegexNegate(): void
    {
        $this->expectOutputString("y");

        $this->router->with(
            '/test/namespace',
            function (): void {
                $this->router->respond(
                    path: '!@/foo',
                    callback: function () {
                        echo 'y';
                    }
                );
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/bar')
        );
    }

    /**
     * @throws InvalidCallableException
     */
    public function testNamespaceDynamic(): void
    {
        $this->expectOutputString('y');

        $this->router->with(
            '/test/[:foo]/namespace',
            function (): void {
                $this->router->respond(
                    path: '/bar',
                    callback: function () {
                        echo 'y';
                    }
                );
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/test/123/namespace/bar')
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function test404(): void
    {
        $this->expectOutputString("404\n");

        $this->router->onHttpError(
            function ($code) {
                if (404 === $code) {
                    echo "404\n";
                }
            }
        );

        $this->router->respond(
            path: '/',
            callback: function () {
                echo 'a';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/foo')
        );

        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParamsBasic(): void
    {
        $this->expectOutputString('blue');

        $this->router->respond(
            path: '/[:color]',
            callback: function ($request) {
                echo $request->param('color');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/blue')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParamsIntegerSuccess(): void
    {
        $this->expectOutputString("string(3) \"987\"");

        $this->router->respond(
            path: '/[i:age]',
            callback: function ($request) {
                $age = $request->param('age');

                printf('%s(%d) "%s"', gettype($age), strlen($age), $age);
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/987')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParamsIntegerFail(): void
    {
        $this->expectOutputString('404 Code');

        $this->router->onHttpError(
            function ($code) {
                if (404 === $code) {
                    echo '404 Code';
                }
            }
        );

        $this->router->respond(
            path: '/[i:age]',
            callback: function ($request) {
                echo $request->param('age');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/blue')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParamsAlphaNum(): void
    {
        $this->router->respond(
            path: '/[a:audible]',
            callback: function ($request) {
                echo $request->param('audible');
            }
        );


        $this->assertSame(
            'blue42',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/blue42')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/texas-29')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/texas29!')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParamsHex(): void
    {
        $this->router->respond(
            path: '/[h:hexcolor]',
            callback: function ($request) {
                echo $request->param('hexcolor');
            }
        );


        $this->assertSame(
            '00f',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/00f')
            )
        );
        $this->assertSame(
            'abc123',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/abc123')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/876zih')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/00g')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/hi23')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testParamsSlug(): void
    {
        $this->router->respond(
            path: '/[s:slug_name]',
            callback: function ($request) {
                echo $request->param('slug_name');
            }
        );


        $this->assertSame(
            'dog-thing',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/dog-thing')
            )
        );
        $this->assertSame(
            'a_badass_slug',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/a_badass_slug')
            )
        );
        $this->assertSame(
            'AN_UPERCASE_SLUG',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/AN_UPERCASE_SLUG')
            )
        );
        $this->assertSame(
            'sample-wordpress-like-post-slug-based-on-the-title-2013-edition',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/sample-wordpress-like-post-slug-based-on-the-title-2013-edition')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/%!@#')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/')
            )
        );
        $this->assertSame(
            '',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/dog-%thing')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPathParamsAreUrlDecoded(): void
    {
        $this->router->respond(
            path: '/[:test]',
            callback: function ($request) {
                echo $request->param('test');
            }
        );

        $this->assertSame(
            'Knife Party',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/Knife%20Party')
            )
        );

        $this->assertSame(
            'and/or',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/and%2For')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPathParamsAreUrlDecodedToRFC3986Spec(): void
    {
        $this->router->respond(
            path: '/[:test]',
            callback: function ($request) {
                echo $request->param('test');
            }
        );

        $this->assertNotSame(
            'Knife Party',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/Knife+Party')
            )
        );

        $this->assertSame(
            'Knife+Party',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/Knife+Party')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function test404TriggersOnce(): void
    {
        $this->expectOutputString('d404 Code');

        $this->router->onHttpError(
            function ($code) {
                if (404 === $code) {
                    echo '404 Code';
                }
            }
        );

        $this->router->respond(
            callback: function () {
                echo "d";
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/notroute')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function test404RouteDefinitionOrderDoesntEffectWhen404HandlersCalled(): void
    {
        $this->expectOutputString('onetwo404 Code');

        $this->router->respond(
            callback: function () {
                echo 'one';
            }
        );
        $this->router->onHttpError(
            function () {
                echo '404 Code';
            }
        );
        $this->router->respond(
            callback: function () {
                echo 'two';
            }
        );

        // Ignore our deprecation error
        $old_error_val = error_reporting();
        error_reporting(E_ALL ^ E_USER_DEPRECATED);

        $this->router->dispatch(
            MockRequestFactory::create('/notroute')
        );

        error_reporting($old_error_val);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testMethodCatchAll(): void
    {
        $this->router->respond(
            'POST',
            null,
            function ($request) {
                echo 'yup!';
            }
        );
        $this->router->respond(
            'POST',
            '*',
            function ($request) {
                echo '1';
            }
        );
        $this->router->respond(
            'POST',
            '/',
            function ($request) {
                echo '2';
            }
        );
        $this->router->respond(
            callback: function ($request) {
                echo '3';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'POST')
        );

        $outputString = $this->getActualOutputForAssertion();
        $this->assertStringContainsString('yup!', $outputString);
        $this->assertStringContainsString('1', $outputString);
        $this->assertStringContainsString('2', $outputString);
        $this->assertStringContainsString('3', $outputString);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testLazyTrailingMatch(): void
    {
        $this->expectOutputString('this-is-a-title-123');

        $this->router->respond(
            path: '/posts/[*:title][i:id]',
            callback: function ($request) {
                echo $request->param('title')
                    . $request->param('id');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/posts/this-is-a-title-123')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testFormatMatch(): void
    {
        $this->expectOutputString('xml');

        $this->router->respond(
            path: '/output.[xml|json:format]',
            callback: function ($request) {
                echo $request->param('format');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/output.xml')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testDotSeparator(): void
    {
        $this->expectOutputString('matchA:slug=ABCD_E--matchB:slug=ABCD_E--');

        $this->router->respond(
            path: '/[*:cpath]/[:slug].[:format]',
            callback: function ($rq, $rs, $service, $app, $router) {
                echo 'matchA:slug=' . $rq->param("slug") . '--';
                $router->skipThis();
            }
        );
        $this->router->respond(
            path: '/[*:cpath]/[:slug].[:format]?',
            callback: function ($rq) {
                echo 'matchB:slug=' . $rq->param("slug") . '--';
            }
        );
        $this->router->respond(
            path: '/[*:cpath]/[a:slug].[:format]?',
            callback: function ($rq) {
                echo 'matchC:slug=' . $rq->param("slug") . '--';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create("/category1/categoryX/ABCD_E.php")
        );

        $this->assertSame(
            'matchA:slug=ABCD_E--matchB:slug=ABCD_E--',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/category1/categoryX/ABCD_E.php')
            )
        );
        $this->assertSame(
            'matchB:slug=ABCD_E--',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/category1/categoryX/ABCD_E')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testControllerActionStyleRouteMatch(): void
    {
        $this->expectOutputString('donkey-kick');

        $this->router->respond(
            path: '/[:controller]?/[:action]?',
            callback: function ($request) {
                echo $request->param('controller')
                    . '-' . $request->param('action');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/donkey/kick')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testRespondArgumentOrder(): void
    {
        $this->router->respond(
            callback: function () {
                echo 'a';
            }
        );
        $this->router->respond(
            path: null,
            callback: function () {
                echo 'b';
            }
        );
        $this->router->respond(
            path: '/endpoint',
            callback: function () {
                echo 'c';
            }
        );
        $this->router->respond(
            'GET',
            null,
            function () {
                echo 'd';
            }
        );
        $this->router->respond(
            ['GET', 'POST'],
            null,
            function () {
                echo 'e';
            }
        );
        $this->router->respond(
            ['GET', 'POST'],
            '/other-endpoint',
            function () {
                echo 'f';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/endpoint')
        );
        $this->router->dispatch(
            MockRequestFactory::create('/other-endpoint')
        );

        $outputString = $this->getActualOutputForAssertion();
        $this->assertStringContainsString('a', $outputString);
        $this->assertStringContainsString('b', $outputString);
        $this->assertStringContainsString('c', $outputString);
        $this->assertStringContainsString('d', $outputString);
        $this->assertStringContainsString('e', $outputString);
        $this->assertStringContainsString('f', $outputString);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testTrailingMatch(): void
    {
        $this->router->respond(
            path: '/?[*:trailing]/dog/?',
            callback: function ($request) {
                echo 'yup';
            }
        );


        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/cat/dog')
            )
        );
        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/cat/cheese/dog')
            )
        );
        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/cat/ball/cheese/dog/')
            )
        );
        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/cat/ball/cheese/dog')
            )
        );
        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('cat/ball/cheese/dog/')
            )
        );
        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('cat/ball/cheese/dog')
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testTrailingPossessiveMatch(): void
    {
        $this->router->respond(
            path: '/sub-dir/[**:trailing]',
            callback: function ($request) {
                echo 'yup';
            }
        );


        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/sub-dir/dog')
            )
        );

        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/sub-dir/cheese/dog')
            )
        );

        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/sub-dir/ball/cheese/dog/')
            )
        );

        $this->assertSame(
            'yup',
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create('/sub-dir/ball/cheese/dog')
            )
        );
    }

    /**
     * @throws InvalidCallableException
     */
    public function testNSDispatch(): void
    {
        $this->router->with(
            '/u',
            function ($router) {
                $router->respond(
                    'GET',
                    '/?',
                    function ($request, $response) {
                        echo "slash";
                    }
                );
                $router->respond(
                    'GET',
                    '/[:id]',
                    function ($request, $response) {
                        echo "id";
                    }
                );
            }
        );

        $this->router->onHttpError(
            function ($code) {
                if (404 === $code) {
                    echo "404";
                }
            }
        );


        $this->assertSame(
            "slash",
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create("/u")
            )
        );
        $this->assertSame(
            "slash",
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create("/u/")
            )
        );
        $this->assertSame(
            "id",
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create("/u/35")
            )
        );
        $this->assertSame(
            "404",
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create("/35")
            )
        );
    }

    /**
     * @throws InvalidCallableException
     */
    public function testNSDispatchStaticRoute(): void
    {
        $this->router->with(
            '/u',
            function ($router) {
                $router->respond(
                    'GET',
                    '/foobar',
                    function ($request, $response) {
                        echo "slash";
                    }
                );
            }
        );

        $this->assertSame(
            "slash",
            $this->dispatchAndReturnOutput(
                MockRequestFactory::create("/u/foobar")
            )
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testNSDispatchExternal(): void
    {
        $ext_namespaces = $this->loadExternalRoutes();

        $this->router->respond(
            path: '404',
            callback: function ($request, $response) {
                echo "404";
            }
        );

        foreach ($ext_namespaces as $namespace) {
            $this->assertSame(
                'yup',
                $this->dispatchAndReturnOutput(
                    MockRequestFactory::create($namespace . '/')
                )
            );

            $this->assertSame(
                'yup',
                $this->dispatchAndReturnOutput(
                    MockRequestFactory::create($namespace . '/testing/')
                )
            );
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testNSDispatchExternalRerequired(): void
    {
        $ext_namespaces = $this->loadExternalRoutes();

        $this->router->respond(
            path: '404',
            callback: function ($request, $response) {
                echo "404";
            }
        );

        foreach ($ext_namespaces as $namespace) {
            $this->assertSame(
                'yup',
                $this->dispatchAndReturnOutput(
                    MockRequestFactory::create($namespace . '/')
                )
            );

            $this->assertSame(
                'yup',
                $this->dispatchAndReturnOutput(
                    MockRequestFactory::create($namespace . '/testing/')
                )
            );
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function test405DefaultRequest(): void
    {
        $this->router->respond(
            ['GET', 'POST'],
            '/',
            function () {
                echo 'fail';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'DELETE')
        );

        $this->assertEquals('405 Method Not Allowed', $this->router->response()->status()->getFormattedString());
        $this->assertEquals('GET, POST', $this->router->response()->headers()->get('Allow'));
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testNo405OnNonMatchRoutes(): void
    {
        $this->router->respond(
            ['GET', 'POST'],
            null,
            function () {
                echo 'this shouldn\'t cause a 405 since this route doesn\'t count as a match anyway';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'DELETE')
        );

        $this->assertEquals(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function test405Routes(): void
    {
        $result_array = [];

        $this->expectOutputString('_,onHttpError:405');

        $this->router->respond(
            callback: function () {
                echo '_';
            }
        );
        $this->router->respond(
            'GET',
            '/sure',
            function () {
                echo 'fail';
            }
        );
        $this->router->respond(
            ['GET', 'POST'],
            '/sure',
            function () {
                echo 'fail';
            }
        );

        $this->router->onHttpError(
            function (int $exception_code, Router $router, HttpException $e) use (&$result_array) {
                $result_array = $e->getAllowedMethods();
                echo ',onHttpError:' . $exception_code;
            }
        );

        // Ignore our deprecation error
        $old_error_val = error_reporting();
        error_reporting(E_ALL ^ E_USER_DEPRECATED);

        $this->router->dispatch(
            MockRequestFactory::create('/sure', 'DELETE')
        );

        error_reporting($old_error_val);

        $this->assertSame(['GET', 'POST'], $result_array);
        $this->assertSame('GET, POST', $this->router->response()->headers()->get('Allow'));
        $this->assertSame(405, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function test405ErrorHandler(): void
    {
        $result_array = [];

        $this->expectOutputString('_');

        $this->router->respond(
            callback: function () {
                echo '_';
            }
        );
        $this->router->respond(
            'GET',
            '/sure',
            function () {
                echo 'fail';
            }
        );
        $this->router->respond(
            ['GET', 'POST'],
            '/sure',
            function () {
                echo 'fail';
            }
        );
        $this->router->onHttpError(
            function ($code, $router, $exception) use (&$result_array) {
                $result_array = $exception->getAllowedMethods();
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/sure', 'DELETE')
        );

        $this->assertSame(['GET', 'POST'], $result_array);
        $this->assertSame('GET, POST', $this->router->response()->headers()->get('Allow'));
        $this->assertSame(405, $this->router->response()->code());
    }

    /**
     * A route that skipThis() gives up the request: its method is not one the URI allows
     *
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function test405LeavesOutTheMethodOfARouteThatSkips(): void
    {
        $allowed = null;
        $this->router->respond('GET', '/sure', function () {
        });
        $this->router->respond('DELETE', '/sure', function ($request, $response, $service, $app, Router $router) {
            $router->skipThis();
        });
        $this->router->onHttpError(function (int $code, Router $router, HttpExceptionInterface $e) use (&$allowed) {
            $allowed = $e->getAllowedMethods();
        });

        $this->router->dispatch(MockRequestFactory::create('/sure', 'DELETE'));

        $this->assertSame(['GET'], $allowed);
        $this->assertSame('GET', $this->router->response()->headers()->get('Allow'));
        $this->assertSame(405, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function test404ExceptionAllowsNoMethod(): void
    {
        $allowed = null;
        $this->router->respond('GET', '/sure', function () {
        });
        $this->router->onHttpError(function (int $code, Router $router, HttpExceptionInterface $e) use (&$allowed) {
            $allowed = $e->getAllowedMethods();
        });

        $this->router->dispatch(MockRequestFactory::create('/nope', 'GET'));

        $this->assertSame([], $allowed);
        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOptionsDefaultRequest(): void
    {
        $this->router->respond(
            callback: function ($request, $response) {
                $response->code(200);
            }
        );
        $this->router->respond(
            ['GET', 'POST'],
            '/',
            function () {
                echo 'fail';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'OPTIONS')
        );

        $this->assertEquals('200 OK', $this->router->response()->status()->getFormattedString());
        $this->assertEquals('GET, POST', $this->router->response()->headers()->get('Allow'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOptionsRoutes(): void
    {
        $access_control_headers = [
            [
                'key' => 'Access-Control-Allow-Origin',
                'val' => 'http://example.com',
            ],
            [
                'key' => 'Access-Control-Allow-Methods',
                'val' => 'POST, GET, DELETE, OPTIONS, HEAD',
            ],
        ];

        $this->router->respond(
            'GET',
            '/',
            function () {
                echo 'fail';
            }
        );
        $this->router->respond(
            ['GET', 'POST'],
            '/',
            function () {
                echo 'fail';
            }
        );
        $this->router->respond(
            'OPTIONS',
            null,
            function ($request, $response) use ($access_control_headers) {
                // Add access control headers
                foreach ($access_control_headers as $header) {
                    $response->header($header['key'], $header['val']);
                }
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'OPTIONS')
        );


        // Assert headers were passed
        $this->assertEquals('GET, POST', $this->router->response()->headers()->get('Allow'));

        foreach ($access_control_headers as $header) {
            $this->assertEquals($header['val'], $this->router->response()->headers()->get($header['key']));
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHeadDefaultRequest(): void
    {
        $expected_headers = [
            [
                'key' => 'X-Some-Random-Header',
                'val' => 'This was a GET route',
            ],
        ];

        $this->router->respond(
            'GET',
            null,
            function ($request, $response) use ($expected_headers) {
                $response->code(200);

                // Add access control headers
                foreach ($expected_headers as $header) {
                    $response->header($header['key'], $header['val']);
                }
            }
        );
        $this->router->respond(
            'GET',
            '/',
            function () {
                echo 'GET!';

                return 'more text';
            }
        );
        $this->router->respond(
            'POST',
            '/',
            function () {
                echo 'POST!';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'HEAD')
        );

        // Make sure we don't get a response body
        $this->expectOutputString('');

        // Assert headers were passed
        foreach ($expected_headers as $header) {
            $this->assertEquals($header['val'], $this->router->response()->headers()->get($header['key']));
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHeadMethodMatch(): void
    {
        $test_strings = [
            'oh, hello',
            'yea',
        ];

        $test_result = null;

        $this->router->respond(
            ['GET', 'HEAD'],
            null,
            function ($request, $response) use ($test_strings, &$test_result) {
                $test_result .= $test_strings[0];
            }
        );
        $this->router->respond(
            'GET',
            '/',
            function ($request, $response) use ($test_strings, &$test_result) {
                $test_result .= $test_strings[1];
            }
        );
        $this->router->respond(
            'POST',
            '/',
            function ($request, $response) use (&$test_result) {
                $test_result .= 'nope';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'HEAD')
        );

        $this->assertSame(
            implode('', $test_strings),
            $test_result
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function testGetPathFor(): void
    {
        $this->router->respond(
            path: '/dogs',
            callback: function () {
            },
            name: 'dogs'
        );

        $this->router->respond(
            path: '/dogs/[i:dog_id]/collars',
            callback: function () {
            },
            name: 'dog-collars'
        );

        $this->router->respond(
            path: '/dogs/[i:dog_id]/collars/[a:collar_slug]/?',
            callback: function () {
            },
            name: 'dog-collar-details'
        );

        $this->router->respond(
            path: '/dog/foo',
            callback: function () {
            },
            name: 'dog-foo'
        );

        $this->router->respond(
            path: '/dog/[i:dog_id]?',
            callback: function () {
            },
            name: 'dog-optional-details'
        );

        $this->router->respond(
            path: '@/dog/regex',
            callback: function () {
            },
            name: 'dog-regex'
        );

        $this->router->respond(
            path: '!@/dog/regex',
            callback: function () {
            },
            name: 'dog-neg-regex'
        );

        $this->router->respond(
            path: '@\.(json|csv)$',
            callback: function () {
            },
            name: 'complex-regex'
        );

        $this->router->respond(
            path: '!@^/admin/',
            callback: function () {
            },
            name: 'complex-neg-regex'
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'HEAD')
        );

        $this->assertSame(
            '/dogs',
            $this->router->getPathFor('dogs')
        );
        $this->assertSame(
            '/dogs/[i:dog_id]/collars',
            $this->router->getPathFor('dog-collars')
        );
        $this->assertSame(
            '/dogs/idnumberandstuff/collars',
            $this->router->getPathFor(
                'dog-collars',
                [
                    'dog_id' => 'idnumberandstuff',
                ]
            )
        );
        $this->assertSame(
            '/dogs/[i:dog_id]/collars/[a:collar_slug]/?',
            $this->router->getPathFor('dog-collar-details')
        );
        $this->assertSame(
            '/dogs/idnumberandstuff/collars/d12f3d1f2d3/?',
            $this->router->getPathFor(
                'dog-collar-details',
                [
                    'dog_id' => 'idnumberandstuff',
                    'collar_slug' => 'd12f3d1f2d3',
                ]
            )
        );
        $this->assertSame(
            '/dog/foo',
            $this->router->getPathFor('dog-foo')
        );
        $this->assertSame(
            '/dog',
            $this->router->getPathFor('dog-optional-details')
        );
        $this->assertSame(
            '/',
            $this->router->getPathFor('dog-regex')
        );
        $this->assertSame(
            '/',
            $this->router->getPathFor('dog-neg-regex')
        );
        $this->assertSame(
            '@/dog/regex',
            $this->router->getPathFor('dog-regex', null, false)
        );
        $this->assertNotSame(
            '/',
            $this->router->getPathFor('dog-neg-regex', null, false)
        );
        $this->assertSame(
            '/',
            $this->router->getPathFor('complex-regex')
        );
        $this->assertSame(
            '/',
            $this->router->getPathFor('complex-neg-regex')
        );
        $this->assertSame(
            '@\.(json|csv)$',
            $this->router->getPathFor('complex-regex', null, false)
        );
        $this->assertNotSame(
            '/',
            $this->router->getPathFor('complex-neg-regex', null, false)
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testDispatchHalt(): void
    {
        $this->expectOutputString('2,3,');

        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                $router->skipThis();
                echo '1,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '2,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '3,';
                $router->skipRemaining();
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '4,';
            }
        );

        $this->router->dispatch();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testDispatchSkipCauses404(): void
    {
        $this->expectOutputString('404');

        $this->router->onHttpError(
            function ($code) {
                if (404 === $code) {
                    echo '404';
                }
            }
        );

        $this->router->respond(
            'POST',
            '/steez',
            function ($a, $b, $c, $d, Router $router) {
                $router->skipThis();
                /** @noinspection PhpUnreachableStatementInspection */
                echo 'Style... with ease';
            }
        );
        $this->router->respond(
            'GET',
            '/nope',
            function ($a, $b, $c, $d, $router) {
                echo 'How did I get here?!';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/steez', 'POST')
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchAbort(): void
    {
        $this->expectOutputString('1,');

        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '1,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                $router->abort();
                echo '2,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '3,';
            }
        );

        $this->router->dispatch();

        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchAbortWithCode(): void
    {
        $this->expectOutputString('1,');

        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '1,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                $router->abort(404);
                echo '2,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '3,';
            }
        );

        $this->router->dispatch();

        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchAbortCallsHttpError(): void
    {
        $test_code = 666;
        $this->expectOutputString('1,aborted,' . $test_code);

        $this->router->onHttpError(
            function ($code, $router) {
                echo 'aborted,';
                echo $code;
            }
        );

        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '1,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) use ($test_code) {
                $router->abort($test_code);
                echo '2,';
            }
        );
        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) {
                echo '3,';
            }
        );

        $this->router->dispatch();

        $this->assertSame($test_code, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testDispatchExceptionRethrowsUnknownCode(): void
    {
        $this->expectException(DispatchHaltedException::class);
        $this->expectOutputString('');

        $test_message = 'whatever';
        $test_code = 666;

        $this->router->respond(
            callback: function ($a, $b, $c, $d, $router) use ($test_message, $test_code) {
                throw new DispatchHaltedException($test_message, $test_code);
            }
        );

        $this->router->dispatch();

        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testThrowHttpExceptionHandledProperly(): void
    {
        $this->expectOutputString('');

        $this->router->respond(
            path: '/',
            callback: function ($a, $b, $c, $d, $router) {
                throw HttpException::createFromCode(400);
            }
        );

        $this->router->dispatch();

        $this->assertSame(400, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHttpExceptionStopsRouteMatching(): void
    {
        $this->expectOutputString('one');

        $this->router->respond(
            callback: function () {
                echo 'one';

                throw HttpException::createFromCode(404);
            }
        );
        $this->router->respond(
            callback: function () {
                echo 'two';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/notroute')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testOptionsAlias(): void
    {
        // The route without a path is middleware: it runs first
        $this->expectOutputString('2,1,');

        // With path
        $this->router->options(
            '/',
            function () {
                echo '1,';
            }
        );

        // Without path
        $this->router->options(
            callback: function () {
                echo '2,';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'OPTIONS')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHeadAlias(): void
    {
        // HEAD requests shouldn't return data
        $this->expectOutputString('');

        // With path
        $this->router->head(
            path: '/',
            callback: function ($request, $response) {
                echo '1,';
                $response->headers()->set('Test-1', 'yup');
            }
        );

        // Without path
        $this->router->head(
            callback: function ($request, $response) {
                echo '2,';
                $response->headers()->set('Test-2', 'yup');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'HEAD')
        );

        $this->assertTrue($this->router->response()->headers()->exists('Test-1'));
        $this->assertTrue($this->router->response()->headers()->exists('Test-2'));
        $this->assertFalse($this->router->response()->headers()->exists('Test-3'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testGetAlias(): void
    {
        // The route without a path is middleware: it runs first
        $this->expectOutputString('2,1,');

        // With path
        $this->router->get(
            '/',
            function () {
                echo '1,';
            }
        );

        // Without path
        $this->router->get(
            callback: function () {
                echo '2,';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create()
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPostAlias(): void
    {
        // The route without a path is middleware: it runs first
        $this->expectOutputString('2,1,');

        // With path
        $this->router->post(
            '/',
            function () {
                echo '1,';
            }
        );

        // Without path
        $this->router->post(
            callback: function () {
                echo '2,';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'POST')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testPutAlias(): void
    {
        // The route without a path is middleware: it runs first
        $this->expectOutputString('2,1,');

        // With path
        $this->router->put(
            '/',
            function () {
                echo '1,';
            }
        );

        // Without path
        $this->router->put(
            callback: function () {
                echo '2,';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'PUT')
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testDeleteAlias(): void
    {
        // The route without a path is middleware: it runs first
        $this->expectOutputString('2,1,');

        // With path
        $this->router->delete(
            '/',
            function () {
                echo '1,';
            }
        );

        // Without path
        $this->router->delete(
            callback: function () {
                echo '2,';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'DELETE')
        );
    }


    /**
     * Advanced string route matching tests
     *
     * As the original Router project was designed as a PHP version of Sinatra,
     * many of the following tests are ports of the Sinatra ruby equivalents:
     * https://github.com/sinatra/sinatra/blob/cd82a57154d57c18acfadbfefbefc6ea6a5035af/test/routing_test.rb
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */

    public function testMatchesEncodedSlashes(): void
    {
        $this->router->respond(
            path: '/[:a]',
            callback: function ($request) {
                return $request->param('a');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/foo%2Fbar'),
            null,
            true,
            Router::DISPATCH_CAPTURE_AND_RETURN
        );

        $this->assertSame(200, $this->router->response()->code());
        $this->assertSame('foo/bar', $this->router->response()->body());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesDotAsNamedParam(): void
    {
        $this->router->respond(
            path: '/[:foo]/[:bar]',
            callback: function ($request) {
                return $request->param('foo');
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/user@example.com/name'),
            null,
            true,
            Router::DISPATCH_CAPTURE_AND_RETURN
        );

        $this->assertSame(200, $this->router->response()->code());
        $this->assertSame('user@example.com', $this->router->response()->body());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesDotOutsideOfNamedParam(): void
    {
        $file = null;
        $ext = null;

        $this->router->respond(
            path: '/[:file].[:ext]',
            callback: function ($request) use (&$file, &$ext) {
                $file = $request->param('file');
                $ext = $request->param('ext');

                return 'woot!';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/unicorn.png'),
            null,
            true,
            Router::DISPATCH_CAPTURE_AND_RETURN
        );

        $this->assertSame(200, $this->router->response()->code());
        $this->assertSame('woot!', $this->router->response()->body());
        $this->assertSame('unicorn', $file);
        $this->assertSame('png', $ext);
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesLiteralDotsInPaths(): void
    {
        $this->router->respond(
            path: '/file.ext',
            callback: function () {
            }
        );

        // Should match
        $this->router->dispatch(
            MockRequestFactory::create('/file.ext')
        );
        $this->assertSame(200, $this->router->response()->code());

        // Shouldn't match
        $this->router->dispatch(
            MockRequestFactory::create('/file0ext')
        );
        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesLiteralDotsInPathBeforeNamedParam(): void
    {
        $this->router->respond(
            path: '/file.[:ext]',
            callback: function () {
            }
        );

        // Should match
        $this->router->dispatch(
            MockRequestFactory::create('/file.ext')
        );
        $this->assertSame(200, $this->router->response()->code());

        // Shouldn't match
        $this->router->dispatch(
            MockRequestFactory::create('/file0ext')
        );
        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMultipleUnsafeCharactersArentOverQuoted(): void
    {
        $this->router->respond(
            path: '/[a:site].[:format]?/[:id].[:format2]?',
            callback: function () {
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/site.main/id.json')
        );
        $this->assertSame(200, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesLiteralPlusSignsInPaths(): void
    {
        $this->router->respond(
            path: '/te+st',
            callback: function () {
            }
        );

        // Should match
        $this->router->dispatch(
            MockRequestFactory::create('/te+st')
        );
        $this->assertSame(200, $this->router->response()->code());

        // Shouldn't match
        $this->router->dispatch(
            MockRequestFactory::create('/teeeeeeeeest')
        );
        $this->assertSame(404, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesParenthesesInPaths(): void
    {
        $this->router->respond(
            path: '/test(bar)',
            callback: function () {
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/test(bar)')
        );
        $this->assertSame(200, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testMatchesAdvancedRegularExpressions(): void
    {
        $this->router->respond(
            path: '@^/foo.../bar$',
            callback: function () {
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/foooom/bar')
        );
        $this->assertSame(200, $this->router->response()->code());
    }

    /**
     * @throws InvalidArgumentException
     * @throws LockedResponseException
     */
    public function testApcDependencyFailsGracefully(): void
    {

        $this->router->respond(
            path: '/test',
            callback: function () {
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/test')
        );
        $this->assertSame(200, $this->router->response()->code());
    }

    /**
     * @throws Error
     */
    public function testRoutePathCompilationFailure(): void
    {
        try {
            $this->router->respond(
                path: '/users/[i:id]/friends/[i:id]/',
                callback: function () {
                    echo 'yup';
                }
            );
            $this->router->dispatch(MockRequestFactory::create('/users/1/friends/1/'));
        } catch (Exception $e) {
            $this->assertInstanceOf(RoutePathCompilationException::class, $e);
            $this->assertInstanceOf(Route::class, $e->getRoute());
        }
    }

    /**
     * @throws Error
     */
    public function testRoutePathCompilationFailureWithoutWarnings(): void
    {
        $old_error_val = error_reporting();
        error_reporting(E_ALL ^ E_NOTICE ^ E_WARNING);

        $this->testRoutePathCompilationFailure();

        error_reporting($old_error_val);
    }

    /**
     * @throws Error
     * @throws InvalidArgumentException
     */
    public function testRoutePathCompilationCustom(): void
    {
        $this->expectOutputString('0f2f, d865');

        $this->router->respond(
            path: '@/vc/izxfgrvomj/fipgbrekv/xyuckgj/jilwprdq/(?<one>[^/]+?)/bktcaysrv/(?<two>[^/]+?)$',
            callback: function ($request) {
                echo $request->param('one') . ', ' . $request->param('two');
            }
        );

        $exception = null;

        try {
            $this->router->dispatch(
                MockRequestFactory::create('/vc/izxfgrvomj/fipgbrekv/xyuckgj/jilwprdq/0f2f/bktcaysrv/d865')
            );
        } catch (Exception $e) {
            $exception = $e;
        }

        $this->assertNull($exception);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testHeadRequestRunsTheHeadAndGetRoutes(): void
    {
        $test_strings = [
            'oh, hello',
            'yea',
        ];

        $test_result = null;

        $this->router->respond(
            ['GET', 'HEAD'],
            null,
            function ($request, $response) use ($test_strings, &$test_result): void {
                $test_result .= $test_strings[0];
            }
        );
        $this->router->respond(
            'GET',
            '/',
            function ($request, $response) use ($test_strings, &$test_result): void {
                $test_result .= $test_strings[1];
            }
        );
        $this->router->respond(
            'POST',
            '/',
            function ($request, $response) use (&$test_result): void {
                $test_result .= 'nope';
            }
        );

        $this->router->dispatch(
            MockRequestFactory::create('/', 'HEAD')
        );

        $this->assertSame(
            implode('', $test_strings),
            $test_result
        );
    }

    /**
     * The request method is compared as sent: "get" matches no GET route.
     * A raw Request is used here: MockRequestFactory uppercases the method.
     *
     * @throws InvalidArgumentException
     */
    public function testRequestMethodIsMatchedCaseSensitively(): void
    {
        // An object, so PHPStan does not treat the second check as already known.
        /** @var ArrayObject<int, string> $ran */
        $ran = new ArrayObject();
        $this->router->respond('GET', '/', function () use ($ran): void {
            $ran[] = 'get';
        });
        $this->router->respond(['POST'], '/', function () use ($ran): void {
            $ran[] = 'post';
        });

        $this->router->dispatch(new Request([], [], [], ['REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET']));
        $this->assertSame(['get'], $ran->getArrayCopy());

        $this->router->dispatch(new Request([], [], [], ['REQUEST_URI' => '/', 'REQUEST_METHOD' => 'get']));
        $this->assertCount(1, $ran, 'The "get" request ran no route.');
        $this->assertSame('405 Method Not Allowed', $this->router->response()->status()->getFormattedString());
        $this->assertSame('GET, POST', $this->router->response()->headers()->get('Allow'));
    }

    /**
     * @throws Throwable
     */
    public function testRespondAcceptsHttpMethodCases(): void
    {
        $ran = [];
        $this->router->respond(HttpMethod::GET, '/', function () use (&$ran): void {
            $ran[] = 'get';
        });
        $single = $this->lastRoute();
        $this->router->respond([HttpMethod::PUT, 'POST'], '/', function () use (&$ran): void {
            $ran[] = 'put-post';
        });
        $list = $this->lastRoute();

        $this->assertSame('GET', $single->method);
        $this->assertSame(['PUT', 'POST'], $list->method);

        $this->router->dispatch(MockRequestFactory::create('/', 'GET'));
        $this->router->dispatch(MockRequestFactory::create('/', 'PUT'));
        $this->router->dispatch(MockRequestFactory::create('/', 'POST'));
        $this->assertSame(['get', 'put-post', 'put-post'], $ran);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testRespondRefusesAMethodListEntryThatIsNeitherACaseNorAName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid HTTP method array structure');

        /** @phpstan-ignore argument.type (the invalid entry is the point of the test) */
        $this->router->respond([HttpMethod::GET, 42], '/', function (): void {
        });
    }

}
