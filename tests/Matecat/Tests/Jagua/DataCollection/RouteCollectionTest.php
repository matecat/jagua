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

namespace Matecat\Jagua\Tests\DataCollection;

use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Tests\AbstractJaguaTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use InvalidArgumentException;

/**
 * RouteCollectionTest
 */
class RouteCollectionTest extends AbstractJaguaTestCase
{

    /*
     * Data Providers and Methods
     */

    /**
     * @return array{0: array{Route, Route, Route}}
     * @throws InvalidArgumentException
     */
    public static function sampleDataProvider(): array
    {
        $sample_route = new Route(
            function () {
                echo 'woot!';
            },
            '/test/path',
            'PUT',
            'true'
        );

        $sample_other_route = new Route(
            function () {
                echo 'huh?';
            },
            '/test/dafuq',
            'HEAD',
            ''
        );

        $sample_named_route = new Route(
            function () {
                echo 'TREVOR!';
            },
            '/trevor/is/weird',
            'OPTIONS',
            null,
            false,
            'trevor'
        );


        return [[$sample_route, $sample_other_route, $sample_named_route]];
    }


    /*
     * Tests
     */

    /**
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testSet(Route $sample_route, Route $sample_other_route, Route $sample_named_route): void
    {
        // Create our collection with NO data
        $routes = new RouteCollection();

        // Set our data from our test data
        $routes->set('first', $sample_route);

        $this->assertSame($sample_route, $routes->get('first'));
        $this->assertInstanceOf(Route::class, $routes->get('first'));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testSetCallableConvertsToRoute(): void
    {
        // Create our collection with NO data
        $routes = new RouteCollection();

        // Set our data
        $routes->set(
            'first',
            function () {
            }
        );

        $this->assertNotSame('value', $routes->get('first'));
        $this->assertInstanceOf(Route::class, $routes->get('first'));
    }

    /**
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testConstructorRoutesThroughAdd(Route $sample_route, Route $sample_other_route, Route $sample_named_route): void
    {
        $extra_route = new Route(
            function () {
            }
        );
        $array_of_route_instances = [
            'a' => $sample_route,
            'b' => $sample_other_route,
            'c' => $extra_route,
        ];

        // Create our collection
        $routes = new RouteCollection($array_of_route_instances);
        $this->assertSame(array_values($array_of_route_instances), array_values($routes->all()));
        $this->assertNotSame(array_keys($array_of_route_instances), $routes->keys());

        foreach ($routes as $route) {
            $this->assertInstanceOf(Route::class, $route);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    #[DataProvider('sampleDataProvider')]
    public function testAddRoute(Route $sample_route, Route $sample_other_route, Route $sample_named_route): void
    {
        $array_of_routes = [
            $sample_route,
            $sample_other_route,
        ];

        // Create our collection
        $routes = new RouteCollection();

        foreach ($array_of_routes as $route) {
            $routes->addRoute($route);
        }

        $this->assertSame($array_of_routes, array_values($routes->all()));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testAddCallableConvertsToRoute(): void
    {
        // Create our collection with NO data
        $routes = new RouteCollection();

        $callable = function () {
        };

        // Add our data
        $routes->add($callable);

        $this->assertNotSame($callable, current($routes->all()));
        $this->assertInstanceOf(Route::class, current($routes->all()));
    }

    /**
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    #[DataProvider('sampleDataProvider')]
    public function testPrepareNamed(Route $sample_route, Route $sample_other_route, Route $sample_named_route): void
    {
        $array_of_routes = [
            'a' => $sample_route,
            'b' => $sample_other_route,
            'c' => $sample_named_route,
        ];

        $route_name = $sample_named_route->getName();
        $this->assertNotNull($route_name);

        // Create our collection
        $routes = new RouteCollection($array_of_routes);

        $original_keys = $routes->keys();

        // Prepare the named routes
        $routes->prepareNamed();

        $this->assertNotSame($original_keys, $routes->keys());
        $this->assertSame(count($original_keys), count($routes->keys()));
        $this->assertSame($sample_named_route, $routes->get($route_name));
    }

    /**
     * A merge the collection cannot key itself makes the next prepareNamed() build the keys again.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testMergeMakesPrepareNamedBuildTheKeysAgain(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $named = new Route(fn() => null, '/a', name: 'a');
        $unnamed = new Route(fn() => null, '/b');

        $routes->merge([$named, $unnamed], true);

        $this->assertSame([$named, $unnamed], $routes->all());
        $this->assertSame(
            ['a' => $named, spl_object_hash($unnamed) => $unnamed],
            $routes->prepareNamed()->all()
        );
    }

    /**
     * With the name keys built, merge() keys a list of routes itself, so prepareNamed() has nothing to rebuild.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testMergeKeysTheRoutesWhenTheNameKeysAreBuilt(): void
    {
        $first = new Route(fn() => null, '/first', name: 'first');
        $routes = new RouteCollection();
        $routes->addRoute($first);
        $routes->prepareNamed();
        $named = new Route(fn() => null, '/a', name: 'a');
        $unnamed = new Route(fn() => null, '/b');

        $routes->merge([$named, $unnamed, $named]);

        $this->assertSame(
            ['first' => $first, 'a' => $named, spl_object_hash($unnamed) => $unnamed],
            $routes->all()
        );
    }

    /**
     * A merge the collection keys itself keeps the name keys valid: the next addRoute() keys its route at once too.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testMergeKeyedByTheCollectionKeepsTheNameKeysValid(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $merged = new Route(fn() => null, '/merged', name: 'merged');
        $added = new Route(fn() => null, '/added', name: 'added');

        $routes->merge([$merged]);
        $routes->addRoute($added);

        $this->assertSame(['merged' => $merged, 'added' => $added], $routes->all());
    }

    /**
     * From the first route whose name another route holds, merge() keys the routes by their hash
     * until prepareNamed(), which reports it.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testMergeLeavesADuplicateNameToPrepareNamed(): void
    {
        $held = new Route(fn() => null, '/held', name: 'a');
        $routes = new RouteCollection();
        $routes->addRoute($held);
        $routes->prepareNamed();
        $before = new Route(fn() => null, '/before');
        $duplicate = new Route(fn() => null, '/duplicate', name: 'a');
        $after = new Route(fn() => null, '/after');

        $routes->merge([$before, $duplicate, $after]);

        $this->assertSame(
            [
                'a' => $held,
                spl_object_hash($before) => $before,
                spl_object_hash($duplicate) => $duplicate,
                spl_object_hash($after) => $after,
            ],
            $routes->all()
        );
        $this->expectException(DuplicateRouteNameException::class);
        $routes->prepareNamed();
    }

    /**
     * merge() converts a callable into a Route, as set() does, and keys it.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testMergeConvertsACallableToARoute(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();

        $routes->merge(['strlen']);

        $route = current($routes->all());
        $this->assertInstanceOf(Route::class, $route);
        $this->assertSame([spl_object_hash($route) => $route], $routes->all());
    }

    /**
     * merge() refuses a value that is neither a Route nor a callable, as set() does.
     *
     * @throws InvalidArgumentException
     */
    public function testMergeRefusesAValueThatIsNotACallable(): void
    {
        $routes = new RouteCollection();

        $this->expectException(\TypeError::class);
        $routes->merge(['not a callable']);
    }

