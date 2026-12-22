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

use Matecat\Jagua\Callback\CallableResolver;
use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Dispatch\DispatchOutput;
use Matecat\Jagua\Dispatch\ErrorHandlers;
use Matecat\Jagua\Exceptions\DispatchHaltedException;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\HttpExceptionInterface;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Exceptions\InvalidRouteOrdinalException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\RouteCacheException;
use Matecat\Jagua\Exceptions\RouteCacheStaleException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\Routes\CachedRouteBuilder;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Routes\MatchResult;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteCache;
use Matecat\Jagua\Routes\RouteCacheState;
use Matecat\Jagua\Routes\RouteFactory;
use Matecat\Jagua\Routes\RouteMatcher;
use Matecat\Jagua\Routes\RouteRegexCompiler;
use Closure;
use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SplQueue;
use Throwable;
use WeakReference;

// Imported, so the compiler turns the call into its own opcode in place of a function call for each route param
use function is_int;

/**
 * Router
 *
 * Main router class
 *
 * It takes a PSR-3 logger (setLogger()) for what it reports without throwing, such as a route cache file it
 * cannot write. Without one, or when that logger throws, it writes those lines with error_log().
 */
class Router implements LoggerAwareInterface
{

    /**
     * Class constants
     */

    /**
     * Dispatch route output handling
     *
     * The default. When dispatch() sends the response, it opens no output buffer: what a route writes
     * with echo goes out at once, before the status code and the headers of the response. PHP sends
     * its own headers with the first byte, unless the server keeps the output in its buffer
     * (output_buffering); the response can then no longer set its status code, its headers and its
     * cookies. An exception that leaves dispatch() finds the output sent already.
     * Otherwise (dispatch() does not send the response, or the request is HEAD) it works as
     * DISPATCH_CAPTURE_AND_PREPEND.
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
     * The output leaves with the response, after its status code and its headers, and an exception
     * that leaves dispatch() discards it. A buffer a route leaves open closes through its handler, so
     * ob_gzhandler compresses the output and the body as one stream. Use it for routes that write
     * with echo before they set a status code, a header or a cookie.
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
     * The callback each respond() call got, by the ordinal of its route, for routeSource()
     *
     * respond() keeps it only when it builds the route: with a loaded route cache, the cache entry holds the source.
     *
     * @var array<int, mixed>
     */
    private array $registeredCallbacks = [];

    /**
     * The Route factory object responsible for creating Route instances
     *
     * @type AbstractRouteFactory
     */
    private AbstractRouteFactory $routeFactory;

    /**
     * The callbacks of onError() and onHttpError()
     */
    private ErrorHandlers $errorHandlers;

    /**
     * A queue of callbacks to call after processing the dispatch loop
     * and before the response is sent
     *
     * @var SplQueue<Closure>
     */
    private SplQueue $afterFilterCallbacks;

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

    /**
     * The route index: every registered route, keyed by its ordinal (its position in registration order)
     */
    private FilterRefineRouteIndex $routeIndex;

    /**
     * Finds the routes that match the request, in the route index
     */
    private RouteMatcher $routeMatcher;

    /**
     * What the route cache does in this request: see useRouteCache()
     */
    private RouteCacheState $routeCacheState = RouteCacheState::Off;

    /**
     * The route cache: set by useRouteCache(), recorded in record mode, loaded in the other modes
     *
     * In record mode respond() records each route in it. The setup calls (onError(), onHttpError(), afterDispatch(),
     * setLazyCallbackFactory()) mark it before the first match(), because a route file skipped by a later request
     * would not make them. The first match() closes it, which writes the file; a respond() after that removes the
     * file.
     */
    private ?RouteCache $routeCache = null;

    /**
     * Whether routes() replaced the route collection with the routes of the loaded cache
     */
    private bool $routesFromCache = false;

    /**
     * The logger of setLogger(); null until one is given (the route cache then logs to an ErrorLogLogger)
     */
    private ?LoggerInterface $logger = null;

