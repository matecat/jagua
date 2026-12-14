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

declare(strict_types=1);

namespace Matecat\Jagua;

use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Exceptions\DispatchHaltedException;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Exceptions\UnhandledException;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteFactory;
use Matecat\Jagua\Routes\RouteRegexCompiler;
use Closure;
use InvalidArgumentException;
use OutOfBoundsException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use RuntimeException;
use SplQueue;
use SplStack;
use Throwable;

/**
 * Router
 *
 * Main router class
 */
class Router
{

    /**
     * Class constants
     */

    /**
     * Dispatch route output handling
     *
     * The default: same as DISPATCH_CAPTURE_AND_PREPEND. The output goes before the response body,
     * so it leaves with the status code and the headers of the response.
     *
     * @type int
     */
    public const int DISPATCH_NO_CAPTURE = 0;

    /**
     * Dispatch route output handling
     *
     * Capture all output and return it from dispatch. The after dispatch callbacks run, and the
     * response is not sent.
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_RETURN = 1;

    /**
     * Dispatch route output handling
     *
     * Capture all output and replace the response body with it
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_REPLACE = 2;

    /**
     * Dispatch route output handling
     *
     * Capture all output and prepend it to the response body
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_PREPEND = 3;

    /**
     * Dispatch route output handling
     *
     * Capture all output and append it to the response body
     *
     * @type int
     */
    public const int DISPATCH_CAPTURE_AND_APPEND = 4;

    /**
     * Class properties
     */

    /**
     * Collection of the routes to match on dispatch
     *
     * @type RouteCollection
     */
    private RouteCollection $routes;

    /**
     * The routes respond() registered since the last routes() call
     *
     * dispatch() never reads the route collection, so respond() keeps the routes here and
     * routes() adds them to the collection.
     *
     * @var list<Route>
     */
    private array $pendingRoutes = [];

    /**
     * The Route factory object responsible for creating Route instances
     *
     * @type AbstractRouteFactory
     */
    private AbstractRouteFactory $routeFactory;

    /**
     * A stack of error callback callables
     *
     * @var SplStack<Closure|string> A closure, or a redirect target
     */
    private SplStack $errorCallbacks;

    /**
     * A stack of HTTP error callback callables
     *
     * @var SplStack<Closure|Route>
     */
    private SplStack $httpErrorCallbacks;

    /**
     * A queue of callbacks to call after processing the dispatch loop
     * and before the response is sent
     *
     * @var SplQueue<Closure>
     */
    private SplQueue $afterFilterCallbacks;

    /**
     * The output buffer level used by the dispatch process
     *
     * @type int
     */
    private int $outputBufferLevel;


    /**
     * Route objects
     */

    /**
     * The Request object passed to each matched route
     *
     * @type Request
     */
    private Request $request;

    /**
     * The Response object passed to each matched route
     *
     * @type AbstractResponse
     */
    private AbstractResponse $response;

    /**
     * The service provider object passed to each matched route
     *
     * @type ServiceProvider
     */
    private ServiceProvider $service;

    /**
     * A generic variable passed to each matched route
     *
     * @type mixed
     */
    private mixed $app;

    private FilterRefineRouteIndex $routeIndex;

    /**
     * Builds and calls the lazy callbacks: [SomeClass::class, 'method'] route callbacks
     *
     * Null means the default factory: see defaultLazyCallbackFactory().
     *
     * @var (Closure(string, string, array<mixed>): mixed)|null
     */
    private ?Closure $lazyCallbackFactory = null;

    /**
     * Methods
     */

    /**
     * Constructor
     *
     * Create a new Router instance with optionally injected dependencies
     * This DI allows for easy testing, object mocking, or class extension
     *
     * @param ServiceProvider|null $service Service provider object responsible for utilitarian behaviors
     * @param App|null $app An object passed to each route callback, defaults to an App instance
     * @param RouteCollection|null $routes Collection object responsible for containing all route instances
     * @param AbstractRouteFactory|null $routeFactory A factory class responsible for creating Route instances
     * @param FilterRefineRouteIndex|null $routeIndex The route index, a new FilterRefineRouteIndex by default.
     *                                              Give each Router its own: two routers that share one
     *                                              also share their routes
     * @throws InvalidArgumentException
     */
    public function __construct(
        ?ServiceProvider $service = null,
        ?App $app = null,
        ?RouteCollection $routes = null,
        ?AbstractRouteFactory $routeFactory = null,
        ?FilterRefineRouteIndex $routeIndex = null,
    ) {
        // Instantiate and fall back to defaults
        $this->service = $service ?: new ServiceProvider();
        $this->app = $app ?: new App();
        $this->routes = $routes ?: new RouteCollection();
        $this->routeFactory = $routeFactory ?: new RouteFactory();

        $this->errorCallbacks = new SplStack();
        $this->httpErrorCallbacks = new SplStack();
        $this->afterFilterCallbacks = new SplQueue();

        $this->routeIndex = $routeIndex ?: new FilterRefineRouteIndex();
    }

    /**
     * Returns the route's collection object, with every named route keyed by its name
     *
     * The routes registered with respond() join the collection here, and the name keys are
     * built here, not in dispatch(): dispatch never reads them.
     * A later call keys only the routes registered since, unless the keys went stale:
     * see RouteCollection::prepareNamed().
     *
     * @return RouteCollection
     * @throws DuplicateRouteNameException When two different routes have the same name
     * @throws InvalidArgumentException
     */
    public function routes(): RouteCollection
    {
        if ($this->pendingRoutes !== []) {
            $this->routes->merge($this->pendingRoutes);
            $this->pendingRoutes = [];
        }

        return $this->routes->prepareNamed();
    }

    /**
     * Returns the request object
     *
     * @return Request
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * Returns the response object
     *
     * @return AbstractResponse
     */
    public function response(): AbstractResponse
    {
        return $this->response;
    }