    /**
     * replace() converts a callable into a Route and refuses any other value, as set() does.
     *
     * @throws InvalidArgumentException
     */
    public function testReplaceConvertsACallableToARoute(): void
    {
        $routes = new RouteCollection();

        $routes->replace(['key' => 'strlen']);

        $this->assertInstanceOf(Route::class, $routes->get('key'));
        $this->expectException(\TypeError::class);
        $routes->replace(['key' => 'not a callable']);
    }

    /**
     * With the name keys built, addRoute() keys the route by its name at once.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testAddRouteKeysANamedRouteWhenTheNameKeysAreBuilt(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $named = new Route(fn() => null, '/a', name: 'a');

        $routes->addRoute($named);

        $this->assertSame(['a' => $named], $routes->all());
    }

    /**
     * addRoute() leaves a duplicate name to prepareNamed(), which reports it.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testAddRouteLeavesADuplicateNameToPrepareNamed(): void
    {
        $held = new Route(fn() => null, '/held', name: 'a');
        $routes = new RouteCollection();
        $routes->addRoute($held);
        $routes->prepareNamed();
        $duplicate = new Route(fn() => null, '/duplicate', name: 'a');

        $routes->addRoute($duplicate);

        $this->assertSame(['a' => $held, spl_object_hash($duplicate) => $duplicate], $routes->all());
        $this->expectException(DuplicateRouteNameException::class);
        $routes->prepareNamed();
    }

    /**
     * addRoute() keeps a route named with the object hash of an unnamed route it adds later:
     * both stay, and prepareNamed() reports them.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testAddRouteKeepsARouteNamedWithTheObjectHashOfTheAddedRoute(): void
    {
        $unnamed = new Route(fn() => null, '/unnamed');
        $hash = spl_object_hash($unnamed);
        $held = new Route(fn() => null, '/held', name: $hash);
        $routes = new RouteCollection();
        $routes->addRoute($held);
        $routes->prepareNamed();

        $routes->addRoute($unnamed);

        $this->assertSame([$hash => $held, $hash . '#' => $unnamed], $routes->all());
        $this->expectException(DuplicateRouteNameException::class);
        $routes->prepareNamed();
    }

    /**
     * Without built name keys, addRoute() keeps a route named with the object hash of the route it adds.
     *
     * @throws InvalidArgumentException
     */
    public function testAddRouteWithoutNameKeysKeepsARouteNamedWithTheObjectHash(): void
    {
        $unnamed = new Route(fn() => null, '/unnamed');
        $hash = spl_object_hash($unnamed);
        $held = new Route(fn() => null, '/held', name: $hash);
        $routes = new RouteCollection();
        $routes->set($hash, $held);

        $routes->addRoute($unnamed);

        $this->assertSame([$hash => $held, $hash . '#' => $unnamed], $routes->all());
    }