    /**
     * Builds and calls the lazy callbacks: [SomeClass::class, 'method'] route callbacks
     *
     * Null means the default factory: see CallableResolver::callLazy().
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

        $this->errorHandlers = new ErrorHandlers();
        $this->afterFilterCallbacks = new SplQueue();

        $this->routeIndex = $routeIndex ?: new FilterRefineRouteIndex();
        $this->routeMatcher = new RouteMatcher($this->routeIndex);
    }

    /**
     * Use a route cache file, so that a request can skip building the routes
     *
     * Call it before the first respond(). When the cache file is missing or cannot be used, the Router enters
     * record mode: the routes are registered as usual, and the first match() (so the first dispatch()) writes
     * the file. It returns whether the app can skip its route file.
     *
     * <code>
     * $router = new Router();
     * if (!$router->useRouteCache('/var/cache/app/jagua-routes-' . BUILD_ID . '.php')) {
     *     require __DIR__ . '/routes.php';
     * }
     * $router->dispatch();
     * </code>
     *
     * With a valid cache file the Router loads the routes from it: it builds the middleware and the custom regex
     * routes now, and every other route on the first match() that finds it. It returns false when the cache
     * holds a closure route or a setup call (onError() and the like), which the route file must make again
     * (replay): each respond() of the route file must then be the one the cache holds at its position. A cached
     * route is skipped, a closure route is built, and the first match() checks that the route file made every
     * respond() call. A route file that changed since the cache was written throws RouteCacheStaleException.
     *
     * An app that runs its route file although the method returned true pays the replay and stays correct. A
     * route registered outside the route file throws RouteCacheStaleException: deleting the cache file does not
     * fix it, moving the route into the route file does.
     *
     * A RouteCacheException is a deploy error, not a condition to catch: the cache file no longer fits the code.
     * Clear the cache file on deploy, or keep the route factory output stable. When it is thrown here, the Router
     * holds no route of the cache.
     *
     * @param string $file The absolute path of the cache file, in a directory only the app user can write
     *
     * @return bool Whether the cache holds every route, so the app can skip its route file
     * @throws InvalidArgumentException When the path is not absolute or holds a NUL byte
     * @throws LogicException When a route is already registered, or the method was already called
     * @throws RouteCacheException When the route factory builds a stored middleware or custom regex route with
     *                             another path or name than the cache holds, or its stored "Class::method" is no
     *                             longer callable
     */
    public function useRouteCache(string $file): bool
    {
        if ($this->routeCacheState !== RouteCacheState::Off) {
            throw new LogicException('useRouteCache() can be called only once');
        }
        if (!$this->routeIndex->isEmpty()) {
            throw new LogicException('useRouteCache() must be called before the first respond()');
        }

        $cache = new RouteCache($file, $this->logger);
        if (!$cache->load()) {
            $this->routeCache = $cache;
            $this->routeCacheState = RouteCacheState::Record;

            return false;
        }

        $this->loadRoutes($cache);
        $this->routeCacheState = match (true) {
            $cache->hasSetup() => RouteCacheState::CacheWithSetup,
            $cache->hasClosures() => RouteCacheState::CacheWithClosures,
            default => RouteCacheState::Warm,
        };

        return $this->routeCacheState === RouteCacheState::Warm;
    }

    /**
     * Puts the routes of a loaded cache in the route index: the middleware and the custom regex routes now, the
     * others when a search first finds them
     *
     * The index keeps a CachedRouteBuilder, which holds no Router: no reference cycle.
     *
     * The eager routes are built before the import: when one throws, the index stays empty.
     *
     * @param RouteCache $cache The loaded cache
     *
     * @throws RouteCacheException When the route factory builds a route with another path or name than the
     *                             cache holds, or a stored "Class::method" is no longer callable
     */
    private function loadRoutes(RouteCache $cache): void
    {
        $self = WeakReference::create($this);
        $builder = new CachedRouteBuilder(
            $cache,
            $this->routeFactory,
            static fn(callable|string|array $callback): Closure => self::wrapCallback($callback, $self)
        );
        $eager = [];
        foreach ($cache->eagerOrdinals() as $ordinal) {
            $eager[$ordinal] = $builder->build($ordinal);
        }
        $this->routeIndex->importCache($cache->indexState(), $builder->build(...));
        foreach ($eager as $ordinal => $route) {
            $this->routeIndex->addRoute($route, $ordinal);
        }
        $this->routeCache = $cache;
    }

    /**
     * What the route cache does in this request
     *
     * Off without useRouteCache(); Record when this request registers the routes and its first match() writes
     * the cache file (the state stays Record after the write); Warm when the routes come from the cache file and
     * the app skips its route file; CacheWithClosures or CacheWithSetup when the routes come from the cache file but
     * the route file runs again for its closure routes or its setup calls (CacheWithSetup when it has both). It
     * shows, for example in a health check, a route file that runs on every request although a cache is in use.
     *
     * @return RouteCacheState
     */
    public function routeCacheState(): RouteCacheState
    {
        return $this->routeCacheState;
    }

    /**
     * Remove a route cache file, and drop it from OPcache: the next request records the routes again
     *
     * OPcache memory belongs to the PHP-FPM pool: from the CLI this drops only the CLI's own copy. Call it from
     * a request served by the pool, or reload PHP-FPM. It raises no PHP error: a missing file counts as removed,
     * and a file it cannot remove (a script that runs as another user than the pool) returns false. When
     * opcache.restrict_api keeps the calling script out, OPcache keeps its copy: it still returns true, since the
     * file is gone, and logs a warning, since the pool may serve the old routes until PHP-FPM reloads.
     *
     * @param string               $file   The cache file given to useRouteCache()
     * @param LoggerInterface|null $logger Gets the OPcache warning; error_log() by default
     *
     * @return bool Whether the file is gone
     * @throws InvalidArgumentException When the path is not absolute or holds a NUL byte
     */
    public static function clearRouteCache(string $file, ?LoggerInterface $logger = null): bool
    {
        return RouteCache::delete($file, $logger);
    }

