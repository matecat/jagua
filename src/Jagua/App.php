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

use BadMethodCallException;
use Matecat\Jagua\Exceptions\DuplicateServiceException;
use Matecat\Jagua\Exceptions\UnknownServiceException;

/**
 * App
 */
final class App
{

    /**
     * @var array<string, callable> $services The lazy service register
     */
    protected array $services = [];

    /**
     * Magic "__get" method
     *
     * Allows the ability to arbitrarily request a service from this instance
     * while treating it as an instance property
     *
     * This checks the lazy service register and automatically calls the registered
     * service method
     *
     * @param string $name The name of the service
     *
     * @return mixed
     * @throws UnknownServiceException  If a non-registered service is attempted to fetched
     */
    public function __get(string $name): mixed
    {
        if (!isset($this->services[$name])) {
            throw new UnknownServiceException('Unknown service ' . $name);
        }
        $service = $this->services[$name];

        return $service();
    }

    /**
     * Magic "__call" method
     *
     * Allows the ability to arbitrarily call a property as a callable method
     * Allow callbacks to be assigned as properties and called like normal methods
     *
     * @param string $method The callable method to execute
     * @param mixed[] $args The argument arrays to pass to our callback
     *
     * @return mixed
     * @throws BadMethodCallException   If a non-registered method is attempted to be called
     * @noinspection PhpPluralMixedCanBeReplacedWithArrayInspection
     */
    public function __call(string $method, array $args): mixed
    {
        if (!isset($this->services[$method])) {
            throw new BadMethodCallException('Unknown method ' . $method . '()');
        }

        return call_user_func_array($this->services[$method], $args);
    }

    /**
     * Register a lazy service
     *
     * @param string $name The name of the service
     * @param callable $closure The callable function to execute when requesting our service
     *
     * @return void
     * @throws DuplicateServiceException    If an attempt is made to register two services with the same name
     */
    public function register(string $name, callable $closure): void
    {
        if (isset($this->services[$name])) {
            throw new DuplicateServiceException('A service is already registered under ' . $name);
        }

        $this->services[$name] = function () use ($closure) {
            static $instance;
            if (null === $instance) {
                $instance = $closure(func_get_args());
            }

            return $instance;
        };
    }
}
