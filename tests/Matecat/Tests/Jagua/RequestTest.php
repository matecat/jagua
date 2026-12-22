<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\DataCollection\DataCollection;
use Matecat\Jagua\DataCollection\ReadOnlyDataCollection;
use Matecat\Jagua\Exceptions\ReadOnlyCollectionException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Tests;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Matecat\Jagua\Tests\Mocks\PhpInputStream;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * RequestTest
 */
class RequestTest extends Tests\AbstractJaguaTestCase
{

    public function testConstructorAndGetters(): void
    {
        // Test data
        $params_get = ['a_get_key_name' => 'value'];
        $params_post = ['a_post_key_name' => 'value'];
        $cookies = ['a_cookie_key_name' => 'value'];
        $server = ['a_server_key_name' => 'value'];
        $files = json_decode(
            '{
                "file": {
                    "name": [
                        "ICU - EN.jsont2"
                    ],
                    "full_path": [
                        "ICU - EN.jsont2"
                    ],
                    "type": [
                        "application\/octet-stream"
                    ],
                    "tmp_name": [
                        "\/tmp\/phprv3qbM"
                    ],
                    "error": [
                        0
                    ],
                    "size": [
                        6633
                    ]
                },
                "file1": {
                    "name": "Multiple ICU cases - EN.txt",
                    "full_path": "Multiple ICU cases - EN.txt",
                    "type": "text\/plain",
                    "tmp_name": "\/tmp\/phpT7J0qV",
                    "error": 0,
                    "size": 1165
                }
            }',
            true
        );
        $body = 'body';

        // Create the request
        $request = new Request(
            $params_get,
            $params_post,
            $cookies,
            $server,
            $files,
            $body
        );

