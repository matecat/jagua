<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use InvalidArgumentException;
use Matecat\Jagua\Routes\MatchResult;
use Matecat\Jagua\Routes\Route;

/**
 * MatchResultTest
 */
class MatchResultTest extends AbstractJaguaTestCase
{
    /**
     * The middleware comes first, then the other routes, each list keeping its registration ordinals,
     * even when a middleware was registered after a route.
     *
     * @throws InvalidArgumentException
     */
    public function testInRunOrderPutsTheMiddlewareFirst(): void
    {
        $users = new Route(fn() => null, '/users', 'GET');
        $middleware = new Route(fn() => null);
        $posts = new Route(fn() => null, '/posts', 'GET');

        $result = new MatchResult([3 => $middleware], [1 => $users, 5 => $posts], []);

        $this->assertSame([3 => $middleware, 1 => $users, 5 => $posts], $result->inRunOrder());
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testInRunOrderWithoutMiddlewareGivesTheRoutes(): void
    {
        $users = new Route(fn() => null, '/users', 'GET');

        $result = new MatchResult([], [1 => $users], []);

        $this->assertSame([1 => $users], $result->inRunOrder());
    }
}
