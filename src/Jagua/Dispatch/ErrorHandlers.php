<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Dispatch;

use Closure;
use Matecat\Jagua\AbstractResponse;
use Matecat\Jagua\Callback\CallableResolver;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\RouteCacheException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\Route;
use Throwable;

/**
 * The error handlers of a Router: the error callback of onError() and the HTTP error callbacks of
 * onHttpError()
 *
 * The Router calls error() for an exception that a route, an HTTP error handler or an after dispatch
 * callback throws, and httpError() for an HttpExceptionInterface that a route throws, or for the 404 or the
 * 405 of a request that no route answers.
 *
 * @internal Router uses it; it is not part of the public API
 */
final class ErrorHandlers
{
    /**
     * The error callback: a closure, or a string that was not callable when it was set. Null until onError().
     */
    private Closure|string|null $errorCallback = null;

    /**
     * The HTTP error callbacks in the order they were added. They all run, the last one first.
     *
     * @var list<Closure|Route>
     */
    private array $httpErrorCallbacks = [];

    /**
     * Sets the error callback, in place of the one set before
     *
     * Router::onError() turns a callable into a closure first, because PHP checks whether a method is
     * callable from the class that checks it (see CallableResolver::closureOrThrow()).
     *
     * @param Closure|string $callback A closure, or a string that was not callable when it was set: a
     *                                 function declared later, or a redirect target. A callable returns true
     *                                 when it handled the exception (see error()).
     */
    public function onError(Closure|string $callback): void
    {
        $this->errorCallback = $callback;
    }

    /**
     * Adds an HTTP error callback. Every callback runs, the one added last first.
     *
     * @param Closure|Route $callback A closure gets ($code, $router, $http_exception). A Route runs as a
     *                                route, with the route callback args.
     */
    public function onHttpError(Closure|Route $callback): void
    {
        $this->httpErrorCallbacks[] = $callback;
    }

    /**
     * Gives an exception to the error callback, then locks the response when the callback handled it
     *
     * The callback gets ($router, $message, $exception_class, $throwable) and returns true when it handled the
     * exception. With any other value, or without a callback, a RoutePathCompilationException leaves as it is,
     * and any other exception leaves as an UnhandledException. A redirect target handles the exception: it
     * flashes the message and redirects the response there. A RouteCacheException always leaves as it is, and
     * the callback does not run, because it is a deploy error that no handler may hide.
     *
     * @param Throwable        $throwable The exception to handle
     * @param Router           $router    The Router that ran into it: the callback gets it, and its service
     *                                    provider flashes the message of a redirect
     * @param AbstractResponse $response  The response of the request
     *
     * @throws Throwable What leaves here, with the response marked as a 500 unless it is locked
     */
    public function error(Throwable $throwable, Router $router, AbstractResponse $response): void
    {
        try {
            if ($throwable instanceof RouteCacheException) {
                throw $throwable;
            }
            if ($this->runErrorCallback($throwable, $router, $response)) {
                // Lock our response: nothing else should change our error code/body
                $response->lock();

                return;
            }
            if ($throwable instanceof RoutePathCompilationException) {
                throw $throwable;
            }
            // An exception takes only an integer code, and the code of a PDOException is a string (SQLSTATE)
            $code = $throwable->getCode();
            throw new UnhandledException($throwable->getMessage(), is_int($code) ? $code : 0, $throwable);
        } catch (Throwable $e) {
            // Every exception leaving here, including one thrown by an error handler (a handler may
            // rethrow on purpose, to hand the error to an outer handler), marks the response as a 500
            // unless the response is locked, so a caller that sends the response anyway does not send a 200.
            $this->setCodeUnlessLocked($response, 500);
            throw $e;
        }
    }

    /**
     * Runs the error callback, if there is one, on a response marked as a 500, which the callback can change
     *
     * @param Throwable        $throwable The exception to handle
     * @param Router           $router    The Router that ran into it
     * @param AbstractResponse $response  The response of the request
     *
     * @return bool Whether the exception is handled: the callback returned true, or is a redirect target
     * @throws Throwable What the callback throws
     */
    private function runErrorCallback(Throwable $throwable, Router $router, AbstractResponse $response): bool
    {
        $callback = $this->errorCallback;
        if ($callback === null) {
            return false;
        }
        $message = $throwable->getMessage();
        $this->setCodeUnlessLocked($response, 500);

        if (is_string($callback) && CallableResolver::isCallableFromRouter($callback)) {
            // onError() kept a string that was not callable then: what is callable now gets
            // the check onError() would have made, so a method that is not public throws
            $callback = CallableResolver::closureOrThrow($callback, 'error callback');
        }
        if ($callback instanceof Closure) {
            return $callback($router, $message, get_class($throwable), $throwable) === true;
        }

        // A string that is still not callable is a redirect target
        $router->service()->flash($message);
        $response->redirect($callback);

        return true;
    }

    /**
     * Sets the code of the response, unless the response is locked
     *
     * @param AbstractResponse $response The response of the request
     * @param int              $code     The HTTP status code
     *
     * @throws LockedResponseException Declared by code(); the isLocked() check prevents it
     */
    private function setCodeUnlessLocked(AbstractResponse $response, int $code): void
    {
        if (!$response->isLocked()) {
            $response->code($code);
        }
    }

    /**
     * Sets the code of the HTTP error on the response, unless it is locked, then runs every HTTP error
     * callback, the one added last first
     *
     * @param HttpExceptionInterface $http_exception The HTTP error
     * @param Router                 $router         The Router that ran into it, given to the callbacks
     * @param AbstractResponse       $response       The response of the request
     * @param Closure(Route): void   $runRoute       Runs a Route callback as the Router runs a route
     *
     * @throws Throwable What a callback throws
     */
    public function httpError(
        HttpExceptionInterface $http_exception,
        Router $router,
        AbstractResponse $response,
        Closure $runRoute
    ): void {
        $code = $http_exception->getCode();
        $this->setCodeUnlessLocked($response, $code);

        for ($i = count($this->httpErrorCallbacks) - 1; $i >= 0; $i--) {
            $callback = $this->httpErrorCallbacks[$i];
            if ($callback instanceof Route) {
                $runRoute($callback);
            } else {
                $callback($code, $router, $http_exception);
            }
        }
    }
}