        // Make sure our data's the same
        $this->assertSame($params_get, $request->paramsGet()->all());
        $this->assertSame($params_post, $request->paramsPost()->all());
        $this->assertSame($cookies, $request->cookies()->all());
        $this->assertSame($server, $request->server()->all());
        $this->assertSame($files, $request->files()->all());
        $this->assertSame($body, $request->body());
    }

    public function testGlobalsCreation(): void
    {
        // Create a unique key
        $key = uniqid();

        // Test data
        $_GET = array_merge($_GET, [$key => 'get']);
        $_POST = array_merge($_POST, [$key => 'post']);
        $_COOKIE = array_merge($_COOKIE, [$key => 'cookies']);
        $_SERVER = array_merge($_SERVER, [$key => 'server']);
        $_FILES = array_merge($_FILES, [$key => 'files']);

        // Create the request
        $request = Request::createFromGlobals();

        // Make sure our data's the same
        $this->assertSame($_GET[$key], $request->paramsGet()->get($key));
        $this->assertSame($_POST[$key], $request->paramsPost()->get($key));
        $this->assertSame($_COOKIE[$key], $request->cookies()->get($key));
        $this->assertSame($_SERVER[$key], $request->server()->get($key));
        $this->assertSame($_FILES[$key], $request->files()->get($key));
    }

    public function testUniversalParams(): void
    {
        // Test data
        $params_get = ['page' => '2', 'per_page' => '10', 'num' => '1', 'extra_a' => 'ok', 'empty' => '', 'blank' => ''];
        $params_post = ['first_name' => 'Trevor', 'last_name' => 'Suarez', 'num' => '2', 'extra_b' => 'hmm', 'extra_c' => 'thing'];
        $cookies = ['user' => 'Rican7', 'PHPSESSID' => 'randomstring', 'num' => '3', 'extra_d' => 'dog'];
        $named = ['id' => '1f8ae', 'num' => '4'];

        // Create the request
        $request = new Request(
            $params_get,
            $params_post,
            $cookies
        );

        // Set our named params
        $request = $request->withParamsNamed($named);

        // Merge our params for our expected results (cookies first: GET and POST override them)
        $params = array_merge($cookies, $params_get, $params_post, $named);

        $this->assertSame($params, $request->params());
        $this->assertSame($params['num'], $request->param('num'));
        $this->assertSame(null, $request->param('thisdoesntexist'));
    }

    public function testUniversalParamsWithFilter(): void
    {
        // Test data
        $params_get = ['page' => '2', 'per_page' => '10', 'num' => '1', 'extra_a' => 'ok', 'empty' => '', 'blank' => ''];
        $params_post = ['first_name' => 'Trevor', 'last_name' => 'Suarez', 'num' => '2', 'extra_b' => 'hmm', 'extra_c' => 'thing'];
        $cookies = ['user' => 'Rican7', 'PHPSESSID' => 'randomstring', 'num' => '3', 'extra_d' => 'dog'];

        // Create our filter and expected results
        $filter = ['page', 'user', 'num', 'this-key-never-showed-up-anywhere'];
        $expected = ['page' => '2', 'user' => 'Rican7', 'num' => '2', 'this-key-never-showed-up-anywhere' => null];

        // Create the request
        $request = new Request(
            $params_get,
            $params_post,
            $cookies
        );

        $this->assertSame($expected, $request->params($filter));
    }

    /**
     * param() and the magic property read give the value of the last collection that holds the key, in the order
     * cookies, GET, POST, named
     */
    public function testParamTakesTheLastCollectionThatHoldsTheKey(): void
    {
        $request = new Request(
            ['get' => 'g', 'post' => 'g', 'named' => 'g'],
            ['post' => 'p', 'named' => 'p'],
            ['cookie' => 'c', 'get' => 'c', 'post' => 'c', 'named' => 'c']
        );
        $request = $request->withParamsNamed(['named' => 'n']);

        $this->assertSame('c', $request->param('cookie'));
        $this->assertSame('g', $request->param('get'));
        $this->assertSame('p', $request->param('post'));
        $this->assertSame('n', $request->param('named'));
        // @phpstan-ignore property.notFound (property syntax reads a key through __get())
        $this->assertSame('n', $request->named);
        $this->assertTrue(isset($request->cookie));
        $this->assertFalse(isset($request->missing));
        $this->assertSame('d', $request->param('missing', 'd'));
    }

    /**
     * A key whose last value is null gives the default, even when an earlier collection holds a value for it
     */
    public function testAParamWhoseLastValueIsNullGivesTheDefault(): void
    {
        $request = (new Request(['key' => 'g']))->withParamsNamed(['key' => null]);

        $this->assertSame('d', $request->param('key', 'd'));
        // @phpstan-ignore property.notFound (property syntax reads a key through __get())
        $this->assertNull($request->key);
        $this->assertFalse(isset($request->key));
    }

    /**
     * An integer key keeps its value in params(), and the last collection that holds it wins, as for a string key
     */
    public function testAnIntegerKeyKeepsItsKeyAndTheLastCollectionWins(): void
    {
        $request = new Request(['0' => 'g', '12' => 'g12'], ['0' => 'p']);

        $this->assertSame([0 => 'p', 12 => 'g12'], $request->params());
        $this->assertSame('p', $request->param('0'));
        $this->assertSame('g12', $request->param('12'));
        $this->assertTrue(isset($request->{'12'}));
        $this->assertSame('d', $request->param('1', 'd'));
    }

    /**
     * A numeric query key sits next to named params under its own key
     */
    public function testParamsKeepsANumericQueryKeyNextToNamedParams(): void
    {
        $request = (new Request(['id' => '2', 'test' => '', '12' => '']))
            ->withParamsNamed(['id' => '7', 'page' => '3']);

        $this->assertSame(['id' => '7', 'test' => '', 12 => '', 'page' => '3'], $request->params());
    }

    /**
     * Every collection of request data is read-only, and holds what the request was built with
     */
    public function testTheRequestDataIsReadOnly(): void
    {
        $request = new Request(
            ['get' => 'g'],
            ['post' => 'p'],
            ['cookie' => 'c'],
            ['HTTP_X_FOO' => 'h', 'REQUEST_URI' => '/a'],
            [
                'file' => [
                    'name' => 'f', 'full_path' => 'f', 'type' => 't', 'tmp_name' => '/t', 'error' => 0, 'size' => 1,
                ],
            ]
        );

        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->paramsGet());
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->paramsPost());
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->paramsNamed());
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->cookies());
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->server());
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->headers());
        $this->assertInstanceOf(ReadOnlyDataCollection::class, $request->files());
        $this->assertSame(['get' => 'g'], $request->paramsGet()->values);
        $this->assertSame(['post' => 'p'], $request->paramsPost()->values);
        $this->assertSame([], $request->paramsNamed()->values);
        $this->assertSame(['cookie' => 'c'], $request->cookies()->values);
        $this->assertSame('/a', $request->server()->values['REQUEST_URI']);
        $this->assertSame(['X-Foo' => 'h'], $request->headers()->values);
        $this->assertSame('/t', $request->files()->values['file']['tmp_name']);
    }

    /**
     * A param cannot be set or unset as a property: without the magic methods PHP would add a dynamic property,
     * which would hide the param that __get() gives
     */
    public function testAParamCannotBeSetAsAProperty(): void
    {
        $request = new Request(['page' => '7']);

        $this->expectException(ReadOnlyCollectionException::class);
        $this->expectExceptionMessage(
            "Cannot change 'page': the request data is read-only. Put the values you compute in Request::attributes()"
        );
        // @phpstan-ignore property.notFound (property syntax writes a key through __set())
        $request->page = '8';
    }

    public function testAParamCannotBeUnsetAsAProperty(): void
    {
        $request = new Request(['page' => '7']);

        $this->expectException(ReadOnlyCollectionException::class);
        unset($request->page);
    }

    /**
     * attributes() is the one mutable bag of the request, for the values code computes while it handles the
     * request; it is apart from the params, so param() never reads it
     */
    public function testAttributesIsAMutableBagApartFromTheParams(): void
    {
        $request = new Request(['flag' => 'from-get']);

        $this->assertInstanceOf(DataCollection::class, $request->attributes());
        $this->assertTrue($request->attributes()->isEmpty());

        $request->attributes()->set('flag', true);

        $this->assertSame($request->attributes(), $request->attributes());
        $this->assertTrue($request->attributes()->get('flag'));
        $this->assertSame('from-get', $request->param('flag'));
    }

    /**
     * withParamsNamed() gives a copy of the request with the named params, as a test or a PSR-7 bridge needs, and
     * leaves the request it was called on as it was
     */
    public function testWithParamsNamedGivesACopyWithTheNamedParams(): void
    {
        $request = new Request(['get' => 'g'], [], [], ['REQUEST_URI' => '/a']);
        $request->attributes()->set('flag', 1);

        $copy = $request->withParamsNamed(['id' => '7']);

        $this->assertNotSame($request, $copy);
        $this->assertSame(['id' => '7'], $copy->paramsNamed()->values);
        $this->assertSame('7', $copy->param('id'));
        $this->assertSame([], $request->paramsNamed()->values);
        $this->assertSame($request->paramsGet(), $copy->paramsGet());
        $this->assertSame('/a', $copy->uri());
        $this->assertSame(1, $copy->attributes()->get('flag'));
    }

    /**
     * The array is kept as given, int keys included, and replaces the named params the request had
     */
    public function testWithParamsNamedKeepsTheArrayAsGiven(): void
    {
        $request = (new Request())->withParamsNamed(['old' => 'x']);

        $copy = $request->withParamsNamed([0 => 'a', 'id' => '7']);

        $this->assertSame([0 => 'a', 'id' => '7'], $copy->paramsNamed()->values);
        $this->assertSame('a', $copy->paramsNamed()[0]);
    }

    /**
     * A clone gets its own attributes bag: a value one of them sets stays out of the other
     */
    public function testACloneHasItsOwnAttributes(): void
    {
        $request = new Request();
        $request->attributes()->set('a', 1);

        $clone = clone $request;
        $clone->attributes()->set('b', 2);
        $request->attributes()->set('c', 3);

        $this->assertSame(['a' => 1, 'b' => 2], $clone->attributes()->all());
        $this->assertSame(['a' => 1, 'c' => 3], $request->attributes()->all());
    }

    /**
     * An empty collection cannot change, so every request shares one instance instead of building its own
     */
    public function testEmptyCollectionsAreOneSharedInstance(): void
    {
        $first = new Request();
        $second = (new Request(['id' => '1']))->withParamsNamed([]);

        $empty = $first->paramsGet();
        $this->assertSame([], $empty->values);
        $collections = [
            $first->paramsPost(),
            $first->cookies(),
            $first->server(),
            $first->headers(),
            $first->files(),
            $first->paramsNamed(),
            $second->paramsPost(),
            $second->paramsNamed(),
        ];
        foreach ($collections as $collection) {
            $this->assertSame($empty, $collection);
        }
        $this->assertNotSame($empty, $second->paramsGet());
        $this->assertSame(['id' => '1'], $second->paramsGet()->values);
    }

    public function testMagic(): void
    {
        // Test data
        $params = ['page' => '2', 'per_page' => '10', 'num' => '1'];

        // Create the request
        $request = new Request($params);

        // Test Exists
        $this->assertTrue(isset($request->per_page));

        // Test Getter
        $this->assertSame($params['per_page'], $request->per_page);
    }

    public function testSecure(): void
    {
        $request = new Request([], [], [], ['HTTPS' => 'on']);

        $this->assertTrue($request->isSecure());
    }

    public function testIp(): void
    {
        // Test data
        $ip = '127.0.0.1';

        $request = new Request([], [], [], ['REMOTE_ADDR' => $ip]);

        $this->assertSame($ip, $request->ip());
    }

    public function testUserAgent(): void
    {
        // Test data
        $user_agent = 'phpunittt';

        $request = new Request([], [], [], ['HTTP_USER_AGENT' => $user_agent]);

        $this->assertSame($user_agent, $request->userAgent());
    }

    public function testHeadersAreBuiltOnTheFirstAccess(): void
    {
        $request = new class([], [], [], ['HTTP_ACCEPT' => 'text/html', 'REQUEST_METHOD' => 'GET']) extends Request {
            public function headersBuilt(): bool
            {
                return $this->headers !== null;
            }
        };

        // Dispatch reads the method: a GET never needs the override header.
        $this->assertSame('GET', $request->httpMethod());
        $this->assertFalse($request->headersBuilt());
        $this->assertSame('', $request->userAgent());
        $this->assertTrue($request->headersBuilt());
        $this->assertSame($request->headers(), $request->headers());
        $this->assertSame('text/html', $request->headers()->get('Accept'));
    }

    public function testUri(): void
    {
        // Test data
        $uri = 'localhostofthingsandstuff';
        $query = '?q=search';

        $request = new Request([], [], [], ['REQUEST_URI' => $uri . $query]);

        $this->assertSame($uri . $query, $request->uri());
    }

    public function testPathname(): void
    {
        // Test data
        $uri = 'localhostofthingsandstuff';
        $query = '?q=search';

        $request = new Request([], [], [], ['REQUEST_URI' => $uri . $query]);

        $this->assertSame($uri, $request->pathname());
    }

    public function testBody(): void
    {
        // Test data
        $body = '_why is an interesting guy<br> - Trevor';

        // Blank constructor
        $request = new Request();

        $this->assertEmpty($request->body());

        // In constructor
        $request = new Request([], [], [], [], [], $body);

        $this->assertSame($body, $request->body());
    }

    /**
     * Without a body given to the constructor, body() reads php://input
     */
    public function testBodyReadsTheInputStream(): void
    {
        $body = PhpInputStream::serve('{"a":1}', fn() => (new Request())->body());

        $this->assertSame('{"a":1}', $body);
    }

    /**
     * A read of php://input that fails gives an empty body
     */
    public function testBodyIsEmptyWhenTheInputStreamFails(): void
    {
        $body = PhpInputStream::serve(null, fn() => (new Request())->body());

        $this->assertSame('', $body);
    }

    /**
     * A body of "0" is a body: only a failed read gives an empty one
     */
    public function testBodyKeepsABodyOfZero(): void
    {
        $body = PhpInputStream::serve('0', fn() => (new Request())->body());

        $this->assertSame('0', $body);
    }

    public function testMethod(): void
    {
        // Test data
        $method = 'PATCH';

        $request = new Request([], [], [], ['REQUEST_METHOD' => $method]);

        $this->assertSame($method, $request->httpMethod());
        $this->assertTrue($request->httpMethod($method));
        $this->assertTrue($request->httpMethod(strtolower($method)));
    }

    public function testMethodOverride(): void
    {
        // Test data
        $method = 'POST';
        $override_method = 'TRACE';
        $weird_override_method = 'DELETE';

        $request = new Request([], [], [], ['REQUEST_METHOD' => $method, 'X_HTTP_METHOD_OVERRIDE' => $override_method]);

        $this->assertSame($override_method, $request->httpMethod());
        $this->assertTrue($request->httpMethod($override_method));
        $this->assertTrue($request->httpMethod(strtolower($override_method)));

        $request = new Request([], ['_method' => $weird_override_method], [], ['REQUEST_METHOD' => $method]);

        $this->assertSame($weird_override_method, $request->httpMethod());
        $this->assertTrue($request->httpMethod($weird_override_method));
        $this->assertTrue($request->httpMethod(strtolower($weird_override_method)));
    }

    public function testTheOverrideHeaderOfAPostDoesNotBuildTheHeaders(): void
    {
        $request = new class([], [], [], [
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT',
            'HTTP_ACCEPT' => 'text/html',
        ]) extends Request {
            public function headersBuilt(): bool
            {
                return $this->headers !== null;
            }
        };

        $this->assertSame('PUT', $request->httpMethod());
        $this->assertFalse($request->headersBuilt());
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('overrideHeaderKeys')]
    public function testTheOverrideHeaderIsReadAsTheHeadersReadIt(array $server, string $expected): void
    {
        $server['REQUEST_METHOD'] = 'POST';

        $this->assertSame($expected, (new Request([], [], [], $server))->httpMethod());

        // The same answer once the headers are built: the two reads must stay in step.
        $built = new Request([], [], [], $server);
        $built->headers();
        $this->assertSame($expected, $built->httpMethod());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function overrideHeaderKeys(): array
    {
        return [
            'none' => [[], 'POST'],
            'upper case' => [['HTTP_X_HTTP_METHOD_OVERRIDE' => 'put'], 'PUT'],
            'lower case' => [['http_x_http_method_override' => 'PATCH'], 'PATCH'],
            'mixed case, the last one wins' => [['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT', 'Http_X_Http_Method_Override' => 'DELETE'], 'DELETE'],
            'unknown method' => [['HTTP_X_HTTP_METHOD_OVERRIDE' => 'BREW'], 'POST'],
            'dashes are not a header' => [['HTTP-X-HTTP-METHOD-OVERRIDE' => 'PUT'], 'POST'],
            'lookalike key is ignored' => [['HTTP_X_HTTP_METHOD_OVERRIDE_X' => 'PUT'], 'POST'],
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    public function testQueryModify(): void
    {
        $test_uri = '/test?query';
        $query_string = 'search=string&page=2&per_page=3';
        $test_one = '';
        $test_two = '';
        $test_three = '';

        $request = new Request([], [], [], ['REQUEST_URI' => $test_uri, 'QUERY_STRING' => $query_string]);

        $this->router->respond(
            callback: function (Request $request, $response, $service) use (&$test_one, &$test_two, &$test_three) {
                // Add a new var
                $test_one = $request->query('test', 'dog');

                // Modify a current var
                $test_two = $request->query('page', 7);

                // Modify a current var
                $test_three = $request->query(['per_page' => '10']);
            }
        );

        $this->router->dispatch($request);

        $expected_uri = parse_url($this->router->request()->uri(), PHP_URL_PATH);

        $this->assertSame(
            $expected_uri . '?' . $query_string . '&test=dog',
            $test_one
        );

        $this->assertSame(
            $expected_uri . '?' . str_replace('page=2', 'page=7', $query_string),
            $test_two
        );

        $this->assertSame(
            $expected_uri . '?' . str_replace('per_page=3', 'per_page=10', $query_string),
            $test_three
        );
    }

    /**
     * @throws \Random\RandomException
     */
    public function testId(): void
    {
        // Create two requests
        $request_one = new Request();
        $request_two = new Request();

        // Make sure that multiple calls yield the same result
        $this->assertSame($request_one->id(), $request_one->id());
        $this->assertSame($request_two->id(), $request_two->id());

        // Make sure the ID's are unique to each request
        $this->assertNotSame($request_one->id(), $request_two->id());
    }

    /**
     * The short id is 13 hex chars, as uniqid() gave, stays the same on a later call, and is the end of the long id
     * whichever form the first call asked for
     *
     * The id is random, so the length is what shows a change to the substr() offset.
     *
     * @throws \Random\RandomException
     */
    public function testShortIdIsTheLastThirteenHexCharsOfTheLongId(): void
    {
        $request = new Request();
        $short = $request->id(false);
        $long = $request->id();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{13}$/', $short);
        $this->assertSame($short, $request->id(false));
        $this->assertSame(40, strlen($long));
        $this->assertSame($short, substr($long, -13));
    }

    /**
     * A copy is the same request, so it has the same id, even when the id was not read before the copy
     *
     * @throws \Random\RandomException
     */
    public function testACopyHasTheSameIdAsTheOriginal(): void
    {
        $request = new Request();
        $copy = $request->withParamsNamed(['id' => 7]);
        $clone = clone $request;

        $this->assertSame($request->id(), $copy->id());
        $this->assertSame($request->id(), $clone->id());
    }

    public function testMockFactory(): void
    {
        // Test data
        $uri = '/test/uri';
        $method = 'OPTIONS';
        // Test data
        $params = ['a_get_key_name' => 'value'];
        $cookies = ['a_cookie_key_name' => 'value'];
        $server = ['a_server_key_name' => 'value'];
        $files = json_decode(
            '{
                "file": {
                    "name": [
                        "ICU - EN.jsont2"
                    ],
                    "full_path": [
                        "ICU - EN.jsont2"
                    ],
                    "type": [
                        "application\/octet-stream"
                    ],
                    "tmp_name": [
                        "\/tmp\/phprv3qbM"
                    ],
                    "error": [
                        0
                    ],
                    "size": [
                        6633
                    ]
                },
                "file1": {
                    "name": "Multiple ICU cases - EN.txt",
                    "full_path": "Multiple ICU cases - EN.txt",
                    "type": "text\/plain",
                    "tmp_name": "\/tmp\/phpT7J0qV",
                    "error": 0,
                    "size": 1165
                }
            }',
            true
        );
        $body = 'body';

        // Create the request
        $request = MockRequestFactory::create(
            $uri,
            $method,
            $params,
            $cookies,
            $server,
            $files,
            $body
        );

        // Make sure our data's the same
        $this->assertSame($uri, $request->uri());
        $this->assertSame($method, $request->httpMethod());
        $this->assertSame($params, $request->paramsGet()->all());

        $this->assertSame([], $request->paramsPost()->all());
        $this->assertSame([], $request->paramsNamed()->all());
        $this->assertSame($cookies, $request->cookies()->all());
        $this->assertContains(array_values($cookies)[0], $request->params());
        $this->assertContains(array_values($server)[0], $request->server()->all());
        $this->assertSame($files, $request->files()->all());
        $this->assertSame($body, $request->body());
    }
}