    /**
     * Returns the service object
     *
     * @return ServiceProvider
     */
    public function service(): ServiceProvider
    {
        return $this->service;
    }

    /**
     * Returns the app object
     *
     * @return App
     */
    public function app(): App
    {
        return $this->app;
    }

    /**
     * Add a new route to be matched on dispatch
     *
     * Essentially, this method is a standard "Route" builder/factory,
     * allowing a loose argument format and a standard way of creating
     * Route instances
     *
     * This method takes its arguments in a very loose format
     * The only "required" parameter is the callback (which is very strange considering the argument definition order)
     *
     * <code>
     * $router = new Router();
     *
     * $router->respond( function() {
     *     echo 'this works';
     * });
     * $router->respond('/endpoint', function() {
     *     echo 'this also works';
     * });
     * $router->respond('POST', '/endpoint', function() {
     *     echo 'this also works!!!!';
     * });
     * $router->respond(HttpMethod::POST, '/endpoint', function() {
     *     echo 'the enum works too';
     * });
     * $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
     * </code>
     *
     * A lazy callback, [SomeClass::class, 'method'], gives its class by name: the class is not loaded
     * here, but only when the route runs, by the factory of setLazyCallbackFactory().
     *
     * @param HttpMethod|string|array<HttpMethod|string>|null $method HTTP Method to match: an HttpMethod
     *                                                                case or an uppercase name, or a list of them
     * @param string|null $path Route URI path to match
     * @param callable|array<mixed>|null $callback Callable callback method to execute on route match,
     *                                             or a lazy callback: [SomeClass::class, 'method']
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function respond(
        HttpMethod|string|array|null $method = null,
        ?string $path = Route::STAR_PATH,
        callable|array|null $callback = null
    ): Route {
        if (is_array($callback) && is_callable($callback, true) && is_string($callback[0])) {
            // A lazy callback. Only the shape is checked: a full is_callable() would autoload the class
            [$class, $classMethod] = $callback;
            $callback = function (mixed ...$args) use ($class, $classMethod): mixed {
                // The Router that runs the route (the fifth callback arg) picks the factory; a direct
                // call without it uses this one
                $router = ($args[4] ?? null) instanceof self ? $args[4] : $this;

                return ($router->lazyCallbackFactory ?? self::defaultLazyCallbackFactory(...))(
                    $class,
                    $classMethod,
                    $args
                );
            };
        } elseif (is_callable($callback)) {
            $callback = self::publicClosureOrThrow($callback, 'route callback');
        } else {
            throw new InvalidCallableException(gettype($callback));
        }

        // The route factory takes method names: turn enum cases into their values (the uppercase
        // names) here, so a custom AbstractRouteFactory keeps its string signature.
        if ($method instanceof HttpMethod) {
            $method = $method->value;
        } elseif (is_array($method)) {
            $names = [];
            foreach ($method as $m) {
                $names[] = $m instanceof HttpMethod ? $m->value : $m;
            }
            $method = $names;
        }

        $route = $this->routeFactory->build($callback, $path ?? Route::STAR_PATH, $method);
        $this->pendingRoutes[] = $route;

        $this->routeIndex->addRoute($route);

        return $route;
    }

    /**
     * Register middleware: a callback that runs on every request whose method it accepts
     *
     * It is the same as respond($method, '*', $callback). Inside with(), the middleware runs only
     * for the URIs of that namespace (every request under it). Middleware runs in registration
     * order with the routes: register it before the routes to run before them, after the routes
     * to run after them.
     *
     * @param callable|array<mixed> $callback Callable callback method to execute, or a lazy callback:
     *                                        [SomeClass::class, 'method']
     * @param HttpMethod|string|array<HttpMethod|string>|null $method HTTP Method to match; null for every method
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function middleware(callable|array $callback, HttpMethod|string|array|null $method = null): Route
    {
        return $this->respond($method, Route::STAR_PATH, $callback);
    }

    /**
     * Set how the lazy callbacks, [SomeClass::class, 'method'], are built and called
     *
     * The factory gets the class, the method and the seven callback args ($request, $response,
     * $service, $app, $router, $matched, $methodsMatched), and what it returns is handled as the
     * return value of a route callback. It is read when the route runs, so it can be set before
     * or after the routes. Null restores the default: a static method is called as it is,
     * otherwise the class is built with no constructor args and the method gets the callback args.
     *
     * <code>
     * $router->setLazyCallbackFactory(
     *     fn(string $class, string $method, array $args) => $container->get($class)->$method(...$args)
     * );
     * </code>
     *
     * @param callable(string, string, array<mixed>): mixed|null $factory
     *
     * @return static
     * @throws InvalidCallableException When the factory is a method that is not public and no __call() or
     *                                  __callStatic() takes the call. A method that Router code cannot call
     *                                  either fails the ?callable param type first: PHP throws TypeError
     */
    public function setLazyCallbackFactory(?callable $factory): static
    {
        if ($factory === null) {
            $this->lazyCallbackFactory = null;

            return $this;
        }
        $this->lazyCallbackFactory = self::publicClosureOrThrow($factory, 'lazy callback factory');

        return $this;
    }

