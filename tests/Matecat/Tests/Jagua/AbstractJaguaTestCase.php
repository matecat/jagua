<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\Exceptions\ValidationException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use PHPUnit\Framework\TestCase;
use Throwable;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\InvalidCallableException;

/**
 * AbstractJaguaTestCase
 *
 * Base test class for PHP Unit testing
 */
abstract class AbstractJaguaTestCase extends TestCase
{

    /**
     * The automatically created test Router instance
     * (for easy testing and less boilerplate)
     *
     * @type Router
     */
    protected Router $router;


    /**
     * Setup our test
     * (runs before each test)
     *
     * @return void
     * @throws InvalidArgumentException
     */
    protected function setUp(): void
    {
        // A status line sent by an earlier test stays in PHP's status code, and sendHeaders()
        // keeps a status it did not choose: start every test from 200
        http_response_code(200);

        // Create a new router,
        // since we need one pretty much everywhere
        $this->router = new Router();
    }

    /**
     * The last route of routes()->all() on a Router (the shared one by default): respond() returns nothing
     *
     * After respond() calls, that is the last route registered. It calls routes(), so the pending
     * routes join the collection and the name keys are built here
     *
     * @throws Throwable
     */
    protected function lastRoute(?Router $router = null): Route
    {
        $routes = ($router ?? $this->router)->routes()->all();
        $route = end($routes);
        $this->assertInstanceOf(Route::class, $route, 'no route registered');

        return $route;
    }

    protected static function getTestFile(string $file): string
    {
        return (string)file_get_contents(static::getTestFilePath($file));
    }

    protected static function getTestFilePath(string $file): string
    {
        return __DIR__ . '/../Fixtures/' . $file;
    }

    protected function markTestSkippedInCoverage(): void
    {
        $isCoverage = (bool)count(
            array_filter(
                $_SERVER['argv'],
                fn($arg) => str_contains($arg, 'coverage') && !str_contains($arg, 'no-coverage')
            )
        );

        if ($isCoverage) {
            $this->markTestSkipped(
                'This test is very expensive when coverage is enabled.',
            );
        }
    }

    /**
     * Makes the shared Router instance echo the HTTP error code (404, 405, ...) it ends with,
     * so a test can assert on the dispatch output alone.
     * @throws InvalidCallableException
     */
    protected function registerHttpErrorEcho(): void
    {
        $this->router->onHttpError(
            function (int $code): void {
                echo $code;
            }
        );
    }

    /**
     * Quick method for dispatching and returning our output from our shared Router instance
     *
     * This is mostly useful, since the tests would otherwise have to make a bunch of calls
     * concerning the argument order and constants. DRY, bitch. ;)
     *
     * @param Request $request Custom Router "Request" object
     * @param Response $response Custom Router "Response" object
     *
     * @return mixed The output of the dispatch call
     * @throws Throwable
     */
    protected function dispatchAndReturnOutput($request = null, $response = null)
    {
        return $this->router->dispatch(
            $request,
            $response,
            false,
            Router::DISPATCH_CAPTURE_AND_RETURN
        );
    }

    /**
     * Runs a callable and asserts that the output from the executed callable
     * matches the passed in expected output
     *
     * @param mixed $expected The expected output
     * @param callable $callback The callable function
     * @param string $message (optional) A message to display if the assertion fails
     * @return void
     */
    protected function assertOutputSame($expected, $callback, $message = '')
    {
        // Start our output buffer so we can capture our output
        ob_start();

        call_user_func($callback);

        // Grab our output from our buffer
        $out = ob_get_contents();

        // Clean our buffer and destroy it, so its like no output ever happened. ;)
        ob_end_clean();

        // Use PHPUnit's built in assertion
        $this->assertSame($expected, $out, $message);
    }

    /**
     * Runs a validator check and tells whether it passed
     *
     * @param callable(): mixed $check A call that throws ValidationException when the check fails
     * @return bool
     */
    protected static function validationPasses(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Loads externally defined routes under the filename's namespace
     *
     * @param Router $app_context The application context to attach the routes to
     * @return array<string>
     * @throws InvalidCallableException
     */
    protected function loadExternalRoutes(?Router $app_context = null): array
    {
        // Did we not pass an instance?
        if (is_null($app_context)) {
            $app_context = $this->router;
        }

        $route_directory = __DIR__ . '/routes/';
        $route_files = scandir($route_directory);
        $route_namespaces = array();

        foreach ($route_files as $file) {
            if (is_file($route_directory . $file)) {
                $route_namespace = '/' . basename($file, '.php');
                $route_namespaces[] = $route_namespace;

                $app_context->with($route_namespace, $route_directory . $file);
            }
        }

        return $route_namespaces;
    }

    /**
     * Dispatches the URI on the shared Router instance and checks the output and the status code.
     *
     * @throws Throwable
     */
    protected function assertDispatch(string $body, int $code, string $uri, string $method = 'GET'): void
    {
        $this->assertSame($body, $this->dispatchAndReturnOutput(MockRequestFactory::create($uri, $method)));
        $this->assertSame($code, $this->router->response()->code());
    }
}