    /**
     * A key set() gives holds until the next prepareNamed(), which keys the route by its name.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testSetKeyHoldsUntilTheNextPrepareNamed(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $custom = new Route(fn() => null, '/custom', name: 'name');
        $routes->set('custom', $custom);
        $merged = new Route(fn() => null, '/merged', name: 'merged');

        $routes->merge([$merged]);

        $this->assertSame(['custom' => $custom, 0 => $merged], $routes->all());
        $this->assertSame(['name' => $custom, 'merged' => $merged], $routes->prepareNamed()->all());

        // The build gave every key again: the next merge keys the route itself
        $last = new Route(fn() => null, '/last', name: 'last');
        $routes->merge([$last]);
        $this->assertSame(['name' => $custom, 'merged' => $merged, 'last' => $last], $routes->all());
    }

    /**
     * A key set() gives holds for addRoute() too: the added route waits for the next prepareNamed().
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testAddRouteAfterSetLeavesTheKeysToPrepareNamed(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $custom = new Route(fn() => null, '/custom', name: 'name');
        $routes->set('custom', $custom);
        $added = new Route(fn() => null, '/added', name: 'added');

        $routes->addRoute($added);

        $this->assertSame(['custom' => $custom, spl_object_hash($added) => $added], $routes->all());
        $this->assertSame(['name' => $custom, 'added' => $added], $routes->prepareNamed()->all());
    }

    /**
     * Keys replace() gives hold until the next prepareNamed(), which keys every route by its name or hash.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testReplaceKeysHoldUntilTheNextPrepareNamed(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $replaced = new Route(fn() => null, '/replaced', name: 'name');
        $unnamed = new Route(fn() => null, '/unnamed');

        $routes->replace(['custom' => $replaced, 'other' => $unnamed]);

        $this->assertSame(['custom' => $replaced, 'other' => $unnamed], $routes->all());
        $this->assertSame(
            ['name' => $replaced, spl_object_hash($unnamed) => $unnamed],
            $routes->prepareNamed()->all()
        );
    }

    /**
     * Keys an associative merge() gives hold until the next prepareNamed(), which keys the routes by their names.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testAssociativeMergeKeysHoldUntilTheNextPrepareNamed(): void
    {
        $routes = new RouteCollection();
        $routes->prepareNamed();
        $merged = new Route(fn() => null, '/merged', name: 'name');

        $routes->merge(['custom' => $merged]);

        $this->assertSame(['custom' => $merged], $routes->all());
        $this->assertSame(['name' => $merged], $routes->prepareNamed()->all());
    }

    /**
     * Renaming a route the collection indexed by name leaves the next merge() to a full build, which keys the new name.
     *
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    public function testRenamingANameIndexedRouteLeavesTheNextMergeToAFullBuild(): void
    {
        $held = new Route(fn() => null, '/held', name: 'old');
        $routes = new RouteCollection();
        $routes->addRoute($held);
        $routes->prepareNamed();
        $held->setName('new');
        $merged = new Route(fn() => null, '/merged', name: 'merged');

        $routes->merge([$merged]);

        $this->assertSame(['old' => $held, 0 => $merged], $routes->all());
        $this->assertSame(['new' => $held, 'merged' => $merged], $routes->prepareNamed()->all());
    }

    /**
     * Only a route a collection indexed by its name counts as a name change: until then the next build reads its name.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testOnlyANameIndexedRouteCountsAsANameChange(): void
    {
        $stores = [
            'set()' => static fn(RouteCollection $routes, Route $route) => $routes->set('key', $route),
            'replace()' => static fn(RouteCollection $routes, Route $route) => $routes->replace(['key' => $route]),
            'merge() before the build' => static fn(RouteCollection $routes, Route $route) => $routes->merge([$route]),
            'hard merge()' => static fn(RouteCollection $routes, Route $route) => $routes->merge([$route], true),
            'addRoute() before the build' => static fn(RouteCollection $routes, Route $route) => $routes->addRoute($route),
            'set() after the build' => static fn(RouteCollection $routes, Route $route) => $routes->prepareNamed()->set('key', $route),
            'addRoute() on cloneEmpty()' => static fn(RouteCollection $routes, Route $route) => $routes->prepareNamed()->cloneEmpty()->addRoute($route),
        ];
        $keys = [
            'prepareNamed() after addRoute()' => static fn(RouteCollection $routes, Route $route) => $routes->addRoute($route)->prepareNamed(),
            'addRoute() after the build' => static fn(RouteCollection $routes, Route $route) => $routes->prepareNamed()->addRoute($route),
            'merge() after the build' => static fn(RouteCollection $routes, Route $route) => $routes->prepareNamed()->merge([$route]),
        ];

        foreach ([0 => $stores, 1 => $keys] as $counted => $calls) {
            foreach ($calls as $case => $call) {
                $route = new Route(fn() => null, '/route');
                $call(new RouteCollection(), $route);
                $before = Route::nameChanges();
                $route->setName('route');
                $this->assertSame($before + $counted, Route::nameChanges(), $case);
            }
        }
    }

    /**
     * cloneEmpty() gives a collection with no name keys built, as Router::dispatch() uses for the matched
     * routes: addRoute() keys a route by its hash there and never indexes it by its name.
     *
     * @throws DuplicateRouteNameException
     * @throws InvalidArgumentException
     */
    public function testAddRouteOnCloneEmptyKeysByTheObjectHash(): void
    {
        $routes = new RouteCollection();
        $routes->addRoute(new Route(fn() => null, '/held', name: 'held'));
        $route = new Route(fn() => null, '/route', name: 'route');

        $matched = $routes->prepareNamed()->cloneEmpty();
        $matched->addRoute($route);

        $this->assertSame([spl_object_hash($route) => $route], $matched->all());
        $before = Route::nameChanges();
        $route->setName('renamed');
        $this->assertSame($before, Route::nameChanges());
    }