    /**
     * Returns a closure for a callable that PHP checked from the Router scope, checked again from outside any class
     *
     * A callable param type and is_callable() inside Router accept a protected method of a Router subclass.
     * The closure calls what code outside any class calls: __call() or __callStatic() for a method that is
     * not public. Calling the closure from Router code no longer reaches the protected method.
     *
     * @param callable $callable
     * @param string $kind What the callable is for, in the exception message: 'route callback'
     *
     * @throws InvalidCallableException When the callable is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    private static function publicClosureOrThrow(callable $callable, string $kind): Closure
    {
        $closure = self::findPublicClosure($callable);
        if ($closure === null) {
            // Syntax only, called for $name: fills in 'Class::method' without checking visibility
            is_callable($callable, true, $name); // @phpstan-ignore function.alreadyNarrowedType
            throw new InvalidCallableException($kind . ' ' . $name . ' (method not public)');
        }

        return $closure;
    }

    /**
     * The default lazy callback factory, used when setLazyCallbackFactory() set none
     *
     * It calls a static method (or __callStatic()) statically, and builds the class with no
     * constructor args for any other method.
     *
     * @param string $class
     * @param string $method
     * @param array<mixed> $args The callback args
     *
     * @return mixed What the method returns
     * @throws InvalidCallableException When there is no such class or public method
     * @throws ReflectionException Declared by ReflectionMethod; not thrown, method_exists() is checked first
     */
    private static function defaultLazyCallbackFactory(string $class, string $method, array $args): mixed
    {
        $lazyCallback = 'lazy callback ' . $class . '::' . $method;
        // PHP calls the static methods of a trait as it calls those of a class. class_exists() already ran
        // the autoloader, which declares a trait too
        if (!class_exists($class) && !trait_exists($class, false)) {
            throw new InvalidCallableException($lazyCallback . ' (class not found)');
        }
        $declared = method_exists($class, $method);
        $reflection = $declared ? new ReflectionMethod($class, $method) : null;
        if ($reflection === null || !$reflection->isPublic()) {
            // __callStatic(), or a scoped name such as 'ParentClass::method': as PHP calls them
            $closure = self::findPublicClosure([$class, $method]);
            if ($closure === null && method_exists($class, '__call') && !str_contains($method, '::')) {
                // __call(): as PHP calls the method on an instance. A scoped name is not a method name
                $closure = self::findPublicClosure([self::newLazyCallbackInstance($class, $lazyCallback), $method]);
            }
            if ($closure === null) {
                throw new InvalidCallableException(
                    $lazyCallback . ($declared ? ' (method not public)' : ' (method not found)')
                );
            }

            return $closure(...$args);
        }
        if ($reflection->isAbstract()) {
            throw new InvalidCallableException($lazyCallback . ' (method is abstract)');
        }
        $instance = $reflection->isStatic() ? null : self::newLazyCallbackInstance($class, $lazyCallback);

        // A call from this file keeps its strict_types; ReflectionMethod::invoke() would coerce the args
        return $reflection->getClosure($instance)(...$args);
    }

    /**
     * Returns a closure for the callable, or null when code outside any class cannot call it
     *
     * PHP checks the visibility of a method from the code that calls it. Code inside Router can call the
     * protected methods of a Router subclass. It can also call the private methods of Router. This method
     * checks from outside any class. There, a method that is not public goes to __call() or __callStatic(),
     * when the class has one. Example: [MyRouter::class, 'secret'] gives null when secret() is protected
     * and MyRouter has no __callStatic().
     *
     * @param mixed $callable [class or object, method], 'Class::method', or a closure
     * @noinspection PhpClosureCanBeConvertedToFirstClassCallableInspection
     */
    private static function findPublicClosure(mixed $callable): ?Closure
    {
        // Any code can call a closure: skip the bind below, which every respond() of a closure would pay
        if ($callable instanceof Closure) {
            return $callable;
        }

        $resolve = Closure::bind(
            // Closure::fromCallable(): $callable(...) fails on scoped names such as 'Parent::method'
            static fn (mixed $callable): ?Closure => is_callable($callable) ? Closure::fromCallable($callable) : null,
            null,
            null
        );

        return $resolve($callable);
    }

    /**
     * Builds the class of a lazy callback with no constructor args
     *
     * @param class-string $class
     *
     * @throws InvalidCallableException When PHP cannot build the class: abstract, an enum, a constructor that
     *                                  is not public
     * @throws ReflectionException
     */
    private static function newLazyCallbackInstance(string $class, string $lazyCallback): object
    {
        if (!(new ReflectionClass($class))->isInstantiable()) {
            throw new InvalidCallableException($lazyCallback . ' (class not instantiable)');
        }

        return new $class();
    }

