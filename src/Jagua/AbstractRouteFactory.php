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

use InvalidArgumentException;
use Matecat\Jagua\Routes\Route;

/**
 * AbstractRouteFactory
 *
 * Abstract class for a factory for building new Route instances
 */
abstract class AbstractRouteFactory
{

    /**
     * Properties
     */

    /**
     * The namespace of which to collect the routes in
     * when matching, so you can define routes under a
     * common endpoint
     *
     * @type string
     */
    protected string $namespace = '';

    /**
     * Methods
     */

    /**
     * Constructor
     *
     * @param ?string $namespace The initial namespace to set
     */
    public function __construct(?string $namespace = '')
    {
        $this->namespace = $namespace ?? '';
    }

    /**
     * Gets the value of namespace
     *
     * @return string
     */
    public function getNamespace(): string
    {
        return $this->namespace;
    }

    /**
     * Sets the value of namespace
     *
     * @param string $namespace The namespace from which to collect the Routes under
     *
     * @return static
     */
    public function setNamespace(string $namespace): static
    {
        $this->namespace = $namespace;

        return $this;
    }

    /**
     * Append a namespace to the current namespace
     *
     * @param string $namespace The namespace from which to collect the Routes under
     *
     * @return static
     */
    public function appendNamespace(string $namespace): static
    {
        $this->namespace .= $namespace;

        return $this;
    }

    /**
     * Build factory method
     *
     * This method should be implemented to return a Route instance
     *
     * @param callable $callback Callable callback method to execute on route match
     * @param string $path Route URI path to match
     * @param string|array<string>|null $method HTTP Method to match
     * @param string|null $name The name of the route
     *
     * @return Route
     */
    abstract public function build(
        callable $callback,
        string $path = '',
        string|array|null $method = null,
        ?string $name = null
    ): Route;

    /**
     * Builds a route in the namespace of this factory. A build() that changes the path or the name calls it
     * with the changed values, so it does not have to pass the namespace to the Route constructor itself.
     *
     * @param callable $callback The callback to run when the route matches
     * @param string|null $path The path to match
     * @param string|array<string>|null $method The HTTP method or methods to match
     * @param string|null $name The name of the route
     *
     * @throws InvalidArgumentException If the HTTP method is not valid, the path is "!*", or the name is empty
     */
    protected function newRoute(
        callable $callback,
        ?string $path,
        string|array|null $method,
        ?string $name
    ): Route {
        return new Route($callback, $path, $method, $this->namespace, $name);
    }
}
