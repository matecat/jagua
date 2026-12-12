<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use InvalidArgumentException;
use JsonException;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Tests\Support\MateCatRouteTable;
use PHPUnit\Framework\TestCase;

/**
 * Pins how the MateCat route table dispatches. Any routing change that MateCat could see shows
 * up as a diff of tests/fixtures/matecat/dispatch.expected.txt.
 *
 * After an intended change, regenerate the expected file and review its diff:
 *
 *     UPDATE_MATECAT_DUMP=1 ./vendor/bin/phpunit tests/Matecat/Tests/Jagua/MateCatRouteTableTest.php
 */
class MateCatRouteTableTest extends TestCase
{
    /**
     * @throws JsonException
     */
    public function testTheFixtureHoldsTheWholeRouteTable(): void
    {
        $routes = MateCatRouteTable::routes();

        // 359 MateCat routes, the CORS and OPTIONS catch-alls, and one plugin route.
        $this->assertCount(362, $routes);
        $this->assertSame(['method' => null, 'namespace' => '', 'path' => '*'], $routes[0]);
        $this->assertSame(['method' => 'OPTIONS', 'namespace' => '', 'path' => '*'], $routes[1]);
    }

    /**
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    public function testTheReplayedRoutesKeepTheirNamespaceAndPath(): void
    {
        $router = (new MateCatRouteTable())->build();

        $registered = [];
        foreach ($router->routes() as $route) {
            $registered[] = [
                'method' => $route->method,
                'namespace' => $route->namespace,
                'path' => $route->originalPath,
            ];
        }

        $this->assertSame(MateCatRouteTable::routes(), $registered);
    }

    /**
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws LockedResponseException
     */
    public function testDispatchMatchesTheExpectedDump(): void
    {
        $dump = implode("\n", (new MateCatRouteTable())->dump()) . "\n";

        if (getenv('UPDATE_MATECAT_DUMP') === '1') {
            file_put_contents(MateCatRouteTable::EXPECTED_DUMP_FILE, $dump);
        }

        $this->assertSame((string)file_get_contents(MateCatRouteTable::EXPECTED_DUMP_FILE), $dump);
    }
}