    /**
     * Collect a set of routes under a common namespace
     *
     * The routes may be passed in as either a callable (which holds the route definitions),
     * or as a string of a filename, of which to "include" under the router scope
     *
     * <code>
     * $router = new Router();
     *
     * $router->with('/users', function($router) {
     *     $router->respond('/', function() {
     *         // do something interesting
     *     });
     *     $router->respond('/[i:id]', function() {
     *         // do something different
     *     });
     * });
     *
     * $router->with('/cars', __DIR__ . '/routes/cars.php');
     * </code>
     *
     * @param string $namespace The namespace under which to collect the routes
     * @param callable|string $routes The defined routes callable or filename to collect under the namespace
     *
     * @return void
     * @throws InvalidCallableException When the callback is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public function with(string $namespace, callable|string $routes): void
    {
        $previous = $this->routeFactory->getNamespace();

        $this->routeFactory->appendNamespace($namespace);

        try {
            if (is_callable($routes)) {
                self::publicClosureOrThrow($routes, 'with() routes')($this);
            } else {
                // Plain "require": the same route file may legitimately be mounted under
                // several namespaces. "require_once" would silently skip every mount but the first.
                require $routes; // NOSONAR php:S2003: plain "require" is intended (M8), see above
            }
        } finally {
            // Always restore the outer namespace, even when the route block throws;
            // otherwise later registrations would silently inherit the wrong prefix.
            $this->routeFactory->setNamespace($previous);
        }
    }

    /**
     * Dispatch the request to the appropriate route(s)
     *
     * Dispatch with optionally injected dependencies
     * This DI allows for easy testing, object mocking, or class extension
     *
     * @param Request|null $request The request to give it to each callback
     * @param AbstractResponse|null $response The response object to give to each callback
     * @param boolean $send_response Whether to "send" the response after the last route has been matched
     * @param int $capture Specify a DISPATCH_* constant to change the output capturing behavior
     *
     * @return void|string
     * @throws Throwable
     */
    public function dispatch(
        ?Request $request = null,
        ?AbstractResponse $response = null,
        bool $send_response = true,
        int $capture = self::DISPATCH_NO_CAPTURE
    ) {
        // Set/Initialize our objects to be sent in each callback
        $this->request = $request ?: Request::createFromGlobals();
        $this->response = $response ?: new Response();

        // Access the current Request object, get its "named parameters" collection,
        // and replace its internal attributes with an empty array (i.e., clear/reset them).
        // paramsNamed() returns a DataCollection;
        // replace([]) sets its attributes to [] and returns the same collection.
        $this->request->paramsNamed()->replace();

        // Bind our objects to our service
        $this->service->bind($this->request, $this->response);

        // Grab some data from the request
        $uri = $this->request->pathname();

        /** @var string $requestMethod */
        /** @type string $requestMethod */
        $requestMethod = $this->request->httpMethod();

        $isHead = $requestMethod === HttpMethod::HEAD->name;
        // These modes keep a copy of the output: dispatch() returns it or puts it in the body
        $copiesOutput = $capture === self::DISPATCH_CAPTURE_AND_RETURN
            || $capture === self::DISPATCH_CAPTURE_AND_REPLACE
            || $capture === self::DISPATCH_CAPTURE_AND_APPEND;
        // See AbstractResponse::allowStreaming()
        $streams = $send_response && !$isHead && !$copiesOutput;
        $this->response->allowStreaming($streams);
        // While dispatch() runs, chunk() on any other response follows the same rule
        $previousRule = AbstractResponse::allowStreamingInDispatch($streams);
        try {

            // Set up some variables for matching
            $routeRan = false;
            $matched = $this->routes->cloneEmpty(); // Get a clone of the route's collection, as it may have been injected
            $matchedMethods = [];

            // Start output buffering
            ob_start();
            $this->outputBufferLevel = ob_get_level();

            // Per-dispatch match state: route ordinal (the key the route index gives every route)
            // => captured regex params.
            // Kept local to this call so that no match result can survive into a later
            // dispatch (long-running workers reuse the same Router instance).
            $matchedParams = [];

            try {
                // A NUL byte (raw or "%00") has no use in a path, and once decoded into a named param
                // it can truncate the value in C-based sinks (file system, some DB drivers).
                // Reject the request before any route runs.
                if (str_contains($uri, "\0") || str_contains($uri, '%00')) {
                    throw HttpException::createFromCode(400);
                }

                $routes = $this->filterMatchingRoutes($uri, $requestMethod, $matchedParams);

                foreach ($routes as $ordinal => $route) {
                    // The route matched both path (negation already applied) and method in this dispatch.
                    // Middleware, and a route that does not count as a match, always runs; of the other
                    // routes, only the first one runs.
                    $runsAlways = $route->isMiddleware || !$route->countMatch;
                    if (isset($matchedParams[$ordinal]) && ($runsAlways || !$routeRan)) {
                        // If the pattern captured params, decode per RFC 3986 and merge into request.
                        if (!empty($matchedParams[$ordinal])) {
                            // RFC 3986: decode percent-encoded octets without converting '+' to space.
                            // Only merge string-keyed (named) captures; numeric keys are positional
                            // regex groups (full match, unnamed groups) and not meaningful named params.
                            // A null value is an optional param absent from the URI: it sets no key, so
                            // a GET or POST param with the same name, or the value set by an earlier
                            // route, stays visible.
                            $paramsNamed = $this->request->paramsNamed()->all();
                            foreach ($matchedParams[$ordinal] as $key => $value) {
                                if (is_numeric($key) || $value === null) {
                                    continue;
                                }
                                $paramsNamed[$key] = rawurldecode($value);
                            }
                            $this->request->paramsNamed()->replace($paramsNamed);
                        }

                        try {
                            // Execute the route callback/middleware chain.
                            $this->handleRouteCallback($route, $matched, $matchedMethods);
                        } catch (DispatchHaltedException $e) {
                            // Control-flow exceptions to alter dispatch:
                            switch ($e->getCode()) {
                                case DispatchHaltedException::SKIP_THIS:
                                    // Skip this route and continue with the next one.
                                    continue 2;
                                case DispatchHaltedException::SKIP_REMAINING:
                                    // Stop processing any more routes.
                                    break 2;
                                default:
                                    // Unknown control code: rethrow.
                                    throw $e;
                            }
                        }

                        // The callback returned without skipThis(): this request has its route.
                        if (!$runsAlways) {
                            $routeRan = true;
                        }

                        // Record this route as matched unless it's the catch-all '*'.
                        $route->countMatch && $matched->addRoute($route);
                    }

                    if ($route->countMatch ^ $route->isNegated) {
                        // Aggregate all methods from regex-matching routes into $matchedMethods.
                        // This is useful for reporting which methods are allowed when no exact method match is found.
                        $merged = array_merge($matchedMethods, (array)$route->method);
                        $matchedMethods = array_values(array_unique(array_filter($merged)));
                    }
                }

                // Handle our 404/405 conditions. A chunked response has answered the request already
                // (its status line may be on the wire, and it is locked), so it gets neither.
                if ($matched->isEmpty() && !$this->response->isChunked()) {
                    if (count($matchedMethods) > 0) {
                        // Add our methods to our allowed headers
                        $this->response->header('Allow', implode(', ', $matchedMethods));

                        if ($requestMethod != HttpMethod::OPTIONS->name) {
                            throw HttpException::createFromCode(405);
                        }
                    } else {
                        throw HttpException::createFromCode(404);
                    }
                }
            } catch (HttpExceptionInterface $e) {
                try {
                    // Call our http error handlers
                    $this->httpError($e, $matched, $matchedMethods);
                } catch (Throwable $handlerError) {
                    // A handler that throws goes to the error handlers, as a route that throws does
                    $this->error($handlerError);
                }
            } catch (Throwable $e) {
                $this->error($e);
            }

            // What the route wrote with echo, still in the buffers opened above: the content of the closed
            // buffers, or null when they cannot be closed
            $captured = null;
            // The output dispatch() returns, or adds after the body of a locked response
            $output = '';
            // A streamed response has no output buffer left to capture: send what is left of its body
            $streamed = $this->response->isChunked() && $streams;
            if ($streamed) {
                $this->response->chunk();
            }
            // The after dispatch callbacks run outside the lock fallback below, so what they throw reaches the
            // caller. A streamed response sends their output after its body. Otherwise the buffers are still
            // open, so their output follows the route's output and every capture mode treats both the same way.
            $this->callAfterDispatchCallbacks();
            if (!$streamed) {
                try {
                    if (!$isHead && !$copiesOutput && !$this->response->isLocked()) {
                        // DISPATCH_NO_CAPTURE, DISPATCH_CAPTURE_AND_PREPEND and any unknown mode: the output goes
                        // before the body, so it leaves with the status code and the headers
                        $this->prependOutputToBody();
                    } else {
                        // The output is the whole body only with DISPATCH_CAPTURE_AND_REPLACE on an unlocked
                        // response, and a HEAD response sends no body. Anywhere else it lands next to other
                        // bytes or goes back to the caller, so a compression handler must not encode it.
                        // When a buffer above the dispatch one cannot be removed, every buffer stays open and
                        // PHP writes their content at the end of the request
                        $skipUnstartedCompression = !$isHead
                            && ($capture !== self::DISPATCH_CAPTURE_AND_REPLACE || $this->response->isLocked());
                        $captured = $this->dispatchBuffersClosable()
                            ? $this->closeDispatchBuffers($skipUnstartedCompression)
                            : null;
                        if ($isHead) {
                            // A HEAD response has no body. A locked response (the route or an error handler
                            // locked it) keeps its body, and its output is dropped all the same.
                            if (!$this->response->isLocked()) {
                                $this->response->body('');
                            }
                        } elseif ($captured !== null
                            && ($capture === self::DISPATCH_CAPTURE_AND_REPLACE || $capture === self::DISPATCH_CAPTURE_AND_APPEND)
                        ) {
                            if ($this->response->isChunked()) {
                                // A chunk() that could not stream wrote the body and its pieces into the buffers,
                                // in the order the stream would have sent them: the output comes first, then what
                                // a handler that unlocked the response wrote after it. The response stays locked.
                                $this->response->unlock()->prepend($captured)->lock();
                            } elseif ($capture === self::DISPATCH_CAPTURE_AND_REPLACE) {
                                $this->response->body($captured);
                            } else {
                                $this->response->append($captured);
                            }
                        } else {
                            // Null: the output stays in the buffers, so there is nothing to capture, and the body stays
                            $output = $captured ?? '';
                        }
                        // DISPATCH_CAPTURE_AND_RETURN returns the output below. Any other mode reaches here only
                        // with a locked response, whose output goes after its body.
                    }
                } catch (LockedResponseException) {
                    // A locked response keeps its body: its output goes after the body, below
                    $output = $captured ?? '';
                }
            }

            if ($capture === self::DISPATCH_CAPTURE_AND_RETURN) {
                return $output;
            }

            if ($output !== '') {
                if ($this->response->isSent()) {
                    // The route sent the response itself: its output can only follow it
                    echo $output;
                } else {
                    // Only a locked response leaves output here. It goes after the body: send() writes it,
                    // before PHP-FPM ends the request, and a caller that sends the response later finds it there.
                    $this->response->unlock()->append($output)->lock();
                }
            }

            if ($send_response && !$this->response->isSent()) {
                $this->response->send();
            }
        } finally {
            AbstractResponse::allowStreamingInDispatch($previousRule);
        }
    }