    /**
     * Give the Router a PSR-3 logger, for what it reports without throwing
     *
     * The route cache logs a warning when it cannot write its file, skips the write (a respond() or a with() block
     * threw while recording) or cannot remove its file, and a notice when it removes the file (a route registered
     * after the first match()). Without a logger, or when the logger throws, these lines go to error_log(). It can
     * be called at any time: each line goes to the logger set then.
     *
     * @param LoggerInterface $logger The logger of the app
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
        $this->routeCache?->setLogger($logger);
    }

    /**
     * Returns the route's collection object, with every named route keyed by its name
     *
     * The routes registered with respond() join the collection here, and the name keys are
     * built here, not in dispatch(): dispatch never reads them.
     * A later call keys only the routes registered since, unless a route was stored under another
     * key (set(), replace(), a keyed or hard merge()): see RouteCollection::prepareNamed().
     *
     * With a route cache loaded, the first call builds every cached route: the cost of a request without the
     * cache, which dispatch() never pays. The collection then holds exactly the routes of the cache, in
     * registration order: what a caller put in an injected collection is dropped.
     *
     * @return RouteCollection
     * @throws DuplicateRouteNameException When two different routes have the same name
     * @throws InvalidArgumentException
     * @throws RouteCacheException When the route factory builds a cached route with another path or name than
     *                             the cache holds
     */
    public function routes(): RouteCollection
    {
        if ($this->cacheHoldingTheRoutes() !== null) {
            // prepareNamed() keys the routes again, by name or object hash
            $this->routes->replace($this->routeIndex->allRoutes());
            $this->routesFromCache = true;
        }
        if ($this->pendingRoutes !== []) {
            $this->routes->merge($this->pendingRoutes);
            $this->pendingRoutes = [];
        }

        return $this->routes->prepareNamed();
    }

