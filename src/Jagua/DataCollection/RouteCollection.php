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

namespace Matecat\Jagua\DataCollection;

use InvalidArgumentException;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Routes\Route;

/**
 * RouteCollection
 *
 * A DataCollection for Routes
 *
 * prepareNamed() builds the name keys: every route keyed by its name, or by its object hash when
 * unnamed, in the collection's order. Router::getPathFor() looks a route up by these keys.
 */
class RouteCollection extends DataCollection
{

    /**
     * @var bool $isNamePrepared Whether the named routes have been prepared
     */
    protected bool $isNamePrepared = false;

    /**
     * @var int $preparedNameChanges Route::nameChanges() at the last prepareNamed() build
     */
    protected int $preparedNameChanges = 0;

    /**
     * Methods
     */

    /**
     * Constructor
     *
     * @override DataCollection::__construct()
     * @param array<string, Route> $routes The routes of this collection
     * @throws InvalidArgumentException
     */
    public function __construct(array $routes = [])
    {
        parent::__construct();
        foreach ($routes as $value) {
            $this->add($value);
        }
    }

    /**
     * Set a route
     *
     * {@inheritdoc}
     *
     * A value may either be a callable or a Route instance;
     * a callable is converted into a Route.
     * The key holds until the next prepareNamed().
     *
     * @param string $key The key of the route to set
     * @param mixed $value The value of the route to set
     *
     * @return static
     * @throws InvalidArgumentException
     * @see DataCollection::set()
     * @see RouteCollection::prepareNamed()
     */
    public function set(string $key, mixed $value): static
    {
        // The key may differ from the route name: the next prepareNamed() must build the keys again
        $this->isNamePrepared = false;

        return parent::set($key, self::toRoute($value));
    }

    /**
     * Replace the collection's routes
     *
     * A value may either be a callable or a Route instance, as in set().
     * The keys hold until the next prepareNamed().
     *
     * @param array<array-key, mixed> $attributes The routes to replace the collection's with
     *
     * @return static
     * @throws InvalidArgumentException
     * @see DataCollection::replace()
     * @see RouteCollection::prepareNamed()
     */
    public function replace(array $attributes = []): static
    {
        $this->isNamePrepared = false;

        return parent::replace(self::toRoutes($attributes));
    }

    /**
     * Add a route instance to the collection
     *
     * With the name keys built and valid, the route is keyed at once by its name, or by its
     * object hash when unnamed. Otherwise it is keyed by its object hash until the next
     * prepareNamed(), which also reports a name that another route holds.
     *
     * @param Route $route
     *
     * @return static
     * @throws InvalidArgumentException
     */
    public function addRoute(Route $route): static
    {
        if ($this->hasValidNameKeys() && $this->keyRoute($route)) {
            return $this;
        }

        // The next prepareNamed() must build the keys again
        $this->isNamePrepared = false;

        // The object hash keeps a route added twice from being stored twice. Another route can hold
        // that key only by a name equal to the hash: keep both under distinct keys, and the next
        // prepareNamed() reports them.
        $key = spl_object_hash($route);
        while (($this->attributes[$key] ?? $route) !== $route) {
            $key .= '#';
        }
        parent::set($key, $route);

        return $this;
    }

    /**
     * Add a route to the collection
     *
     * This allows a more generic form that
     * will take a Route instance, string callable
     * or any other Route class compatible callback
     *
     * @param callable|Route $route
     *
     * @return static
     * @throws InvalidArgumentException
     */
    public function add(callable|Route $route): static
    {
        return $this->addRoute(self::toRoute($route));
    }

    /**
     * Merge routes into the collection
     *
     * A value may either be a callable or a Route instance, as in set(). With the name keys built
     * and valid, a list of routes goes through addRoute(), so merging a few routes into a built
     * collection costs only those routes. Any other merge keeps the keys DataCollection::merge()
     * gives until the next prepareNamed().
     *
     * @param array<array-key, mixed> $attributes The routes to merge
     * @param bool $hard Whether to replace the routes with the same key
     *
     * @return static
     * @throws InvalidArgumentException
     * @see DataCollection::merge()
     * @see RouteCollection::prepareNamed()
     */
    public function merge(array $attributes = [], bool $hard = false): static
    {
        $routes = self::toRoutes($attributes);

        if (!$hard && array_is_list($routes) && $this->hasValidNameKeys()) {
            foreach ($routes as $route) {
                $this->addRoute($route);
            }

            return $this;
        }

        // The merged routes have no name keys yet: the next prepareNamed() must build them
        $this->isNamePrepared = false;

        return parent::merge($routes, $hard);
    }

    /**
     * Whether every key is still the one the last build gave, so a new route can be keyed alone
     *
     * @return bool
     */
    private function hasValidNameKeys(): bool
    {
        return $this->isNamePrepared && $this->preparedNameChanges === Route::nameChanges();
    }

    /**
     * Key a new route as prepareNamed() does
     *
     * @param Route $route
     *
     * @return bool False when another route holds the key: prepareNamed() must rebuild and report it
     */
    private function keyRoute(Route $route): bool
    {
        $key = self::keyOf($route);
        $held = $this->attributes[$key] ?? null;
        if ($held !== null && $held !== $route) {
            return false;
        }

        $route->markNameIndexed();
        $this->attributes[$key] = $route;

        return true;
    }

    /**
     * The key of a route: its name, or its object hash when unnamed
     *
     * @param Route $route
     *
     * @return string
     */
    private static function keyOf(Route $route): string
    {
        return $route->getName() ?? spl_object_hash($route);
    }

    /**
     * Convert a callable into a Route
     *
     * @param mixed $value A callable or a Route
     *
     * @return Route
     * @throws InvalidArgumentException
     */
    private static function toRoute(mixed $value): Route
    {
        return $value instanceof Route ? $value : new Route($value);
    }

    /**
     * Convert every callable among the values into a Route
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, Route>
     * @throws InvalidArgumentException
     */
    private static function toRoutes(array $values): array
    {
        return array_map(self::toRoute(...), $values);
    }

    /**
     * Prepare the named routes in the collection
     *
     * This builds the name keys. They hold until a route is stored under another key (set(),
     * replace(), merge() with string keys or a hard merge) or a route they hold is renamed: the
     * next call builds them again.
     *
     * Thankfully, because routes are all objects, this
     * takes little memory as it's simply moving references around
     *
     * Two different routes with the same name are refused: the second one would silently take
     * the name, so getPathFor() would build the path of a route the caller did not mean.
     *
     * @return static
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException When two different routes have the same name
     */
    public function prepareNamed(): static
    {
        if ($this->hasValidNameKeys()) {
            return $this;
        }

        // Build the keys in a new array so we can keep our order
        $prepared = [];

        foreach ($this->attributes as $route) {
            $key = self::keyOf($route);
            $existing = $prepared[$key] ?? null;
            if ($existing !== null && $existing !== $route) {
                throw DuplicateRouteNameException::create($key, $existing, $route);
            }

            // A later rename of this route must mark the keys stale
            $route->markNameIndexed();
            $prepared[$key] = $route;
        }

        // Replace our collection's items with the prepared ones; every key is now a name or a hash
        parent::replace($prepared);

        // Mark the collection as having processed/normalized named routes so we don't
        // repeat the preparation work on further calls to prepareNamed()
        $this->isNamePrepared = true;
        $this->preparedNameChanges = Route::nameChanges();

        return $this;
    }
}