    /**
     * Put the dispatch output before the response body, both passed through the same output handlers
     *
     * The body is written after the output, into the top buffer. The buffers the route left open
     * close into the dispatch buffer through their handlers, as PHP closes them at the end of a
     * request, and the dispatch buffer becomes the body. So ob_start('ob_gzhandler') left open by
     * a route compresses the output and the body as one stream, matching the header it set.
     * When a buffer that cannot be removed sits above the dispatch buffer, nothing changes: the
     * output stays in the buffers, the body is written after it, and PHP ends the buffers.
     *
     * @return void
     * @throws LockedResponseException If the response is locked
     */
    private function prependOutputToBody(): void
    {
        if ($this->dispatchBuffersClosable()) {
            echo $this->response->body();
            $this->response->body($this->closeDispatchBuffers());
        }
    }

    /**
     * Check that the dispatch buffer is still open, and that it and every buffer above it can be removed
     *
     * A route can close the dispatch buffer and open another at its level. One without a handler
     * holds the same bytes; one with a handler would be captured without running it, so its output
     * is left to PHP, as a buffer that cannot be removed is.
     *
     * @return bool
     */
    private function dispatchBuffersClosable(): bool
    {
        $level = ob_get_level();
        if ($level < $this->outputBufferLevel) {
            return false;
        }
        // From the dispatch buffer up; ob_get_status(true) only when there are buffers above it
        $stack = $level === $this->outputBufferLevel
            ? [ob_get_status()]
            : array_slice(ob_get_status(true), $this->outputBufferLevel - 1);
        $flags = PHP_OUTPUT_HANDLER_REMOVABLE;
        foreach ($stack as $status) {
            $flags &= $status['flags'];
        }

        return $stack[0]['name'] === 'default output handler' && $flags !== 0;
    }