    /**
     * merge() appends like DataCollection::merge(): a merged route does not replace the route with its key.
     *
     * @throws InvalidArgumentException
     */
    public function testMergeAppendsTheRoutesByDefault(): void
    {
        $first = new Route(fn() => null, '/a');
        $second = new Route(fn() => null, '/b');
        $routes = new RouteCollection();
        $routes->set('0', $first);

        $routes->merge([$second]);

        $this->assertSame([$first, $second], $routes->all());
    }

    /**
     * @throws InvalidArgumentException
     * @throws DuplicateRouteNameException
     */
    #[DataProvider('sampleDataProvider')]
    public function testRouteOrderDoesntChangeAfterPreparing(Route $sample_route, Route $sample_other_route, Route $sample_named_route): void
    {
        $array_of_routes = ['a' => $sample_route, 'b' => $sample_other_route, 'c' => $sample_named_route];

        // Set the number of times we should loop
        $loop_num = 10;

        // Loop a set number of times to check different permutations
        for ($i = 0; $i < $loop_num; $i++) {
            // Shuffle the sample routes array
            $shuffled = $array_of_routes;
            shuffle($shuffled);

            // Create our collection and prepare the routes
            $routes = new RouteCollection(['a' => $shuffled[0], 'b' => $shuffled[1], 'c' => $shuffled[2]]);
            $routes->prepareNamed();

            $this->assertSame(
                array_values($routes->all()),
                $shuffled
            );
        }
    }
}
