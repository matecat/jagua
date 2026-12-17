<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Routes;

use Closure;
use Matecat\Jagua\AbstractRouteFactory;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Exceptions\RouteCacheException;

/**
 * Builds the routes of a loaded route cache, as respond() built them when the cache was recorded
 *
 * The route index keeps build() for as long as it lives. The builder holds no Router, so an index that outlives
 * its Router still builds the cached routes.
 *
 * @internal Router uses it.
 */
final class CachedRouteBuilder
{
    /**
     * @param RouteCache $cache The loaded cache
     * @param AbstractRouteFactory $routeFactory The route factory of the Router, which respond() uses too
     * @param Closure(callable|string|array<mixed>): Closure $wrapCallback Turns a stored callback into the Closure a
     *                                                                    Route runs, as respond() does; throws
     *                                                                    InvalidCallableException
     */
    public function __construct(
        private readonly RouteCache $cache,
        private readonly AbstractRouteFactory $routeFactory,
        private readonly Closure $wrapCallback
    ) {
    }

    /**
     * Builds the route of a cache entry: the same Closure, the same route factory call with the namespace of the
     * entry
     *
     * The route must come out with the path and the name the cache holds: a route factory whose output changes
     * between requests would put a route where the index does not expect it.
     *
     * @param int $ordinal The ordinal of the route
     *
     * @throws RouteCacheException When the entry is a closure route, the stored callback is no longer callable,
     *                             or the route factory builds another path or name than the cache holds
     */
    public function build(int $ordinal): Route
    {
        [
            RouteCache::ENTRY_METHOD => $method,
            RouteCache::ENTRY_PATH => $path,
            RouteCache::ENTRY_NAMESPACE => $namespace,
            RouteCache::ENTRY_SOURCE => $source,
            RouteCache::ENTRY_NAME => $name,
            RouteCache::ENTRY_OUTPUT => $output,
            RouteCache::ENTRY_BUILT_NAME => $builtName,
        ] = $this->cache->entry($ordinal);
        if ($source === null) {
            throw new RouteCacheException(sprintf(
                'Route #%d ("%s") is a closure route the route file has not registered yet',
                $ordinal,
                $output
            ));
        }
        try {
            $closure = ($this->wrapCallback)($source);
        } catch (InvalidCallableException $e) {
            // A function a deploy removed while the cache file stayed
            throw new RouteCacheException(sprintf(
                'The cached route #%d ("%s") has a callback that is no longer callable: %s',
                $ordinal,
                $output,
                var_export($source, true)
            ), previous: $e);
        }
        $previous = $this->routeFactory->getNamespace();
        $this->routeFactory->setNamespace($namespace);
        try {
            $route = $this->routeFactory->build($closure, $path, $method, $name);
        } finally {
            $this->routeFactory->setNamespace($previous);
        }
        $built = $route->namespace . $route->originalPath;
        if ($built !== $output || $route->getName() !== $builtName) {
            throw new RouteCacheException(sprintf(
                'The route factory built the cached route #%d as "%s"%s, but the route cache holds "%s"%s: the route '
                . 'factory must build the same path and name for the same inputs, or the route cache must be off',
                $ordinal,
                $built,
                self::nameNote($route->getName()),
                $output,
                self::nameNote($builtName)
            ));
        }

        return $route;
    }

    /**
     * The name of a route as an error message shows it: " (name: user)", or "" for no name
     *
     * @param string|null $name The name
     */
    private static function nameNote(?string $name): string
    {
        return $name === null ? '' : ' (name: ' . $name . ')';
    }
}