    /**
     * Close the buffers above the dispatch one through their handlers, then the dispatch one, and return its content
     *
     * A buffer the route opened and left open closes into the one below it through its handler,
     * as PHP closes it at the end of a request: ob_start('strtoupper') keeps its upper case.
     * The caller has checked that every buffer above the dispatch one can be removed.
     *
     * @param bool $skipUnstartedCompression Close a compression buffer that has not compressed anything
     *                                       yet with ob_get_clean(), so its content stays plain and no
     *                                       Content-Encoding header is sent
     * @return string
     */
    private function closeDispatchBuffers(bool $skipUnstartedCompression = false): string
    {
        while (ob_get_level() > $this->outputBufferLevel) {
            $status = ob_get_status();
            if ($skipUnstartedCompression && AbstractResponse::isUnstartedCompressionBuffer($status['name'], $status['flags'])) {
                echo (string)ob_get_clean();
            } else {
                ob_end_flush();
            }
        }

        return (string)ob_get_clean();
    }

    /**
     * Determines if the incoming HTTP method matches the method(s) defined by a route.
     *
     * This method checks if the HTTP request method corresponds to the allowed method(s)
     * for the given route. The comparison is exact and case-sensitive (RFC 9110, section 9.1):
     * Route accepts only uppercase method names, and the request method is compared as the server
     * sent it, so a request method "get" matches no route. It handles multiple allowed methods,
     * and treats a HEAD request as matching routes that declare either HEAD or GET.
     *
     * @param string $requestMethod The HTTP method of the incoming request.
     * @param mixed $routeMethod The HTTP method(s) defined by the route. Can be a string,
     *                            an array of strings, or null if the route does not restrict methods.
     *
     * @return bool Returns true if the method matches, false if the method does not match,
     *               or null if the route does not restrict methods.
     */
    private function matchesMethod(string $requestMethod, mixed $routeMethod): bool
    {
        // Determine if the incoming HTTP method matches the method(s) defined by a route.
        // Returns:
        // - true  => method matches
        // - false => method does not match
        // - true => when the method is NULL, route did not specify any method (i.e., matches any method), treated as true

        // If the route defines multiple allowed methods (e.g., ['GET', 'POST'])
        if (is_array($routeMethod)) {
            foreach ($routeMethod as $candidate) {
                // Exact, case-sensitive match: "GET" matches "GET", never "get"
                if ($candidate === $requestMethod) {
                    return true;
                }
                // Special-case: HTTP/1.1 allows servers to treat HEAD like GET without a body.
                // Consider HEAD matching routes that declare HEAD or GET.
                if (
                    $requestMethod == HttpMethod::HEAD->name &&
                    ($candidate == HttpMethod::HEAD->name || $candidate == HttpMethod::GET->name)
                ) {
                    return true;
                }
            }
            // None of the declared methods matched
            return false;
        }

        // Route did not specify a method: indicate "no constraint"
        if ($routeMethod === null) {
            return true;
        }

        // Single method declared: exact, case-sensitive match
        if ($requestMethod == $routeMethod) {
            return true;
        }

        // Allow HEAD requests to match routes that declare HEAD or GET
        if (
            $requestMethod == HttpMethod::HEAD->name &&
            ($routeMethod == HttpMethod::HEAD->name || $routeMethod == HttpMethod::GET->name)
        ) {
            return true;
        }

        // No match
        return false;
    }

    /**
     * Filters and returns the routes that match a given URI. This method combines
     * the candidates of the route index and the catch-all routes, applying
     * regex matching to determine matches for the specified URI.
     *
     * @param string $uri The URI to be matched against the routes.
     * @param string $requestMethod
     * @param array<int, array<int|string, string|null>> $matchedParams Filled with route ordinal => captured
     *                                                                params for every route whose path AND
     *                                                                method both match this request.
     * @return Route[] An associative array of route objects that match the given URI
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     */
    private function filterMatchingRoutes(string $uri, string $requestMethod, array &$matchedParams): array
    {
        /**
         * Applies the path rule to a route once its path was tested against the incoming $uri,
         * for the index candidates and for the regex catch-all routes alike.
         *
         * Returns whether the route matches the PATH (whatever the method). Routes that match the
         * path with another method are kept: they feed the "405 Method Not Allowed" handling.
         * It also records the captured params for the routes whose path AND method both match,
         * so the dispatch loop knows which routes to run.
         *
         * @param array<int|string, string|null> $params
         */
        $acceptPathMatch = function (
            Route $route,
            int $ordinal,
            bool $matched,
            array $params
        ) use (
            $requestMethod,
            &$matchedParams
        ): bool {
            // If the regex match result equals the route's negation flag, the route should not match:
            // - When $matched is true and the route is negated (isNegated = true), reject it.
            // - When $matched is false and the route is not negated (isNegated = false), reject it.
            // Only the opposite combinations are considered a valid path match.
            if ($matched === $route->isNegated) {
                return false;
            }

            // If the method matches too, record params and mark this URI as matched for the route.
            // matchesMethod(...) returns true if $requestMethod is permitted by $route->method
            // (supports arrays of methods and special HEAD/GET handling). It is checked only
            // after the path matched, so the routes rejected by path skip this work.
            if ($this->matchesMethod($requestMethod, $route->method)) {
                $matchedParams[$ordinal] = $params;
            }

            return true;
        };

        // Keep the index candidates whose PATH matches the incoming $uri.
        $pathFilter = function (Route $route, int $ordinal) use ($uri, $acceptPathMatch) {
            // If the route is NOT dynamic (i.e., it has no parameter placeholders like [id]),
            // we consider it a valid/eligible match immediately without compiling a regex.
            // Negated routes are never index candidates: the index stores them as catch-alls.
            if ($route->isDynamic) {
                // Test the route's compiled regex against the URI and capture params if it matches.
                // An optional group absent from the URI is captured as null, whatever its position.
                $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $params, PREG_UNMATCHED_AS_NULL);
            } else {
                $params = [];
                $matched = $route->namespace ?
                    $route->namespace . $route->originalPath === $uri :
                    $route->originalPath === $uri;
            }

            return $acceptPathMatch($route, $ordinal, $matched, $params);
        };