    /**
     * Returns the route cache when it is the only place that has the routes, or null.
     *
     * That is the case after a cache file was loaded and before routes() was called: routes() moves the
     * cached routes into the route collection, and from then on the collection has them
     */
    private function cacheHoldingTheRoutes(): ?RouteCache
    {
        $cache = $this->routeCache;
        if ($this->routesFromCache || $cache === null || !$cache->isLoaded()) {
            return null;
        }

        return $cache;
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
     * The only required argument is the callback: give it by name when the method or the path is left out
     *
     * <code>
     * $router = new Router();
     *
     * $router->respond(callback: function() {
     *     echo 'this works';
     * });
     * $router->respond(path: '/endpoint', callback: function() {
     *     echo 'this also works';
     * });
     * $router->respond('POST', '/endpoint', function() {
     *     echo 'this also works!!!!';
     * });
     * $router->respond(HttpMethod::POST, '/endpoint', function() {
     *     echo 'the enum works too';
     * });
     * $router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
     * </code>
     *
     * A lazy callback, [SomeClass::class, 'method'], gives its class by name: the class is not loaded
     * here, but only when the route runs, by the factory of setLazyCallbackFactory().
     *
     * A string that is not callable and has no "::", such as SomeClass::class alone, is taken too, but this
     * Router cannot run it: the route throws InvalidCallableException when it runs.
     *
     * @param HttpMethod|string|array<HttpMethod|string>|null $method HTTP Method to match: an HttpMethod
     *                                                                case or an uppercase name, or a list of them
     * @param string|null $path Route URI path to match
     * @param callable|array<mixed>|string|null $callback Callable callback method to execute on route match,
     *                                                    or a lazy callback: [SomeClass::class, 'method']
     * @param string|null $name Route name, for getPathFor(). Every per-route option is an argument,
     *                          never a setter on a returned Route: a route served by the route cache
     *                          is not built when it is registered
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @throws RouteCacheStaleException When a route cache is loaded and the call differs from the route the
     *                                  cache holds at its position (see useRouteCache())
     * @throws Throwable
     */
    public function respond(
        HttpMethod|string|array|null $method = null,
        ?string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        // A custom AbstractRouteFactory keeps its string signature
        $method = HttpMethod::namesOf($method);
        $path ??= Route::STAR_PATH;
        $cache = $this->routeCache;
        if ($cache !== null && $cache->isLoaded()) {
            $this->replay($cache, $method, $path, $callback, $name);

            return;
        }

        try {
            $closure = self::wrapCallback($callback, $this);
            $route = $this->routeFactory->build($closure, $path, $method, $name);
            $this->pendingRoutes[] = $route;

            $ordinal = $this->routeIndex->addRoute($route);
            $this->registeredCallbacks[$ordinal] = $callback;
            // Without a cache the null-safe call skips its args, sourceOf() included. The cache stores the
            // callback as the app gave it, not the Closure.
            $this->routeCache?->record(
                $ordinal,
                $method,
                $path,
                $this->routeFactory->getNamespace(),
                RouteCache::sourceOf($callback),
                $name,
                $route
            );
        } catch (Throwable $e) {
            // A respond() that threw (the app may catch it and go on) leaves the recorded table partial.
            // A catch, not a finally: a try costs nothing when nothing is thrown.
            $this->routeCache?->markFailed();
            throw $e;
        }
    }

    /**
     * Registers a respond() call of a route file that runs with a loaded route cache
     *
     * The call must be the one the cache holds at its position (see RouteCache::replayCall()). A route the
     * cache holds is skipped before its callback is wrapped: nothing is built and no class is loaded. A closure
     * route, which the cache cannot build, is built now and put at its ordinal, so it keeps its place among
     * the cached routes.
     *
     * @param RouteCache $cache The loaded cache
     * @param string|array<string>|null $method The method or methods given to respond(), as names
     * @param string $path The path given to respond(), or "*" when it was null
     * @param callable|array<mixed>|string|null $callback The callback given to respond()
     * @param string|null $name The name given to respond()
     *
     * @throws RouteCacheStaleException When the call differs from the route the cache holds at its position,
     *                                  or when the route factory builds the closure route with another path or
     *                                  name than the cache holds
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    private function replay(
        RouteCache $cache,
        string|array|null $method,
        string $path,
        callable|array|string|null $callback,
        ?string $name
    ): void {
        $source = RouteCache::sourceOf($callback);
        $ordinal = $cache->replayCall($method, $path, $this->routeFactory->getNamespace(), $source, $name);
        if ($source !== null) {
            return;
        }

        $route = $this->routeFactory->build(self::wrapCallback($callback, $this), $path, $method, $name);
        $cache->checkBuilt($ordinal, $route);
        $this->routeIndex->addRoute($route, $ordinal);
    }

    /**
     * Turns a route callback into the Closure a Route runs
     *
     * A lazy callback, [SomeClass::class, 'method'], becomes a Closure that loads and builds the class only
     * when the route runs; any other callable becomes a Closure as it is. Called directly (with no Router
     * argument) after the Router that registered it was freed, a lazy callback builds the class with
     * CallableResolver::callLazy(), not with that Router's lazy callback factory.
     *
     * A string that is not callable and has no "::" becomes a Closure that throws. It may be a class name or a
     * mistyped function: telling them apart here would run the autoloader for every route.
     *
     * YAGNI ignored: needed by the PSR-7/15/17 package because its routes name a RequestHandlerInterface class.
     *
     * Static, so that the CachedRouteBuilder of a loaded cache can call it without holding the Router.
     *
     * @param callable|string|array<mixed>|null $callback The callback given to respond(), or the one a route cache
     *                                                    stored, which may be a string no longer callable
     * @param self|WeakReference<self> $router The Router that registers the route. A lazy callback called with no
     *                                         Router runs through it. The closure holds it through a weak
     *                                         reference: a closure that held the Router would make a reference
     *                                         cycle, which only the cycle collector frees
     *
     * @return Closure
     * @throws InvalidCallableException When the callback is neither callable nor a string with no "::", or is a
     *                                  method that is not public and no __call() or __callStatic() takes the call
     */
    private static function wrapCallback(callable|string|array|null $callback, self|WeakReference $router): Closure
    {
        $lazy = CallableResolver::lazyParts($callback);
        if ($lazy !== null) {
            [$class, $classMethod] = $lazy;
            // Created here, not by respond(): only a lazy callback needs it
            $self = $router instanceof self ? WeakReference::create($router) : $router;

            return static function (mixed ...$args) use ($class, $classMethod, $self): mixed {
                // The Router that runs the route (the fifth callback arg) picks the factory; a direct
                // call without it uses the Router that registered it, while that one is alive
                /** @var self|null $router */
                $router = ($args[4] ?? null) instanceof self ? $args[4] : $self->get();

                $factory = $router?->lazyCallbackFactory;

                return $factory !== null
                    ? $factory($class, $classMethod, $args)
                    : CallableResolver::callLazy($class, $classMethod, $args);
            };
        }
        if (is_callable($callback)) {
            return CallableResolver::closureOrThrow($callback, 'route callback');
        }
        if (!is_string($callback)) {
            throw new InvalidCallableException(gettype($callback));
        }
        if (str_contains($callback, '::')) {
            throw new InvalidCallableException('route callback ' . $callback);
        }

        return static fn(): never => throw new InvalidCallableException('route callback ' . $callback);
    }

    /**
     * Register middleware: a callback that runs on every request whose method it accepts
     *
     * It is the same as respond($method, '*', $callback). Inside with(), the middleware runs only
     * for the URIs of that namespace (every request under it). Middleware runs before every other
     * route, wherever it is registered; among middleware, the registration order holds. To run code
     * after the route, use afterDispatch().
     *
     * @param callable|array<mixed> $callback Callable callback method to execute, or a lazy callback:
     *                                        [SomeClass::class, 'method']
     * @param HttpMethod|string|array<HttpMethod|string>|null $method HTTP Method to match; null for every method
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function middleware(callable|array $callback, HttpMethod|string|array|null $method = null): void
    {
        $this->respond($method, Route::STAR_PATH, $callback);
    }

    /**
     * Set how the lazy callbacks, [SomeClass::class, 'method'], are built and called
     *
     * The factory gets the class, the method and the five callback args ($request, $response,
     * $service, $app, $router), and what it returns is handled as the return value of a route
     * callback. It is read when the route runs, so it can be set before or after the routes.
     * Null restores the default: a static method is called as it is,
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
        $this->routeCache?->markSetup();
        if ($factory === null) {
            $this->lazyCallbackFactory = null;

            return $this;
        }
        $this->lazyCallbackFactory = CallableResolver::closureOrThrow($factory, 'lazy callback factory');

        return $this;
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
     *     $router->respond(path: '/', callback: function() {
     *         // do something interesting
     *     });
     *     $router->respond(path: '/[i:id]', callback: function() {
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
     * @throws Throwable What the route block throws
     */
    public function with(string $namespace, callable|string $routes): void
    {
        $previous = $this->routeFactory->getNamespace();

        $this->routeFactory->appendNamespace($namespace);

        try {
            if (is_callable($routes)) {
                CallableResolver::closureOrThrow($routes, 'with() routes')($this);
            } else {
                // Plain "require": the same route file may legitimately be mounted under
                // several namespaces. "require_once" would silently skip every mount but the first.
                require $routes; // NOSONAR php:S2003: plain "require" is intended (M8), see above
            }
        } catch (Throwable $e) {
            // A route block that threw (the app may catch it and go on) may have registered only part of its
            // routes: the recorded table is partial
            $this->routeCache?->markFailed();
            throw $e;
        } finally {
            // Always restore the outer namespace, even when the route block throws;
            // otherwise later registrations would silently inherit the wrong prefix.
            $this->routeFactory->setNamespace($previous);
        }
    }

    /**
     * Find the routes that match a request, and run none of them
     *
     * dispatch() calls it: it runs every middleware of the result, then the first route that has
     * params. See MatchResult.
     *
     * In record mode (see useRouteCache()) the first call writes the route cache file, before any check of
     * the URI: registration is over once a request is matched. With a loaded cache whose route file ran, it
     * checks instead that the route file made every respond() call the cache holds.
     *
     * YAGNI ignored: needed by the PSR-7/15/17 package because its PSR-15 request handler must find the
     * route of a ServerRequestInterface without dispatch(), which runs Jagua's own Request and Response.
     *
     * @internal Used by matecat/jagua-psr-http; not part of the API for Jagua applications. It stays backward
     *           compatible within a major version: matecat/jagua-psr-http requires matecat/jagua ^4.0.
     *
     * @param string $uri    The path of the request, as Request::pathname() gives it: no query string
     * @param string $method The method of the request, compared as the server sent it: "get" matches no route
     *
     * @return MatchResult
     * @throws HttpException With code 400 when the URI holds a NUL byte, raw or as "%00"
     * @throws RoutePathCompilationException
     * @throws RuntimeException
     * @throws RouteCacheException When the route cache is loaded and the route factory builds a found route with
     *                             another path or name than the cache holds
     * @throws RouteCacheStaleException When the route file ran with a loaded cache and made fewer respond()
     *                                  calls than the cache holds routes
     */
    public function match(string $uri, string $method): MatchResult
    {
        // Registration is over at the first match(). In record mode the cache writes the route table once; with a
        // loaded cache it checks that a route file that ran registered every cached route.
        $this->routeCache?->close($this->routeIndex);

        // A NUL byte (raw or "%00") has no use in a path, and once decoded into a named param
        // it can truncate the value in C-based sinks (file system, some DB drivers).
        // Reject the request before any route runs.
        if (str_contains($uri, "\0") || str_contains($uri, '%00')) {
            throw HttpException::createFromCode(400);
        }

        return $this->routeMatcher->match($uri, $method);
    }

    /**
     * The callback a route was registered with, in the form the route cache stores
     *
     * It gives [SomeClass::class, 'method'] for a lazy callback, the string for a "SomeClass::method" callable, a
     * function name or a class name, and null for a closure, an [$object, 'method'] array or an invokable object.
     * With a loaded route cache it reads the cache entry, so a closure route that the route file registered again
     * gives null too.
     *
     * YAGNI ignored: needed by the PSR-7/15/17 package because its request handler must find the
     * RequestHandlerInterface class a matched route names.
     *
     * @internal Used by matecat/jagua-psr-http; not part of the API for Jagua applications. It stays backward
     *           compatible within a major version: matecat/jagua-psr-http requires matecat/jagua ^4.0.
     *
     * @param int $ordinal The ordinal of the route: a key of MatchResult::$routes or MatchResult::$middleware
     *
     * @return string|array{string, string}|null
     * @throws InvalidRouteOrdinalException When no route has the ordinal
     */
    public function routeSource(int $ordinal): string|array|null
    {
        $cache = $this->routeCache;
        $previous = null;
        try {
            if ($cache !== null && $cache->isLoaded()) {
                return $cache->entry($ordinal)[RouteCache::ENTRY_SOURCE];
            }
            if (isset($this->registeredCallbacks[$ordinal])) {
                return RouteCache::sourceOf($this->registeredCallbacks[$ordinal]);
            }
        } catch (RouteCacheException $previous) {
            // A loaded cache has no entry at this ordinal: the exception below says so
        }

        throw new InvalidRouteOrdinalException(sprintf('No route has the ordinal %d', $ordinal), 0, $previous);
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
        $this->start($request ?: Request::createFromGlobals(), $response);

        /** @var string $requestMethod */
        $requestMethod = $this->request->httpMethod();

        $isHead = $requestMethod === HttpMethod::HEAD->name;
        // These modes keep a copy of the output: dispatch() returns it or puts it in the body
        $copiesOutput = $capture === self::DISPATCH_CAPTURE_AND_RETURN
            || $capture === self::DISPATCH_CAPTURE_AND_REPLACE
            || $capture === self::DISPATCH_CAPTURE_AND_APPEND;
        // See AbstractResponse::allowStreaming()
        $streams = $send_response && !$isHead && !$copiesOutput;
        // Null when the output goes out as the route writes it (see DISPATCH_NO_CAPTURE)
        $dispatchOutput = DispatchOutput::open($capture, $streams);

        try {
            $streamed = $this->runRoutes($requestMethod, $streams);
        } catch (Throwable $e) {
            // Discard the buffers opened since dispatch() started, the dispatch one too: this exception
            // leaves dispatch(). A dispatch without a buffer has sent its output already
            $dispatchOutput?->discard();
            throw $e;
        }

        // The output dispatch() returns, or adds after the body of a locked response
        $output = $streamed || $dispatchOutput === null
            ? ''
            : $dispatchOutput->capture($this->response, $capture, $isHead, $copiesOutput);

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
    }

    /**
     * Run the routes that match a request and return the response, without sending it
     *
     * It runs what dispatch() runs: the middleware, the first route that does not skipThis(), the HTTP
     * error handlers or the error handlers, then the after dispatch callbacks. It opens no output buffer:
     * what a callback writes with echo or chunk() goes to the output at once, and a caller that wants it
     * opens its own buffer. The response never streams: chunk() writes the pieces of the body and sends
     * no header. An exception that leaves it marks the response as a 500, unless a route locked it. A callback
     * that calls send() or file() sends the response itself, and under PHP-FPM that ends the request:
     * handle() cannot stop it.
     *
     * @param Request               $request  The request to give to each callback
     * @param AbstractResponse|null $response The response to give to each callback; a new Response by default
     *
     * @return AbstractResponse The response of the request: the one given, or the one a route returned
     * @throws Throwable A RouteCacheException as it is. Otherwise what the error handler throws; with no
     *                   error handler, or one that does not return true, a RoutePathCompilationException as
     *                   it is and anything else as an UnhandledException.
     */
    public function handle(Request $request, ?AbstractResponse $response = null): AbstractResponse
    {
        $this->start($request, $response);
        /** @var string $requestMethod */
        $requestMethod = $this->request->httpMethod();
        $this->runRoutes($requestMethod, false);

        return $this->response;
    }

    /**
     * Sets the request and the response that the callbacks get, and binds them to the service provider
     *
     * @param Request               $request  The request to give to each callback
     * @param AbstractResponse|null $response The response to give to each callback; a new Response when null
     *
     * @throws LockedResponseException
     */
    private function start(Request $request, ?AbstractResponse $response): void
    {
        $this->request = $request;
        $this->response = $response ?: new Response();

        // A request dispatched again starts with no named params: they come from the routes that match now
        if ([] !== $this->request->paramsNamed()->values) {
            $this->request->setParamsNamed([]);
        }

        $this->service->bind($this->request, $this->response);
    }

    /**
     * Runs the routes that match the request, the error handlers when one throws, then the after dispatch
     * callbacks
     *
     * @param string $requestMethod The method of the request
     * @param bool   $streams       Whether the response may stream: see AbstractResponse::allowStreaming()
     *
     * @return bool Whether the response streamed: the rest of its body is sent already
     * @throws Throwable What error() rethrows, with the response marked as a 500 unless a route locked it
     */
    private function runRoutes(string $requestMethod, bool $streams): bool
    {
        $this->response->allowStreaming($streams);
        // While the routes run, chunk() on any other response follows the same rule
        $previousRule = AbstractResponse::allowStreamingInDispatch($streams);
        try {
            try {
                $this->runMatchedRoutes($this->request->pathname(), $requestMethod);
            } catch (HttpExceptionInterface $e) {
                try {
                    $this->errorHandlers->httpError($e, $this, $this->response, $this->handleRouteCallback(...));
                } catch (Throwable $handlerError) {
                    // A handler that throws goes to the error handlers, as a route that throws does
                    $this->error($handlerError);
                }
            } catch (Throwable $e) {
                $this->error($e);
            }

            // A streamed response has no output buffer left to capture: send what is left of its body
            $streamed = $streams && $this->response->isChunked();
            if ($streamed) {
                $this->response->chunk();
            }
            // The after dispatch callbacks run before dispatch() captures the output, so what they throw
            // reaches the caller. A streamed response sends their output after its body, and a dispatch
            // without a buffer sends it at once. Otherwise the buffers are still open, so their output
            // follows the output of the route and every capture mode treats both the same way.
            $this->callAfterDispatchCallbacks();

            // A HEAD response has no body. A locked response (the route or an error handler locked it)
            // keeps its body
            if ($requestMethod === HttpMethod::HEAD->name && !$this->response->isLocked()) {
                $this->response->body('');
            }
        } finally {
            AbstractResponse::allowStreamingInDispatch($previousRule);
        }

        return $streamed;
    }

    /**
     * Runs the routes that match the request: the middleware first, then the first other route that does not
     * skipThis()
     *
     * @param string $uri The path of the request
     * @param string $requestMethod The method of the request
     *
     * @throws HttpException 404 when no route other than middleware ran and no route path matches; 405 when a route
     *                       path matches with another method, unless the request is OPTIONS
     * @throws Throwable What a route callback throws
     */
    private function runMatchedRoutes(string $uri, string $requestMethod): void
    {
        $routeRan = false;
        // The methods of the routes whose path matches, as keys: the Allow header of a 405
        /** @var array<string, true> $allowedMethods */
        $allowedMethods = [];

        // Kept local to this call so that no match result can survive into a later
        // dispatch (long-running workers reuse the same Router instance).
        $result = $this->match($uri, $requestMethod);
        // Route ordinal (the key the route index gives every route) => captured regex params
        $matchedParams = $result->params;

        // The middleware runs first, then the other routes.
        foreach ($result->inRunOrder() as $ordinal => $route) {
            // The route matched both path (negation already applied) and method in this dispatch.
            // Middleware always runs; of the other routes, only the first one runs (the loop
            // stops after it).
            if (isset($matchedParams[$ordinal])) {
                $this->mergeRouteParams($matchedParams[$ordinal]);

                try {
                    // Execute the route callback/middleware chain.
                    $this->handleRouteCallback($route);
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

                // The callback returned without skipThis(): this request has its route, and no later
                // route runs. Middleware ("*" or negated) never answers the request: alone it gives 404.
                if (!$route->isMiddleware) {
                    $routeRan = true;
                    break;
                }
            }

            if (!$route->isMiddleware) {
                // The methods of the path-matching routes that did not skipThis(), for a 405
                foreach ((array)$route->method as $method) {
                    // Only the keys are read, so storing false is an equivalent mutant.
                    // @infection-ignore-all
                    $allowedMethods[$method] = true;
                }
            }
        }

        // Handle our 404/405 conditions. A chunked response has answered the request already
        // (its status line may be on the wire, and it is locked), so it gets neither.
        if (!$routeRan && !$this->response->isChunked()) {
            if ($allowedMethods) {
                $allowed = array_keys($allowedMethods);
                // Add our methods to our allowed headers
                $this->response->header('Allow', implode(', ', $allowed));

                if ($requestMethod != HttpMethod::OPTIONS->name) {
                    throw HttpException::methodNotAllowed($allowed);
                }
            } else {
                throw HttpException::createFromCode(404);
            }
        }
    }

    /**
     * Puts the params a route pattern captured into the named params of the request
     *
     * RFC 3986: percent-encoded octets are decoded without converting '+' to space. Only string-keyed (named)
     * captures are merged; int keys are positional regex groups (full match, unnamed groups) and not
     * meaningful named params. A null value is an optional param absent from the URI: it sets no key, so a GET or
     * POST param with the same name, or the value set by an earlier route, stays visible.
     *
     * @param array<int|string, string|null> $params The captured params of one route
     */
    private function mergeRouteParams(array $params): void
    {
        $decoded = [];
        foreach ($params as $key => $value) {
            if (is_int($key) || $value === null) {
                continue;
            }
            $decoded[$key] = rawurldecode($value);
        }
        if ([] === $decoded) {
            return;
        }
        // array_replace(): a numeric-string key of an earlier route stays as it is, where array_merge() renumbers.
        // The request gets a new collection, so one that an earlier callback holds keeps its values.
        $named = $this->request->paramsNamed()->values;
        $this->request->setParamsNamed([] === $named ? $decoded : array_replace($named, $decoded));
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
     * @throws RouteCacheException When the route cache is loaded and the route factory builds the named route
     *                             with another path or name than the cache holds
     */
    public function getPathFor(string $route_name, ?array $params = null, bool $flatten_regex = true): string
    {
        $error = 'No such route with name: ' . $route_name;
        $cache = $this->cacheHoldingTheRoutes();
        if ($cache !== null) {
            // The names come from the cache: only the route found is built. After routes(), the collection
            // holds the cached routes and those added to it, so the names come from there.
            $duplicate = $cache->firstDuplicateName();
            if ($duplicate !== null) {
                throw DuplicateRouteNameException::create(
                    $duplicate[0],
                    $this->routeIndex->routeAt($duplicate[1]),
                    $this->routeIndex->routeAt($duplicate[2])
                );
            }
            $ordinal = $cache->ordinalNamed($route_name) ?? throw new OutOfBoundsException($error);

            return RouteRegexCompiler::getPathFor($this->routeIndex->routeAt($ordinal), $params, $flatten_regex);
        }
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
     *
     * @return void
     * @throws Throwable What the callback throws, or LockedResponseException if it returns another
     *                   response after the current one was chunked
     */
    private function handleRouteCallback(Route $route): void
    {
        // Handle the callback
        $returned = call_user_func(
            $route->callback, // Instead of relying on the slower "invoke" magic
            $this->request,
            $this->response,
            $this->service,
            $this->app,
            $this // Pass the Router instance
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
     * Sets the error callback
     *
     * It replaces the one set before: only the callback set last runs. It gets ($router, $message,
     * $exception_class, $throwable), on a response whose code is 500 unless it is locked. It must return true
     * when it handled the exception: with any other value the exception leaves dispatch() or handle() after the
     * callback. A string that is not callable when an error comes is a redirect target: the response redirects
     * there, and the exception is handled.
     *
     * @param callable|string $callback The callable function to run when an error comes
     *
     * @return void
     * @throws InvalidCallableException When the callback is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public function onError(callable|string $callback): void
    {
        $this->routeCache?->markSetup();
        // Checked here, in the Router scope (see CallableResolver::closureOrThrow()). A string that is not
        // callable yet stays a string: the error handlers decide between a function and a redirect target
        $this->errorHandlers->onError(
            is_callable($callback) ? CallableResolver::closureOrThrow($callback, 'error callback') : $callback
        );
    }

    /**
     * Routes an exception through the error callbacks: see ErrorHandlers::error()
     *
     * @param Throwable $throwable
     * @return void
     * @throws Throwable
     */
    private function error(Throwable $throwable): void
    {
        $this->errorHandlers->error($throwable, $this, $this->response);
    }

    /**
     * Adds an HTTP error callback. Every HTTP error callback runs, the one added last first.
     *
     * A callable gets ($code, $router, $http_exception); on a 405 built by the router,
     * $http_exception->getAllowedMethods() lists the methods the URI allows. A Route gets the
     * route callback args.
     *
     * @param callable $callback The callable, or Route, to run when an HTTP error comes
     *
     * @return void
     * @throws InvalidCallableException When the callback is a method that is not public and no __call() or
     *                                  __callStatic() takes the call
     */
    public function onHttpError(callable $callback): void
    {
        $this->routeCache?->markSetup();
        // A Route stays a Route: the HTTP error handlers run it as a route, with the route callback args
        $this->errorHandlers->onHttpError(
            $callback instanceof Route ? $callback : CallableResolver::closureOrThrow($callback, 'HTTP error callback')
        );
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
        $this->routeCache?->markSetup();
        $this->afterFilterCallbacks->enqueue(CallableResolver::closureOrThrow($callback, 'after dispatch callback'));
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
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function options(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::OPTIONS->name, $path, $callback, $name);
    }

    /**
     * HEAD alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function head(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::HEAD->name, $path, $callback, $name);
    }

    /**
     * GET alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function get(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::GET->name, $path, $callback, $name);
    }

    /**
     * POST alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function post(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::POST->name, $path, $callback, $name);
    }

    /**
     * PUT alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function put(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::PUT->name, $path, $callback, $name);
    }

    /**
     * DELETE alias for "respond()"
     *
     * @param string $path
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     * @see Router::respond()
     */
    public function delete(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::DELETE->name, $path, $callback, $name);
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
     * @param callable|array<mixed>|string|null $callback
     * @param string|null $name Route name, for getPathFor()
     *
     * @throws InvalidCallableException
     * @throws InvalidArgumentException
     */
    public function patch(
        string $path = Route::STAR_PATH,
        callable|array|string|null $callback = null,
        ?string $name = null
    ): void {
        $this->respond(HttpMethod::PATCH->name, $path, $callback, $name);
    }
}