        // The index returns every route whose path can match the URI (and may return some that
        // cannot). Keep every candidate whose PATH matches. The method is checked only after the
        // path matched: a route that matches the path with another method is kept and leads to a 405.
        $pathMatches = array_filter($this->routeIndex->findPossibleRoutes($uri), $pathFilter, ARRAY_FILTER_USE_BOTH);

        // Fetch the routes the filter does not cover; they are tested on every dispatch.
        $catchAllRoutes = $this->routeIndex->getCatchAllRoute();
        // Filter the catch-all routes down to those that:
        // 1) allow the incoming HTTP method, and
        // 2) are marked as matched for this URI (recording no regex params for catch-alls).
        $catchAllRoutes = array_filter(
            $catchAllRoutes,
            function (Route $route, int $ordinal) use ($uri, $requestMethod, &$matchedParams, $acceptPathMatch) {
                if ($route->isCustomRegex || $route->isNamespaceCatchAll || $route->isNegated) {
                    // Test the route's compiled regex against the URI and capture params if it matches.
                    // Same path rule as the index candidates: a plain route needs a match, a negated
                    // ("!/path" or "!@regex") route needs a non-match.
                    $matched = (bool)preg_match($route->getCompiledRegex(), $uri, $params, PREG_UNMATCHED_AS_NULL);

                    return $acceptPathMatch($route, $ordinal, $matched, $params);
                }

                // matchesMethod(...) returns true if $requestMethod is permitted by $route->method
                // (supports arrays of methods and special HEAD/GET handling).
                $methodMatches = $this->matchesMethod($requestMethod, $route->method);
                if ($methodMatches) {
                    $matchedParams[$ordinal] = [];
                }
                return $methodMatches;
            },
            ARRAY_FILTER_USE_BOTH
        );

        // Jagua, like klein.php, dispatches matched routes in the order they were registered: a catch-all
        // registered first runs first. Both sets are keyed by the registration ordinal the index
        // gives every route, so the keys never collide and ksort() restores that order.
        if ($catchAllRoutes === []) {
            return $pathMatches;
        }
        if ($pathMatches === []) {
            return $catchAllRoutes;
        }

        $matched = $pathMatches + $catchAllRoutes;
        ksort($matched);

        return $matched;
    }

    /**
     * Generate a URL path for a named route.
     *
     * Looks up a route by name and reconstructs its path by reversing the route definition:
     * - Named placeholders (e.g. `[i:id]`, `[a:slug]`, `[h:hex]`, `[s:name]`) are replaced using values from $params.
     * - Optional segments are removed if a placeholder value is not provided.
     * - If no replacement occurs and the route was defined as a custom regex (starts with `@`), the result is:
     *   - "/" when $flatten_regex is true (default),
     *   - the original regex string when $flatten_regex is false.
     *
     * Note: Values in $params should be pre-encoded as needed (this method does not URL-encode).
     *
     * @param string $route_name The route's registered name.
     * @param array<string, string>|null $params Key-value map of placeholder names to substitute into the route.
     *                                                Missing values for optional placeholders remove their segment;
     *                                                missing values for required placeholders keep the original token.
     * @param bool $flatten_regex When true, flattens custom-regex routes (prefixed with "@") to "/" if
     *                            no substitutions occur.
     *
     * @return string The generated path string for the named route.
     *
     * @throws OutOfBoundsException If no route exists with the given name.
     * @throws DuplicateRouteNameException When two different routes have the same name
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function getPathFor(string $route_name, ?array $params = null, bool $flatten_regex = true): string
    {
        $error = 'No such route with name: ' . $route_name;
        $route = $this->routes()->getOrThrow($route_name, $error);
        // The name keys hold an unnamed route under its object hash: only a route's own name finds it
        if ($route->getName() !== $route_name) {
            throw new OutOfBoundsException($error);
        }

        return RouteRegexCompiler::getPathFor($route, $params, $flatten_regex);
    }

    /**
     * Handle a route's callback
     *
     * This handles common exceptions and their output
     * to keep the "dispatch()" method DRY
     *
     * @param Route $route
     * @param RouteCollection $matched
     * @param string[] $methods_matched
     *
     * @return void
     * @throws Throwable What the callback throws, or LockedResponseException if it returns another
     *                   response after the current one was chunked
     */
    private function handleRouteCallback(Route $route, RouteCollection $matched, array $methods_matched): void
    {
        // Handle the callback
        $returned = call_user_func(
            $route->callback, // Instead of relying on the slower "invoke" magic
            $this->request,
            $this->response,
            $this->service,
            $this->app,
            $this, // Pass the Router instance
            $matched,
            $methods_matched
        );

        if ($returned instanceof AbstractResponse) {
            if ($returned !== $this->response) {
                // A chunked response has answered the request already: another one cannot take its place
                if ($this->response->isChunked()) {
                    throw new LockedResponseException(
                        'The response is chunked: a route cannot replace it with another response'
                    );
                }
                $returned->allowStreaming($this->response->isStreamingAllowed());
                $this->response = $returned;
                // The services (flash, render, ...) work on the response that is sent
                $this->service->bind($this->request, $returned);
            }
        } else {
            // Otherwise, attempt to append the returned data
            try {
                $buffer = (string)($returned ?? '');
                if ($buffer !== '') {
                    $this->response->append($buffer);
                }
                // @codeCoverageIgnoreStart
            } catch (LockedResponseException) {
                // Do nothing, since this is an automated behavior
            }
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Adds an error callback to the stack of error handlers
     *
     * @param callable|string $callback The callable function to execute in the error handling chain
     *
     * @return void
     * @throws InvalidCallableException When the callback is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public function onError(callable|string $callback): void
    {
        // A string that is not callable yet stays a string: error() decides between a function and a redirect target
        $this->errorCallbacks->push(
            is_callable($callback) ? self::publicClosureOrThrow($callback, 'error callback') : $callback
        );
    }

    /**
     * Routes an exception through the error callbacks
     *
     * @param Throwable $throwable
     * @return void
     * @throws Throwable
     */
    private function error(Throwable $throwable): void
    {
        $exceptionClass = get_class($throwable);
        $message = $throwable->getMessage();

        try {
            if (!$this->errorCallbacks->isEmpty()) {
                foreach ($this->errorCallbacks as $callback) {
                    if (is_string($callback) && is_callable($callback)) {
                        // onError() kept a string that was not callable then: what is callable now gets
                        // the check onError() would have made, so a method that is not public throws
                        $callback = self::publicClosureOrThrow($callback, 'error callback');
                    }
                    if ($callback instanceof Closure) {
                        $callback($this, $message, $exceptionClass, $throwable);
                    } else {
                        // A string that is still not callable is a redirect target
                        $this->service->flash($message);
                        $this->response->redirect($callback);
                    }
                    // Lock our response: nothing else should change our error code/body
                    $this->response->lock();
                    return;
                }
            } elseif ($throwable instanceof RoutePathCompilationException) {
                throw $throwable;
            } else {
                throw new UnhandledException($message, $throwable->getCode(), $throwable);
            }
        } catch (Throwable $e) {
            // Every exception leaving here, including one thrown by an error handler (a handler may
            // rethrow on purpose, to hand the error to an outer handler), marks the response as a 500
            // unless a route locked it, so a caller that sends the response anyway does not send a 200.
            // Then clean the output buffer before bailing.
            if (!$this->response->isLocked()) {
                $this->response->code(500);
            }
            // Discard the buffers opened since dispatch() started, the dispatch one too: this exception
            // leaves dispatch(). The loop stops at a buffer that cannot be removed: that one and the
            // buffers below it stay open, and PHP ends them at the end of the request.
            while (ob_get_level() >= $this->outputBufferLevel
                && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) !== 0) {
                ob_end_clean();
            }
            throw $e;
        }
    }

    /**
     * Adds an HTTP error callback to the stack of HTTP error handlers
     *
     * @param callable $callback The callable function to execute in the error handling chain
     *
     * @return void
     * @throws InvalidCallableException When the callback is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public function onHttpError(callable $callback): void
    {
        // A Route stays a Route: httpError() runs it as a route, with the route callback args
        $this->httpErrorCallbacks->push(
            $callback instanceof Route ? $callback : self::publicClosureOrThrow($callback, 'HTTP error callback')
        );
    }

    /**
     * Handles an HTTP error exception through our HTTP error callbacks
     *
     * @param HttpExceptionInterface $http_exception The exception that occurred
     * @param RouteCollection $matched The collection of routes that were matched in dispatch
     * @param string[] $methods_matched The HTTP methods that were matched in dispatch
     *
     * @return void
     * @throws LockedResponseException|Throwable
     */
    private function httpError(
        HttpExceptionInterface $http_exception,
        RouteCollection $matched,
        array $methods_matched
    ): void {
        if (!$this->response->isLocked()) {
            $this->response->code($http_exception->getCode());
        }

        foreach ($this->httpErrorCallbacks as $callback) {
            if ($callback instanceof Route) {
                $this->handleRouteCallback($callback, $matched, $methods_matched);
            } else {
                $callback($http_exception->getCode(), $this, $matched, $methods_matched, $http_exception);
            }
        }
    }

    /**
     * Adds a callback to the stack of handlers to run after the dispatch
     * loop has handled all of the route callbacks and before the response
     * is sent
     *
     * @param callable $callback The callable function to execute in the after route chain
     *
     * @return void
     * @throws InvalidCallableException When the callback is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public function afterDispatch(callable $callback): void
    {
        $this->afterFilterCallbacks->enqueue(self::publicClosureOrThrow($callback, 'after dispatch callback'));
    }

    /**
     * Runs through and executes the after dispatch callbacks
     *
     * @return void
     * @throws Throwable
     */
    private function callAfterDispatchCallbacks(): void
    {
        try {
            foreach ($this->afterFilterCallbacks as $callback) {
                $callback($this);
            }
        } catch (Throwable $e) {
            $this->error($e);
        }
    }

    /**
     * Method aliases
     */

    /**
     * Quick alias to skip the current callback/route method from executing
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     */
    public function skipThis(): void
    {
        throw new DispatchHaltedException('', DispatchHaltedException::SKIP_THIS);
    }

    /**
     * Quick alias to stop the remaining callbacks/route methods from executing
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     */
    public function skipRemaining(): void
    {
        throw new DispatchHaltedException('', DispatchHaltedException::SKIP_REMAINING);
    }

    /**
     * Alias to set a response code, lock the response, and halt the route matching/dispatching
     *
     * @param int|null $code Optional HTTP status code to send
     *
     * @return void
     * @throws DispatchHaltedException To halt/skip the current dispatch loop
     * @throws HttpException
     */
    public function abort(?int $code = null): void
    {
        if (null !== $code) {
            throw HttpException::createFromCode($code);
        }

        throw new DispatchHaltedException();
    }

    /**
     * OPTIONS alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function options(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::OPTIONS->name, $path, $callback);
    }

    /**
     * HEAD alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function head(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::HEAD->name, $path, $callback);
    }

    /**
     * GET alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function get(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::GET->name, $path, $callback);
    }

    /**
     * POST alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function post(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::POST->name, $path, $callback);
    }

    /**
     * PUT alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function put(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::PUT->name, $path, $callback);
    }

    /**
     * DELETE alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function delete(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::DELETE->name, $path, $callback);
    }

    /**
     * PATCH alias for "respond()"
     *
     * PATCH was added to HTTP/1.1 in RFC5789
     *
     * @link http://tools.ietf.org/html/rfc5789
     * @see  Router::respond()
     *
     * @param string $path
     * @param callable|array<mixed>|null $callback
     *
     * @return Route
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function patch(string $path = Route::STAR_PATH, callable|array|null $callback = null): Route
    {
        return $this->respond(HttpMethod::PATCH->name, $path, $callback);
    }
}
