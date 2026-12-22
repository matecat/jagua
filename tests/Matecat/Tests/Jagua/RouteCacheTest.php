<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Closure;
use ErrorException;
use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use Matecat\Jagua\AbstractRouteFactory;
use Matecat\Jagua\DataCollection\RouteCollection;
use Matecat\Jagua\Exceptions\DuplicateRouteNameException;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\Exceptions\InvalidRouteOrdinalException;
use Matecat\Jagua\Exceptions\RouteCacheException;
use Matecat\Jagua\Exceptions\RouteCacheStaleException;
use Matecat\Jagua\Exceptions\RoutePathCompilationException;
use Matecat\Jagua\HttpMethod;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Routes\MatchResult;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteCache;
use Matecat\Jagua\Routes\RouteCacheState;
use Matecat\Jagua\Routes\RouteRegexCompiler;
use Matecat\Jagua\Tests\Mocks\InvokableController;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Matecat\Jagua\Tests\Mocks\OpcacheStub;
use Matecat\Jagua\Tests\Mocks\RecordingLogger;
use Matecat\Jagua\Tests\Mocks\UserController;
use Matecat\Jagua\Tests\Support\MateCatRouteTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;
use Throwable;
use WeakReference;

/**
 * The route cache in record mode: Router::useRouteCache() with no valid cache file registers the routes as
 * usual, and the first match() writes the cache file.
 *
 * Each test gets its own directory under sys_get_temp_dir(). Tests only: the route cache spec says to keep
 * a real cache file out of the temp directory.
 */
class RouteCacheTest extends TestCase
{
    private string $dir;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/jagua-route-cache-' . uniqid(more_entropy: true);
        mkdir($this->dir, 0700);
        $this->file = $this->dir . '/routes.php';
    }

    protected function tearDown(): void
    {
        // scandir(), not glob() with GLOB_BRACE: musl builds (Alpine) do not define GLOB_BRACE
        foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $name) {
            $path = $this->dir . '/' . $name;
            if (is_dir($path)) {
                rmdir($path);
            } elseif (is_file($path)) {
                chmod($path, 0600);
                unlink($path);
            }
        }
        rmdir($this->dir);
        OpcacheStub::$restricted = null;
        parent::tearDown();
    }

    /**
     * @throws Throwable
     */
    public function testRecordModeWritesTheCacheOnTheFirstMatch(): void
    {
        $router = new Router();
        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
        $router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
        $router->middleware(fn() => null);
        $this->assertFileDoesNotExist($this->file);
        $router->match('/users/1', 'GET');

        $data = $this->cached();
        $this->assertSame(
            ['format', 'count', 'closures', 'setup', 'eager', 'names', 'duplicate', 'index', 'entries'],
            array_keys($data)
        );
        $this->assertSame([RouteCache::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT], $data['format']);
        $this->assertSame(2, $data['count']);
        $this->assertTrue($data['closures']);
        $this->assertFalse($data['setup']);
        $this->assertSame([], $data['eager']);
        $this->assertSame(['user' => 0], $data['names']);
        $this->assertSame(
            [
                'method' => 'GET',
                'path' => '/users/[i:id]',
                'namespace' => '',
                'source' => [UserController::class, 'show'],
                'name' => 'user',
                'output' => '/users/[i:id]',
                'builtName' => 'user',
                'regex' => RouteRegexCompiler::compileRouteRegexp('/users/[i:id]'),
            ],
            $data['entries'][0]
        );
        $this->assertNull($data['entries'][1]['source']);
        // The route file registers a closure route again on each request, which compiles its regex
        $this->assertNull($data['entries'][1]['regex']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nulUris(): array
    {
        return ['raw' => ["/a\0"], 'encoded' => ['/a%00']];
    }

    /**
     * The first match() writes the cache before it rejects a URI with a NUL byte: registration is over
     * whatever the URI is, and a scanner probe as the first request must not leave the app without a cache
     *
     * @throws Throwable
     */
    #[DataProvider('nulUris')]
    public function testMatchWritesTheCacheBeforeTheNulCheck(string $uri): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);

        try {
            $router->match($uri, 'GET');
            $this->fail('match() must reject a URI with a NUL byte');
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame(1, $this->cached()['count']);
    }

    /**
     * The values show in logs and health checks: snake_case, not the lowercased case name
     */
    public function testRouteCacheStateValues(): void
    {
        $this->assertSame(
            ['off', 'record', 'warm', 'cache_with_closures', 'cache_with_setup'],
            array_map(fn(RouteCacheState $state) => $state->value, RouteCacheState::cases())
        );
    }

    /**
     * The index part of the file is what the index exports once every route is registered
     *
     * @throws Throwable
     */
    public function testTheFileHoldsTheIndexState(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
        $router->respond('GET', '/teams', [UserController::class, 'list']);
        $router->match('/teams', 'GET');

        $index = new FilterRefineRouteIndex();
        $index->addRoute(new Route(fn() => null, '/users/[i:id]'));
        $index->addRoute(new Route(fn() => null, '/teams'));

        $data = $this->cached();
        $this->assertSame($index->exportCache(), $data['index']);
        $this->assertSame(2, $data['count']);
        $this->assertFalse($data['closures']);
    }

    /**
     * An entry keeps both what respond() got (method, path, namespace, source, name) and what the route
     * factory built from it (the full path and the name of the Route): a custom factory may change them
     *
     * @throws Throwable
     */
    public function testAnEntryKeepsTheRespondArgsAndTheBuiltRoute(): void
    {
        $factory = new class extends AbstractRouteFactory {
            /** @throws InvalidArgumentException */
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                return $this->newRoute($callback, '/v1' . $path, $method, $name === null ? null : 'v1.' . $name);
            }
        };
        $router = new Router(routeFactory: $factory);
        $router->useRouteCache($this->file);
        $router->with('/ns', function (Router $router): void {
            $router->respond([HttpMethod::GET, 'POST'], '/a', UserController::class . '::list', name: 'a');
        });
        $router->respond(callback: 'strlen');
        $router->match('/ns/v1/a', 'GET');

        $data = $this->cached();
        $this->assertSame(
            [
                'method' => ['GET', 'POST'],
                'path' => '/a',
                'namespace' => '/ns',
                'source' => UserController::class . '::list',
                'name' => 'a',
                'output' => '/ns/v1/a',
                'builtName' => 'v1.a',
                'regex' => (new Route('strlen', '/v1/a', namespace: '/ns'))->getCompiledRegex(),
            ],
            $data['entries'][0]
        );
        $this->assertSame(
            [
                'method' => null,
                'path' => '*',
                'namespace' => '',
                'source' => 'strlen',
                'name' => null,
                'output' => '/v1*',
                'builtName' => null,
                'regex' => (new Route('strlen', '/v1*'))->getCompiledRegex(),
            ],
            $data['entries'][1]
        );
        $this->assertSame(['v1.a' => 0], $data['names']);
    }

    /**
     * @throws Throwable
     */
    public function testCloseWritesTheFileOnce(): void
    {
        $logger = new RecordingLogger();
        $cache = new RouteCache($this->file, $logger);

        $cache->close(new FilterRefineRouteIndex());
        $this->assertSame(0, $this->cached()['count']);
        unlink($this->file);
        $cache->close(new FilterRefineRouteIndex());

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame([], $logger->records);
    }

    public function testSourceOfClassifiesCallbacks(): void
    {
        $this->assertSame([UserController::class, 'show'], RouteCache::sourceOf([UserController::class, 'show']));
        $this->assertSame('Foo::bar', RouteCache::sourceOf('Foo::bar'));
        $this->assertSame('strlen', RouteCache::sourceOf('strlen'));
        $this->assertNull(RouteCache::sourceOf(fn() => 1));
        $this->assertNull(RouteCache::sourceOf([new UserController(), 'show']));
        $this->assertNull(RouteCache::sourceOf(new InvokableController()));
        $this->assertNull(RouteCache::sourceOf(null));
        // The keys in another order: the source is a list, as respond() would compare it on a replay
        $this->assertSame(
            [UserController::class, 'show'],
            RouteCache::sourceOf([1 => 'show', 0 => UserController::class])
        );
    }

    /**
     * @throws Throwable
     */
    public function testNumericNameIsFoundFromTheCache(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show'], name: '123');
        $router->match('/a', 'GET');

        $warm = new Router();
        $this->assertTrue($warm->useRouteCache($this->file));
        $this->assertSame('/a', $warm->getPathFor('123'));
    }

    /**
     * Cached middleware and custom regex routes are built when the cache is loaded: the file lists them.
     * A closure route is never built from the cache, and a plain cached route is built on its first hit.
     *
     * @throws Throwable
     */
    public function testEagerListsCacheableMiddlewareAndRegex(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->middleware([UserController::class, 'list']);
        $router->respond('GET', '@^/x', [UserController::class, 'show']);
        $router->respond('GET', '/plain', [UserController::class, 'show']);
        $router->middleware(fn() => null);
        $router->respond('GET', '@^/y', fn() => null);
        $router->match('/plain', 'GET');

        $data = $this->cached();
        $this->assertSame([0, 1], $data['eager']);
    }

    /**
     * @return array<string, array{Closure(Router): mixed}>
     */
    public static function setupCalls(): array
    {
        return [
            'onError' => [fn(Router $router) => $router->onError(fn() => null)],
            'onHttpError' => [fn(Router $router) => $router->onHttpError(fn() => null)],
            'afterDispatch' => [fn(Router $router) => $router->afterDispatch(fn() => null)],
            'setLazyCallbackFactory' => [fn(Router $router) => $router->setLazyCallbackFactory(null)],
        ];
    }

    /**
     * A setup call made by the route file is lost when the route file is skipped: the file records it
     *
     * @param Closure(Router): mixed $call
     * @throws Throwable
     */
    #[DataProvider('setupCalls')]
    public function testSetupCallAfterUseRouteCacheSetsTheFlag(Closure $call): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $call($router);
        $router->match('/a', 'GET');

        $data = $this->cached();
        $this->assertTrue($data['setup']);
    }

    /**
     * @param Closure(Router): mixed $call
     * @throws Throwable
     */
    #[DataProvider('setupCalls')]
    public function testSetupCallBeforeUseRouteCacheIsNotRecorded(Closure $call): void
    {
        $router = new Router();
        $call($router);
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $data = $this->cached();
        $this->assertFalse($data['setup']);
    }

    /**
     * The cache is written once: a later match() writes nothing
     *
     * @throws Throwable
     */
    public function testTheCacheIsWrittenOnlyOnTheFirstMatch(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');
        unlink($this->file);
        $router->match('/a', 'GET');

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
    }

    /**
     * A failed write raises no PHP error: an app error handler that turns warnings into exceptions does not
     * turn a cache problem into a 500
     *
     * @throws Throwable
     */
    public function testUnwritableDirectoryWithAThrowingErrorHandlerStillMatches(): void
    {
        $this->logToFile();
        $this->underThrowingErrorHandler(function (): void {
            $router = new Router();
            $router->useRouteCache($this->dir . '/missing-dir/routes.php');
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
            $this->assertCount(1, $router->match('/users/1', 'GET')->routes);
            $this->assertCount(1, $router->match('/users/1', 'GET')->routes);
        });
        $this->assertDirectoryDoesNotExist($this->dir . '/missing-dir');
    }

    /**
     * A failed write calls no error handler, and the next match() does not try again: one log line
     *
     * @throws Throwable
     */
    public function testAFailedWriteIsNotRetried(): void
    {
        $this->logToFile();
        $router = new Router();
        $router->useRouteCache($this->dir . '/missing/routes.php');
        $router->respond('GET', '/a', [UserController::class, 'show']);

        $errors = 0;
        set_error_handler(static function () use (&$errors): bool {
            $errors++;

            return true;
        });
        error_clear_last();
        try {
            $router->match('/a', 'GET');
            $router->match('/a', 'GET');
        } finally {
            restore_error_handler();
        }

        $this->assertSame(0, $errors);
        $this->assertNull(error_get_last());
        $this->assertCount(1, $this->logLines());
    }

    /**
     * An unreadable cache file is not loaded, and the write replaces it, with no PHP error
     *
     * @throws Throwable
     */
    public function testUnreadableCacheFileWithAThrowingErrorHandlerRecords(): void
    {
        $this->skipAsRoot();
        $this->record();
        chmod($this->file, 0000);

        $this->underThrowingErrorHandler(function (): void {
            $this->assertFalse($this->quietCache()->load());
            $router = new Router();
            $router->setLogger(new RecordingLogger());
            $router->useRouteCache($this->file);
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->match('/a', 'GET');
        });
        $this->assertIsReadable($this->file);
    }

    /**
     * tempnam() falls back to the system temp dir when it cannot make the temp file in the directory: that temp
     * file is removed
     *
     * The system temp dir is shared: another process that makes or removes a "jagua*" file there between the
     * two glob() calls fails this test. Nothing in this suite does, but parallel runners (Infection with
     * --threads) can run this test twice at once: a kill there may be false.
     *
     * @throws Throwable
     */
    public function testFailedWriteInAnUnwritableDirectoryLeavesNoTempFile(): void
    {
        $this->skipAsRoot();
        $this->logToFile();
        $dir = $this->dir . '/read-only';
        mkdir($dir, 0500);
        // The temp files of the write, not the "jagua-route-cache-" test directories
        $pattern = sys_get_temp_dir() . '/jagua[!-]*';
        $before = glob($pattern) ?: [];

        $router = new Router();
        $router->useRouteCache($dir . '/routes.php');
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $this->assertSame($before, glob($pattern) ?: []);
    }

    /**
     * A write that fails after the temp file is made (here the rename, onto a directory) removes the temp file
     *
     * @throws Throwable
     */
    public function testFailedWriteLeavesNoTempFile(): void
    {
        $this->logToFile();
        mkdir($this->file);

        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $this->assertSame([], glob($this->dir . '/jagua*'));
    }

    /**
     * @throws Throwable
     */
    public function testFailedWriteLogsThePathAndReason(): void
    {
        $this->logToFile();
        mkdir($this->file);

        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $lines = $this->logLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Jagua route cache: cannot write ' . $this->file . ': rename(', $lines[0]);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function umasks(): array
    {
        return [
            'no umask: not world writable' => [0, 0644],
            'group write and other off' => [0027, 0640],
            'owner only' => [0077, 0600],
        ];
    }

    /**
     * The file gets 0644 minus the umask, not the 0600 of tempnam() nor a world writable mode
     *
     * @throws Throwable
     */
    #[DataProvider('umasks')]
    public function testCacheFileIsNotWorldWritable(int $umask, int $mode): void
    {
        $old = umask($umask);
        try {
            $this->record();
        } finally {
            umask($old);
        }

        $this->assertSame($mode, fileperms($this->file) & 0777);
    }

    /**
     * The warning names the cause when the parent path is missing or is not a directory
     *
     * @throws Throwable
     */
    public function testFailedWriteNamesAParentPathThatIsNotADirectory(): void
    {
        touch($this->dir . '/a-file');
        foreach ([$this->dir . '/missing/routes.php', $this->dir . '/a-file/routes.php'] as $file) {
            $this->assertSame(
                [['file' => $file, 'reason' => 'the parent path is not a directory']],
                array_column($this->recordWith($file), 'context')
            );
        }
    }

    /**
     * The warning names the cause for a directory the app user cannot write, not the tempnam() notice
     *
     * @throws Throwable
     */
    public function testFailedWriteNamesTheUnwritableDirectory(): void
    {
        $this->skipAsRoot();
        $dir = $this->dir . '/read-only';
        mkdir($dir, 0500);

        $this->assertSame(
            [['file' => $dir . '/routes.php', 'reason' => 'the directory is not writable']],
            array_column($this->recordWith($dir . '/routes.php'), 'context')
        );
    }

    /**
     * A logger given with setLogger(), even after useRouteCache(), gets the record instead of error_log()
     *
     * @throws Throwable
     */
    public function testLoggerGetsTheFailedWrite(): void
    {
        $this->logToFile();
        mkdir($this->file);
        $logger = new RecordingLogger();

        $router = new Router();
        $router->useRouteCache($this->file);
        $router->setLogger($logger);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');
        // No file was written, so there is none to remove: no second record
        $router->respond('GET', '/b', [UserController::class, 'show']);

        $this->assertSame([], $this->logLines());
        $this->assertCount(1, $logger->records);
        [$record] = $logger->records;
        $this->assertSame(LogLevel::WARNING, $record['level']);
        $this->assertSame('Jagua route cache: cannot write {file}: {reason}', $record['message']);
        $this->assertSame($this->file, $record['context']['file']);
        $this->assertIsString($record['context']['reason']);
        $this->assertStringStartsWith('rename(', $record['context']['reason']);
    }

    /**
     * The warning OPcache raises when opcache.restrict_api keeps the calling script out
     */
    private const string RESTRICTED = 'Zend OPcache API is restricted by "restrict_api" configuration directive';

    /**
     * The line RouteCache logs when OPcache keeps its copy of the file
     */
    private const string STALE_COPY = 'Jagua route cache: OPcache keeps its copy of {file}, so the pool may serve '
        . 'the old routes until PHP-FPM reloads: {reason}';

    /**
     * clearRouteCache() removes the file, but a restrictive opcache.restrict_api keeps the pool on its copy: a warning
     *
     * @throws Throwable
     */
    public function testClearRouteCacheWarnsWhenOpcacheKeepsItsCopy(): void
    {
        file_put_contents($this->file, '<?php return [];');
        $logger = new RecordingLogger();
        $this->skipWithoutOpcache();
        OpcacheStub::$restricted = self::RESTRICTED;

        $this->assertTrue(Router::clearRouteCache($this->file, $logger));

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame(
            [[
                'level' => LogLevel::WARNING,
                'message' => self::STALE_COPY,
                'context' => ['file' => $this->file, 'reason' => self::RESTRICTED],
            ]],
            $logger->records
        );
    }

    /**
     * With no logger, clearRouteCache() sends the warning to error_log()
     *
     * @throws Throwable
     */
    public function testClearRouteCacheWithNoLoggerWarnsThroughErrorLog(): void
    {
        $this->logToFile();
        file_put_contents($this->file, '<?php return [];');
        $this->skipWithoutOpcache();
        OpcacheStub::$restricted = self::RESTRICTED;

        $this->assertTrue(Router::clearRouteCache($this->file));

        $lines = $this->logLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('OPcache keeps its copy of ' . $this->file, $lines[0]);
        $this->assertStringContainsString(self::RESTRICTED, $lines[0]);
    }

    /**
     * clearRouteCache() logs nothing when OPcache drops its copy
     *
     * @throws Throwable
     */
    public function testClearRouteCacheLogsNothingWhenOpcacheDropsItsCopy(): void
    {
        file_put_contents($this->file, '<?php return [];');
        $logger = new RecordingLogger();

        $this->assertTrue(Router::clearRouteCache($this->file, $logger));

        $this->assertSame([], $logger->records);
    }

    /**
     * A written file that OPcache keeps its old copy of: the file is written, and the app logger gets a warning
     *
     * @throws Throwable
     */
    public function testLoggerGetsTheStaleCopyOfAWrite(): void
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $this->skipWithoutOpcache();
        OpcacheStub::$restricted = self::RESTRICTED;

        $router->match('/a', 'GET');

        $this->assertFileExists($this->file);
        $this->assertSame(
            [[
                'level' => LogLevel::WARNING,
                'message' => self::STALE_COPY,
                'context' => ['file' => $this->file, 'reason' => self::RESTRICTED],
            ]],
            $logger->records
        );
    }

    /**
     * A file removed for a late route that OPcache keeps its copy of: the warning, then the removal notice
     *
     * @throws Throwable
     */
    public function testLoggerGetsTheStaleCopyOfARemoval(): void
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');
        $this->skipWithoutOpcache();
        OpcacheStub::$restricted = self::RESTRICTED;

        $router->respond('GET', '/b', [UserController::class, 'show']);

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame(
            [LogLevel::WARNING, LogLevel::NOTICE],
            array_column($logger->records, 'level')
        );
        $this->assertSame(self::STALE_COPY, $logger->records[0]['message']);
        $this->assertSame(['file' => $this->file, 'reason' => self::RESTRICTED], $logger->records[0]['context']);
    }

    /**
     * A respond() that threw while recording (the app caught it) leaves a partial table: no write, one warning
     *
     * @throws Throwable
     */
    public function testLoggerGetsTheSkippedWrite(): void
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        try {
            $router->respond('GET', '/b');
        } catch (InvalidCallableException) {
            // The app goes on without the route
        }
        $router->match('/a', 'GET');
        // No file was written, so there is none to remove: no second record
        $router->respond('GET', '/b', [UserController::class, 'show']);

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame(
            [[
                'level' => LogLevel::WARNING,
                'message' => 'Jagua route cache: {file} not written: a route registration threw while the routes '
                    . 'were recorded',
                'context' => ['file' => $this->file],
            ]],
            $logger->records
        );
    }

    /**
     * A with() block that threw (the app caught it) may have registered only part of its routes: no write
     *
     * @throws Throwable
     */
    public function testAWithBlockThatThrewSkipsTheWrite(): void
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        try {
            $router->with('/x', function (Router $router): void {
                $router->respond('GET', '/a', [UserController::class, 'show']);
                throw new RuntimeException('the route block failed before /b');
            });
        } catch (RuntimeException) {
            // The app goes on without /x/b
        }
        $router->match('/x/a', 'GET');

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame([LogLevel::WARNING], array_column($logger->records, 'level'));
    }

    /**
     * The file written by the first match() lacks a route registered after it: the file is removed, once
     *
     * @throws Throwable
     */
    public function testLoggerGetsTheRemovedFile(): void
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');
        $this->assertFileExists($this->file);

        $router->respond('GET', '/b', [UserController::class, 'show']);
        $this->assertFileDoesNotExist($this->file);
        $router->respond('GET', '/c', [UserController::class, 'show']);
        $router->match('/b', 'GET');

        $this->assertFileDoesNotExist($this->file);
        $this->assertSame(
            [[
                'level' => LogLevel::NOTICE,
                'message' => 'Jagua route cache: {file} removed: a route was registered after the first match()',
                'context' => ['file' => $this->file],
            ]],
            $logger->records
        );
    }

    /**
     * A setup call after the first match() runs during the dispatch, which a warm start runs too: the written
     * file stays, with no setup flag
     *
     * @param Closure(Router): mixed $call
     * @throws Throwable
     */
    #[DataProvider('setupCalls')]
    public function testSetupCallAfterTheFirstMatchKeepsTheFile(Closure $call): void
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $call($router);

        $this->assertSame([], $logger->records);
        $this->assertFalse($this->cached()['setup']);
    }

    /**
     * The klein.php pattern: onError() inside a catch-all route callback. The cache file survives every request.
     *
     * @throws Throwable
     */
    public function testASetupCallInARouteCallbackKeepsTheFileAcrossRequests(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $logger = new RecordingLogger();
            $router = new Router();
            $router->setLogger($logger);
            $router->useRouteCache($this->file);
            $router->respond(callback: static fn() => $router->onError(static fn() => null));
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->dispatch(MockRequestFactory::create('/a'), null, false);

            $this->assertSame([], $logger->records);
            $this->assertFileExists($this->file);
        }
    }

    /**
     * A written file that cannot be removed is reported as a warning, not as removed
     *
     * @throws Throwable
     */
    public function testAFileThatCannotBeRemovedIsLoggedAsAWarning(): void
    {
        $this->skipAsRoot();
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        chmod($this->dir, 0500);
        try {
            $router->respond('GET', '/b', [UserController::class, 'show']);
        } finally {
            chmod($this->dir, 0700);
        }

        $this->assertFileExists($this->file);
        $this->assertCount(1, $logger->records);
        [$record] = $logger->records;
        $this->assertSame(LogLevel::WARNING, $record['level']);
        $this->assertSame(
            'Jagua route cache: cannot remove {file}, which lacks a route registered after the first match(): '
            . '{reason}',
            $record['message']
        );
        $this->assertSame($this->file, $record['context']['file']);
        $this->assertIsString($record['context']['reason']);
        $this->assertStringStartsWith('unlink(', $record['context']['reason']);
    }

    /**
     * An app logger that throws (Monolog rethrows a handler error) does not turn a cache problem into an
     * exception: the line goes to error_log(), with what the logger threw
     *
     * @throws Throwable
     */
    public function testAThrowingLoggerDoesNotBreakTheRequest(): void
    {
        $this->logToFile();
        $router = new Router();
        $router->setLogger($this->throwingLogger());
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');
        // The late route removes the file and logs a notice: the logger throws again
        $router->respond('GET', '/b', [UserController::class, 'show']);

        $this->assertFileDoesNotExist($this->file);
        $lines = $this->logLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString(
            '[notice] Jagua route cache: ' . $this->file . ' removed: a route was registered after the first match() '
            . '(the app logger threw: RuntimeException: logger down)',
            $lines[0]
        );
    }

    /**
     * A throwing logger at the failed write, inside match(): the match still returns its routes
     *
     * @throws Throwable
     */
    public function testAThrowingLoggerDoesNotBreakTheMatchThatFailsTheWrite(): void
    {
        $this->logToFile();
        $file = $this->dir . '/missing/routes.php';
        $router = new Router();
        $router->setLogger($this->throwingLogger());
        $router->useRouteCache($file);
        $router->respond('GET', '/a', [UserController::class, 'show']);

        $this->assertCount(1, $router->match('/a', 'GET')->routes);
        $lines = $this->logLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString(
            '[warning] Jagua route cache: cannot write ' . $file . ': the parent path is not a directory '
            . '(the app logger threw: RuntimeException: logger down)',
            $lines[0]
        );
    }

    /**
     * The Router takes a PSR-3 logger the standard way: DI containers inject LoggerAwareInterface services
     *
     * @throws InvalidArgumentException
     */
    public function testRouterIsLoggerAware(): void
    {
        $this->assertInstanceOf(LoggerAwareInterface::class, new Router());
    }

    /**
     * A Router with a route cache and a logger is freed as soon as the app drops it: it is in no reference
     * cycle, which only the cycle collector frees (late, in a long-running worker)
     *
     * @throws Throwable
     */
    public function testARouterWithARouteCacheIsFreedWithoutTheCycleCollector(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->setLogger(new RecordingLogger());
        $router->respond('GET', '/a', 'phpversion');
        $router->match('/a', 'GET');
        $weak = WeakReference::create($router);

        $wasEnabled = gc_enabled();
        gc_disable();
        try {
            unset($router);
            $this->assertNull($weak->get());
        } finally {
            if ($wasEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * @throws Throwable
     */
    public function testClearRouteCacheRemovesTheFile(): void
    {
        $this->record();

        $this->assertTrue(Router::clearRouteCache($this->file));
        $this->assertFileDoesNotExist($this->file);
    }

    /**
     * A file it cannot remove (a deploy script that runs as another user) returns false
     *
     * @throws Throwable
     */
    public function testClearRouteCacheOfAFileItCannotRemoveReturnsFalse(): void
    {
        $this->skipAsRoot();
        $this->record();

        chmod($this->dir, 0500);
        try {
            $this->underThrowingErrorHandler(function (): void {
                $this->assertFalse(Router::clearRouteCache($this->file));
            });
        } finally {
            chmod($this->dir, 0700);
        }
        $this->assertFileExists($this->file);
    }

    /**
     * In a directory it cannot search, the file looks missing to file_exists(): it is still there, so false
     *
     * @throws Throwable
     */
    public function testClearRouteCacheInADirectoryItCannotSearchReturnsFalse(): void
    {
        $this->skipAsRoot();
        $this->record();

        chmod($this->dir, 0600);
        try {
            $this->assertFalse(Router::clearRouteCache($this->file));
        } finally {
            chmod($this->dir, 0700);
        }
        $this->assertFileExists($this->file);
    }

    /**
     * The path rules of useRouteCache(): a relative path would remove a file under the working directory
     *
     * @throws InvalidArgumentException
     */
    #[DataProvider('badPaths')]
    public function testClearRouteCacheRejectsRelativeOrNulPath(string $file): void
    {
        $this->expectException(InvalidArgumentException::class);

        Router::clearRouteCache($file);
    }

    /**
     * @throws Throwable
     */
    public function testClearRouteCacheOfAMissingFileRaisesNoPhpError(): void
    {
        $this->underThrowingErrorHandler(function (): void {
            $this->assertTrue(Router::clearRouteCache($this->file));
        });

        $this->assertFileDoesNotExist($this->file);
    }

    /**
     * @throws Throwable
     */
    public function testUseRouteCacheAfterRespondThrows(): void
    {
        $router = new Router();
        $router->respond('GET', '/a', [UserController::class, 'show']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('useRouteCache() must be called before the first respond()');
        $router->useRouteCache($this->file);
    }

    /**
     * @throws Throwable
     */
    public function testUseRouteCacheTwiceThrows(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('useRouteCache() can be called only once');
        $router->useRouteCache($this->dir . '/other.php');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badPaths(): array
    {
        return [
            'relative' => ['routes.php'],
            'dot relative' => ['./routes.php'],
            'empty' => [''],
            'NUL byte' => ["/x\0y"],
            'drive relative' => ['C:routes.php'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('badPaths')]
    public function testUseRouteCacheRejectsRelativeOrNulPath(string $file): void
    {
        $router = new Router();

        $this->expectException(InvalidArgumentException::class);
        $router->useRouteCache($file);
    }

    /**
     * @throws Throwable
     */
    /**
     * @return array<string, array{string}>
     */
    public static function windowsPaths(): array
    {
        return ['backslash' => ['C:\\cache\\routes.php'], 'slash' => ['c:/cache/routes.php']];
    }

    /**
     * The drive form is accepted on every OS: PHP_OS_FAMILY is not "Windows" under Cygwin, which takes it too
     *
     * @throws Throwable
     */
    #[DataProvider('windowsPaths')]
    public function testUseRouteCacheTakesAWindowsAbsolutePath(string $file): void
    {
        $router = new Router();

        $this->assertFalse($router->useRouteCache($file));
        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function corruptCacheFiles(): array
    {
        return [
            'parse error' => ['<?php return ['],
            // A CompileError that is not a ParseError
            'compile error' => ['<?php abstract final class JaguaRouteCacheTestCompileError {} return [];'],
            'not an array' => ["<?php return 'x';"],
            'another format' => ["<?php return ['format' => [999, 1]];"],
            'throws' => ['<?php throw new \RuntimeException("boom");'],
            // Text before "<?php" is output: the include must not print it
            'no php tag' => ['return [];'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('corruptCacheFiles')]
    public function testCorruptCacheFileFallsBackToRecordMode(string $content): void
    {
        file_put_contents($this->file, $content);
        $router = new Router();
        $router->setLogger(new RecordingLogger());

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $data = $this->cached();
        $this->assertSame([RouteCache::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT], $data['format']);
    }

    /**
     * @throws Throwable
     */
    public function testRouteCacheStateIsOffWithoutUseRouteCache(): void
    {
        $this->assertSame(RouteCacheState::Off, (new Router())->routeCacheState());
    }

    /**
     * @throws Throwable
     */
    public function testLoadReturnsAValidCache(): void
    {
        $this->record();
        $data = $this->cached();
        $cache = new RouteCache($this->file);

        $this->assertTrue($cache->load());
        $this->assertSame($data['index'], $cache->indexState());
        $this->assertSame($data['entries'][0], $cache->entry(0));
    }

    /**
     * A missing file is the normal state before the first request, and a path that names a directory is no file
     * either: the load fails, and neither one is logged
     *
     * @throws Throwable
     */
    public function testLoadRejectsAMissingFileOrADirectoryWithoutALogLine(): void
    {
        $logger = new RecordingLogger();

        $this->assertFalse((new RouteCache($this->file, $logger))->load());
        $this->assertFalse((new RouteCache($this->dir, $logger))->load());
        $this->assertSame([], $logger->records);
    }

    /**
     * A route built from a loaded cache matches with the regex the file holds: the cache saves its compile
     *
     * @throws Throwable
     */
    public function testAWarmRouteMatchesWithTheStoredRegex(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/users/[:id]', [UserController::class, 'show']);
        });
        $data = $this->cached();
        $data['entries'][0]['regex'] = '`^/users/(?P<id>x+)$`D';
        $this->writeCached($data);

        $router = new Router();
        $this->assertTrue($router->useRouteCache($this->file));

        $this->assertSame('xx', $router->match('/users/xx', 'GET')->params[0]['id'] ?? null);
        $this->assertSame([], $router->match('/users/y', 'GET')->routes);
    }

    /**
     * A route whose regex does not compile is stored without one: the write does not fail, and a warm Router
     * fails on it as a Router without the cache does
     *
     * @throws Throwable
     */
    public function testARouteWithAnInvalidRegexIsStoredWithoutOne(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '@^/broken(', [UserController::class, 'show']);
        };
        try {
            $this->record($register);
            $this->fail('The invalid regex must fail the match');
        } catch (RoutePathCompilationException) {
            // The first match() wrote the file before the matcher compiled the broken route
        }
        $entry = $this->cached()['entries'][1];
        $this->assertArrayHasKey('regex', $entry);
        $this->assertNull($entry['regex']);

        $router = new Router();
        $this->assertTrue($router->useRouteCache($this->file));
        $this->expectException(RoutePathCompilationException::class);
        $router->match('/a', 'GET');
    }

    /**
     * A cache written by an older Jagua must not be loaded: the file holds the route regexes, so FORMAT must
     * change whenever the regex a route compiles to changes
     *
     * @throws Throwable
     */
    public function testFormatTracksTheRouteRegexes(): void
    {
        $paths = [
            '/a',
            '/users/[i:id]',
            '/[:a]/[:b]?/[*:rest]',
            '/f/[a:x].[json|xml:fmt]?',
            '/h/[h:hex]/[**:all]',
            '@^/custom/(\d+)$',
            '!/negated',
            '!@^/neg-custom',
            '*',
        ];
        $regexes = '';
        foreach ($paths as $path) {
            $regexes .= (new Route('strlen', $path))->getCompiledRegex() . "\n";
            $regexes .= (new Route('strlen', $path, namespace: '/ns/[i:nsid]'))->getCompiledRegex() . "\n";
        }

        $this->assertSame(2, RouteCache::FORMAT);
        $this->assertSame(
            '782f49159a1c657621dcab9b778023f5',
            md5($regexes),
            'the route regexes changed: bump RouteCache::FORMAT and update this hash'
        );
    }

    /**
     * @throws Throwable
     */
    public function testLoadRejectsAnUnreadableFile(): void
    {
        $this->skipAsRoot();
        file_put_contents($this->file, '<?php return [];');
        chmod($this->file, 0);

        $this->assertFalse($this->quietCache()->load());
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('corruptCacheFiles')]
    public function testLoadRejectsACorruptFile(string $content): void
    {
        file_put_contents($this->file, $content);

        $this->assertFalse($this->quietCache()->load());
    }

    /**
     * The cache file runs outside the RouteCache object: it cannot see $this
     *
     * @throws Throwable
     */
    public function testLoadIncludesTheFileWithoutThis(): void
    {
        $this->record();
        $data = $this->cached();
        file_put_contents($this->file, '<?php return isset($this) ? null : ' . var_export($data, true) . ';');

        $this->assertTrue($this->quietCache()->load());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function topLevelKeys(): array
    {
        $keys = [];
        foreach (['format', 'count', 'closures', 'setup', 'eager', 'names', 'duplicate', 'index', 'entries'] as $key) {
            $keys[$key] = [$key];
        }

        return $keys;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('topLevelKeys')]
    public function testLoadRejectsAFileWithoutATopLevelKey(string $key): void
    {
        $this->record();
        $data = $this->cached();
        unset($data[$key]);
        $this->writeCached($data);

        $this->assertFalse($this->quietCache()->load());
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function wrongTypes(): array
    {
        return [
            'count' => ['count', '1', 'the key "count" holds string'],
            'closures' => ['closures', null, 'the key "closures" holds null'],
            'setup' => ['setup', 1, 'the key "setup" holds int'],
            'eager' => ['eager', 'x', 'the key "eager" holds string'],
            'names' => ['names', 'x', 'the key "names" holds string'],
            'duplicate' => ['duplicate', 'x', 'the key "duplicate" holds string'],
            'index' => ['index', 'x', 'the key "index" holds string'],
            'entries' => ['entries', 'x', 'the key "entries" holds string'],
        ];
    }

    /**
     * A file with a top-level value of the wrong type (a hand-edited file) is logged with the key and recorded
     * again, and nothing of it reaches the new file
     *
     * @throws Throwable
     */
    #[DataProvider('wrongTypes')]
    public function testAValueOfTheWrongTypeFallsBackToRecordMode(string $key, mixed $value, string $reason): void
    {
        $this->record(static function (Router $router): void {
            $router->respond(null, '*', [UserController::class, 'show'], name: 'm');
            $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
            $router->respond('GET', '/b', [UserController::class, 'show'], name: 'a');
        });
        $data = $this->cached();
        $data[$key] = $value;
        $this->writeCached($data);
        $router = new Router();
        $logger = new RecordingLogger();
        $router->setLogger($logger);

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame($reason, $logger->records[0]['context']['reason'] ?? null);
        $router->respond('GET', '/c', [UserController::class, 'show'], name: 'c');
        $router->match('/c', 'GET');
        $data = $this->cached();
        $this->assertSame(1, $data['count']);
        $this->assertSame(['c' => 0], $data['names']);
        $this->assertSame([], $data['eager']);
        $this->assertNull($data['duplicate']);
    }

    /**
     * A cache file that exists but cannot be used is logged with the reason, once: the Router records it again
     *
     * @throws Throwable
     */
    public function testLoggerGetsTheIgnoredFile(): void
    {
        file_put_contents($this->file, "<?php return ['format' => [999, 1]];");

        $this->assertSame(
            [[
                'level' => LogLevel::NOTICE,
                'message' => 'Jagua route cache: {file} ignored: {reason}',
                'context' => ['file' => $this->file, 'reason' => 'it has another format'],
            ]],
            $this->recordWith($this->file)
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ignoredFiles(): array
    {
        return [
            'throws' => ['<?php throw new \RuntimeException("boom");', 'RuntimeException: boom'],
            'prints' => ['x<?php return [];', 'it prints output'],
            'not an array' => ["<?php return 'x';", 'it does not return an array'],
            'no key' => [
                '<?php return ["format" => [' . RouteCache::FORMAT . ', ' . FilterRefineRouteIndex::CACHE_FORMAT
                . ']];',
                'it lacks the key "count"',
            ],
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('ignoredFiles')]
    public function testTheLogSaysWhyTheFileWasIgnored(string $content, string $reason): void
    {
        file_put_contents($this->file, $content);

        $this->assertSame($reason, $this->recordWith($this->file)[0]['context']['reason'] ?? null);
    }

    /**
     * An unreadable file is logged with the PHP error of the include
     *
     * @throws Throwable
     */
    public function testTheLogOfAnUnreadableFileHoldsThePhpError(): void
    {
        $this->skipAsRoot();
        file_put_contents($this->file, '<?php return [];');
        chmod($this->file, 0);

        $this->assertStringContainsString(
            'Failed to open stream',
            (string)($this->recordWith($this->file)[0]['context']['reason'] ?? '')
        );
    }

    /**
     * A warm Router finds the same routes and params as a Router that registered the routes, for the whole
     * route table of a real app: static, dynamic, 404, 405, namespace and overlong URIs
     *
     * @throws Throwable
     */
    public function testWarmCacheMatchesLikeTheUncachedRouter(): void
    {
        $register = static function (Router $router): void {
            foreach (MateCatRouteTable::routes() as $route) {
                $add = static fn(Router $r) => $r->respond(
                    $route['method'],
                    $route['path'],
                    [UserController::class, 'show']
                );
                if ($route['namespace'] === '') {
                    $add($router);
                } else {
                    $router->with($route['namespace'], $add);
                }
            }
        };
        $this->record($register);
        $uncached = new Router();
        $register($uncached);
        $warm = new Router();

        $this->assertTrue($warm->useRouteCache($this->file));
        $uris = (new MateCatRouteTable())->sampleUris();
        $uris[] = '/api/v3/' . str_repeat('x', 1100);
        $uris[] = '/api/' . str_repeat('a/', 20);
        foreach ($uris as $uri) {
            foreach (['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'HEAD'] as $method) {
                $this->assertSame(
                    self::described($uncached->match($uri, $method)),
                    self::described($warm->match($uri, $method)),
                    $method . ' ' . $uri
                );
            }
        }
    }

    /**
     * Loading builds the middleware and the custom regex routes; a match builds only the routes it finds
     *
     * @throws Throwable
     */
    public function testWarmCacheBuildsOnlyTheHitRoute(): void
    {
        $this->record(static function (Router $router): void {
            $router->middleware([UserController::class, 'show']);
            $router->respond('GET', '/alpha/[i:id]', [UserController::class, 'show']);
            $router->respond('GET', '/beta/[i:id]', [UserController::class, 'show']);
            $router->respond('GET', '/gamma', [UserController::class, 'show']);
            $router->respond('GET', '@^/re', [UserController::class, 'show']);
        });
        $factory = self::countingFactory();
        $warm = new Router(routeFactory: $factory);

        $warm->useRouteCache($this->file);
        $this->assertSame(['*', '@^/re'], $factory->built);
        $warm->match('/beta/5', 'GET');
        $this->assertSame(['*', '@^/re', '/beta/[i:id]'], $factory->built);
    }

    /**
     * @throws Throwable
     */
    public function testLazyBuildUsesTheEntryNamespace(): void
    {
        $this->record(static function (Router $router): void {
            $router->with('/admin', static function (Router $router): void {
                $router->respond('GET', '/users', [UserController::class, 'show']);
            });
        });
        $factory = self::countingFactory();
        $warm = new Router(routeFactory: $factory);
        $warm->useRouteCache($this->file);

        $this->assertCount(1, $warm->match('/admin/users', 'GET')->routes);
        $this->assertSame(['/admin'], $factory->namespaces);
        $this->assertSame('', $factory->getNamespace());
    }

    /**
     * @throws Throwable
     */
    public function testFactoryThatRewritesPathsTheSameWayWorks(): void
    {
        $factory = self::prefixingFactory('/v1');
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
        }, $factory);
        $warm = new Router(routeFactory: $factory);
        $warm->useRouteCache($this->file);

        $this->assertSame('1', $warm->match('/v1/users/1', 'GET')->params[0]['id'] ?? null);
    }

    /**
     * @return array<string, array{string, ?string, AbstractRouteFactory, AbstractRouteFactory, string, string}>
     */
    public static function changedFactories(): array
    {
        return [
            'path' => [
                '/users/[i:id]', 'user', self::prefixingFactory('/v1'), self::prefixingFactory('/v2'), '/v1/users/1',
                'The route factory built the cached route #0 as "/v2/users/[i:id]" (name: user), but the route cache '
                . 'holds "/v1/users/[i:id]" (name: user): the route factory must build the same path and name for '
                . 'the same inputs, or the route cache must be off',
            ],
            'name' => [
                '/users/[i:id]', 'user', self::renamingFactory('.v1'), self::renamingFactory('.v2'), '/users/1',
                'The route factory built the cached route #0 as "/users/[i:id]" (name: user.v2), but the route '
                . 'cache holds "/users/[i:id]" (name: user.v1)',
            ],
            'unnamed route' => [
                '/users', null, self::prefixingFactory('/v1'), self::prefixingFactory('/v2'), '/v1/users',
                'The route factory built the cached route #0 as "/v2/users", but the route cache holds "/v1/users": ',
            ],
        ];
    }

    /**
     * A route factory that builds a cached route with another path or name throws, and the message of an
     * unnamed route shows no name
     *
     * @throws Throwable
     */
    #[DataProvider('changedFactories')]
    public function testFactoryWhoseOutputChangesThrowsRouteCacheException(
        string $path,
        ?string $name,
        AbstractRouteFactory $recordFactory,
        AbstractRouteFactory $warmFactory,
        string $uri,
        string $message
    ): void {
        $this->record(static function (Router $router) use ($path, $name): void {
            $router->respond('GET', $path, [UserController::class, 'show'], name: $name);
        }, $recordFactory);
        $warm = new Router(routeFactory: $warmFactory);
        $warm->useRouteCache($this->file);

        $this->expectException(RouteCacheException::class);
        $this->expectExceptionMessage($message);
        $warm->match($uri, 'GET');
    }

    /**
     * A middleware the factory builds differently fails the load itself, and leaves the Router as new: no route
     * of the cache stays in the index
     *
     * @throws Throwable
     */
    public function testAFailedLoadLeavesNoCachedRoute(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond(null, '*', [UserController::class, 'show'], name: 'm');
            $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
        }, self::renamingFactory('.v1'));
        $warm = new Router(routeFactory: self::renamingFactory('.v2'));

        try {
            $warm->useRouteCache($this->file);
            $this->fail('useRouteCache() must throw');
        } catch (RouteCacheException $e) {
            $this->assertStringContainsString(
                '(name: m.v2), but the route cache holds "*" (name: m.v1)',
                $e->getMessage()
            );
        }
        $this->assertSame(RouteCacheState::Off, $warm->routeCacheState());
        $result = $warm->match('/a', 'GET');
        $this->assertSame([], $result->middleware);
        $this->assertSame([], $result->routes);
    }

    /**
     * @throws Throwable
     */
    public function testRenamingFactoryKeepsNamesAsWithoutTheCache(): void
    {
        $factory = self::renamingFactory('.v1');
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
        }, $factory);
        $warm = new Router(routeFactory: $factory);
        $warm->useRouteCache($this->file);

        $this->assertSame('/users/5', $warm->getPathFor('user.v1', ['id' => '5']));
        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('No such route with name: user');
        $warm->getPathFor('user');
    }

    /**
     * @throws Throwable
     */
    public function testGetPathForWorksFromTheCache(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
        });
        $warm = new Router();
        $warm->useRouteCache($this->file);

        $this->assertSame('/users/5', $warm->getPathFor('user', ['id' => '5']));
        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('No such route with name: nope');
        $warm->getPathFor('nope');
    }

    /**
     * A route added through routes() is found by name, as without the cache
     *
     * @throws Throwable
     */
    public function testGetPathForFindsARouteAddedThroughRoutes(): void
    {
        $this->record();
        $warm = new Router();
        $warm->useRouteCache($this->file);

        $warm->routes()->addRoute(new Route(fn() => null, '/extra', name: 'extra'));

        $this->assertSame('/extra', $warm->getPathFor('extra'));
        $this->assertSame('/a', $warm->getPathFor('a'));
    }

    /**
     * A route added through routes() with the name of a cached route makes getPathFor() throw, as without the
     * cache
     *
     * @throws Throwable
     */
    public function testARouteAddedThroughRoutesWithACachedNameThrows(): void
    {
        $this->record();
        $warm = new Router();
        $warm->useRouteCache($this->file);

        $warm->routes()->addRoute(new Route(fn() => null, '/other', name: 'a'));

        $this->expectException(DuplicateRouteNameException::class);
        $warm->getPathFor('a');
    }

    /**
     * Two routes that share a name make getPathFor() throw for any name, with the pair the uncached Router
     * reports: the name whose second holder comes first
     *
     * @throws Throwable
     */
    public function testDuplicateNameThrowsForAnyNameAsWithoutTheCache(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show'], name: 'x');
            $router->respond('GET', '/b', [UserController::class, 'show'], name: 'y');
            $router->respond('GET', '/c', [UserController::class, 'show'], name: 'y');
            $router->respond('GET', '/d', [UserController::class, 'show'], name: 'x');
            $router->respond('GET', '/e', [UserController::class, 'show'], name: 'ok');
        };
        $this->record($register);
        $uncached = new Router();
        $register($uncached);
        $warm = new Router();
        $warm->useRouteCache($this->file);

        foreach ([$uncached, $warm] as $router) {
            try {
                $router->getPathFor('ok');
                $this->fail('getPathFor() must report the duplicate name');
            } catch (DuplicateRouteNameException $e) {
                $this->assertSame('Route name "y" is used by two routes: "/b" and "/c".', $e->getMessage());
            }
        }
    }

    /**
     * routes() builds every cached route, in registration order, and drops what a caller put in an injected
     * collection: the cache and a hand-filled collection do not mix
     *
     * @throws Throwable
     */
    public function testRoutesBuildsEveryCachedRouteInOrder(): void
    {
        $this->record(static function (Router $router): void {
            $router->middleware([UserController::class, 'show']);
            $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
            $router->respond('GET', '@^/re', [UserController::class, 'show']);
            $router->respond('GET', '/b', [UserController::class, 'show']);
        });
        $warm = new Router(routes: new RouteCollection(['hand' => new Route(fn() => null, '/hand')]));
        $warm->useRouteCache($this->file);

        $paths = array_map(static fn(Route $route): string => $route->originalPath, $warm->routes()->all());
        $this->assertSame(['*', '/a', '@^/re', '/b'], array_values($paths));
        $this->assertSame('/a', $warm->routes()->get('a')?->originalPath);
    }

    /**
     * A route added to the collection after the first routes() stays: only the first call loads the cache
     *
     * @throws Throwable
     */
    public function testRoutesLoadsTheCacheOnlyOnce(): void
    {
        $this->record();
        $warm = new Router();
        $warm->useRouteCache($this->file);
        $added = new Route(fn() => null, '/added');

        $warm->routes()->addRoute($added);
        $this->assertContains($added, $warm->routes()->all());
    }

    /**
     * getPathFor() on a warm start builds only the route it names
     *
     * @throws Throwable
     */
    public function testGetPathForBuildsOnlyTheNamedRoute(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show'], name: 'user');
        });
        $factory = self::countingFactory();
        $warm = new Router(routeFactory: $factory);
        $warm->useRouteCache($this->file);

        $warm->getPathFor('user', ['id' => '5']);
        $this->assertSame(['/users/[i:id]'], $factory->built);
    }

    /**
     * In record mode the names come from the routes, not from the cache: a route registered after the first
     * match() is not in the cache, and getPathFor() finds it
     *
     * @throws Throwable
     */
    public function testGetPathForInRecordModeFindsALateRoute(): void
    {
        $router = new Router();
        $router->setLogger(new RecordingLogger());
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/', 'GET');
        $router->respond('GET', '/late', [UserController::class, 'show'], name: 'late');

        $this->assertSame('/late', $router->getPathFor('late'));
    }

    /**
     * A route factory that throws while building a cached route leaves the factory namespace as it found it
     *
     * @throws Throwable
     */
    public function testAFactoryThatThrowsKeepsTheNamespace(): void
    {
        $this->record(static function (Router $router): void {
            $router->with('/admin', static function (Router $router): void {
                $router->respond('GET', '/users', [UserController::class, 'show']);
            });
        });
        $factory = new class extends AbstractRouteFactory {
            /**
             * @throws RuntimeException Always
             */
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                throw new RuntimeException('factory down');
            }
        };
        $warm = new Router(routeFactory: $factory);
        $warm->useRouteCache($this->file);

        try {
            $warm->match('/admin/users', 'GET');
            $this->fail('the route factory must throw');
        } catch (RuntimeException $e) {
            $this->assertSame('factory down', $e->getMessage());
        }
        $this->assertSame('', $factory->getNamespace());
    }

    /**
     * @throws Throwable
     */
    public function testWarmStateIsReported(): void
    {
        $this->record();
        $router = new Router();

        $this->assertTrue($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::Warm, $router->routeCacheState());
    }

    /**
     * @throws Throwable
     */
    public function testNeedsReplayReadsTheClosuresAndSetupFlags(): void
    {
        $this->record();
        $data = $this->cached();
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$closures, $setup]) {
            $data['closures'] = $closures;
            $data['setup'] = $setup;
            $this->writeCached($data);
            $cache = new RouteCache($this->file);

            $this->assertTrue($cache->load());
            $this->assertSame($closures, $cache->hasClosures());
            $this->assertSame($setup, $cache->hasSetup());
            $this->assertSame($closures || $setup, $cache->needsReplay());
        }
    }

    /**
     * A setup call on a warm start runs during or after the dispatch: it does not change the loaded flag
     *
     * @param Closure(Router): mixed $call
     * @throws Throwable
     */
    #[DataProvider('setupCalls')]
    public function testASetupCallOnAWarmStartKeepsTheLoadedSetupFlag(Closure $call): void
    {
        $this->record();
        $cache = new RouteCache($this->file);
        $cache->load();

        $cache->markSetup();
        $this->assertFalse($cache->hasSetup());
        $before = (string)file_get_contents($this->file);
        $router = new Router();
        $router->useRouteCache($this->file);
        $call($router);
        $router->match('/a', 'GET');
        $this->assertSame(RouteCacheState::Warm, $router->routeCacheState());
        $this->assertSame($before, (string)file_get_contents($this->file));
    }

    /**
     * The route file runs on a warm start because the app ignores the true that useRouteCache() returned.
     * Each respond() call is checked against its entry and skipped, so every route is registered once and
     * matches as it does without the cache.
     *
     * @throws Throwable
     */
    public function testRespondAfterAWarmLoadRegistersEachRouteOnce(): void
    {
        $register = static function (Router $router): void {
            $router->middleware([UserController::class, 'show']);
            $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
            $router->with('/ns', static function (Router $router): void {
                $router->respond('POST', '/b/[i:id]', [UserController::class, 'list']);
            });
        };
        $this->record($register);
        $warm = new Router();

        $this->assertTrue($warm->useRouteCache($this->file));
        $register($warm);
        self::assertMatchesUncached($register, $warm, [['/a', 'GET'], ['/ns/b/5', 'POST']]);
        $this->assertCount(3, $warm->routes()->all());
        $this->assertSame('/a', $warm->getPathFor('a'));
    }

    /**
     * A cache with a closure route is loaded, and the app runs its route file, which registers the closure
     * routes again. The cache file does not change.
     *
     * @throws Throwable
     */
    public function testACacheWithAClosureRouteIsReplayed(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/a', fn() => null);
        };
        $this->record($register);
        $before = (string)file_get_contents($this->file);
        $router = new Router();

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::CacheWithClosures, $router->routeCacheState());
        $register($router);
        $router->match('/a', 'GET');
        $this->assertSame($before, (string)file_get_contents($this->file));
    }

    /**
     * A setup call in the route file makes every request run the route file again
     *
     * @param Closure(Router): mixed $call
     * @throws Throwable
     */
    #[DataProvider('setupCalls')]
    public function testSetupFlagMakesUseRouteCacheReturnFalse(Closure $call): void
    {
        $register = static function (Router $router) use ($call): void {
            $call($router);
            $router->respond('GET', '/a', [UserController::class, 'show']);
        };
        $this->record($register);
        $router = new Router();

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::CacheWithSetup, $router->routeCacheState());
        $register($router);
        $this->assertSame([[], ['"GET" /a'], [[]]], self::described($router->match('/a', 'GET')));
    }

    /**
     * @throws Throwable
     */
    public function testTheSetupStateWinsOverTheClosuresState(): void
    {
        $this->record(static function (Router $router): void {
            $router->onError(fn() => null);
            $router->respond('GET', '/a', fn() => null);
        });
        $router = new Router();

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::CacheWithSetup, $router->routeCacheState());
    }

    /**
     * When the route file runs with a loaded cache, the cached calls are skipped and nothing is built for them.
     * The closure routes are built and placed at their ordinals.
     *
     * @throws Throwable
     */
    public function testReplaySkipsCachedCallsAndRegistersClosuresLive(): void
    {
        $register = static function (Router $router): void {
            $router->middleware(fn() => null);
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
            $router->respond('GET', '/ping', fn() => 'pong');
        };
        $this->record($register);
        $factory = self::countingFactory();
        $router = new Router(routeFactory: $factory);

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::CacheWithClosures, $router->routeCacheState());
        $this->assertSame([], $factory->built);
        $register($router);
        $this->assertSame(['*', '/ping'], $factory->built);
        self::assertMatchesUncached($register, $router, [['/ping', 'GET'], ['/users/5', 'GET']]);
    }

    /**
     * A cached lazy callback is compared by its class name, so the replay loads no class
     *
     * @throws Throwable
     */
    public function testReplaySkipDoesNotAutoload(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/a', ['Jagua\\NoSuchClass', 'run']);
            $router->respond('GET', '/b', fn() => null);
        };
        $this->record($register);
        $loaded = [];
        $autoload = static function (string $class) use (&$loaded): void {
            $loaded[] = $class;
        };
        spl_autoload_register($autoload);
        try {
            $router = new Router();
            $router->useRouteCache($this->file);
            $register($router);
            $router->match('/b', 'GET');
        } finally {
            spl_autoload_unregister($autoload);
        }

        $this->assertNotContains('Jagua\\NoSuchClass', $loaded);
    }

    /**
     * @throws Throwable
     */
    public function testReplayChangedPathThrowsWithTheSpecMessage(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/user/[i:id]', [UserController::class, 'show']);
            $router->respond('GET', '/ping', fn() => 'pong');
        });
        $router = new Router();
        $this->assertFalse($router->useRouteCache($this->file));

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('Route cache is stale: respond() call #0 registers GET /users/[i:id] => '
            . UserController::class . '::show, but the cache file ' . $this->file . ' holds GET /user/[i:id] => '
            . UserController::class . '::show at that position. The routes changed after the cache was written: '
            . 'delete the cache file and reload.');
        $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
    }

    /**
     * Calls that each change one respond() argument of the recorded route
     * GET /ns + /a => UserController::show (name: a)
     *
     * @return array<string, array{Closure(Router): void, string}>
     */
    public static function changedCalls(): array
    {
        $show = [UserController::class, 'show'];
        $in = static fn(string $namespace, Closure $respond): Closure
            => static fn(Router $router) => $router->with($namespace, $respond);

        return [
            'method' => [
                $in('/ns', static fn(Router $r) => $r->respond('POST', '/a', $show, name: 'a')),
                'POST /ns/a => ' . UserController::class . '::show (name: a)',
            ],
            'methods' => [
                $in('/ns', static fn(Router $r) => $r->respond(['GET', HttpMethod::POST], '/a', $show, name: 'a')),
                'GET|POST /ns/a => ' . UserController::class . '::show (name: a)',
            ],
            'no method' => [
                $in('/ns', static fn(Router $r) => $r->respond(null, '/a', $show, name: 'a')),
                '* /ns/a => ' . UserController::class . '::show (name: a)',
            ],
            'path' => [
                $in('/ns', static fn(Router $r) => $r->respond('GET', '/b', $show, name: 'a')),
                'GET /ns/b => ' . UserController::class . '::show (name: a)',
            ],
            'namespace' => [
                $in('/nt', static fn(Router $r) => $r->respond('GET', '/a', $show, name: 'a')),
                'GET /nt/a => ' . UserController::class . '::show (name: a)',
            ],
            'source' => [
                $in('/ns', static fn(Router $r) => $r->respond('GET', '/a', 'phpversion', name: 'a')),
                'GET /ns/a => phpversion (name: a)',
            ],
            'name' => [
                $in('/ns', static fn(Router $r) => $r->respond('GET', '/a', $show, name: 'b')),
                'GET /ns/a => ' . UserController::class . '::show (name: b)',
            ],
            'no name' => [
                $in('/ns', static fn(Router $r) => $r->respond('GET', '/a', $show)),
                'GET /ns/a => ' . UserController::class . '::show',
            ],
        ];
    }

    /**
     * @param Closure(Router): void $replay The changed call
     * @param string $registered How the message shows it
     * @throws Throwable
     */
    #[DataProvider('changedCalls')]
    public function testEachComparedFieldThrows(Closure $replay, string $registered): void
    {
        $this->record(static function (Router $router): void {
            $router->with('/ns', static function (Router $router): void {
                $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
            });
            $router->respond('GET', '/ping', fn() => 'pong');
        });
        $router = new Router();
        $router->useRouteCache($this->file);

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('respond() call #0 registers ' . $registered . ', but the cache file '
            . $this->file . ' holds GET /ns/a => ' . UserController::class . '::show (name: a) at that position.');
        $replay($router);
    }

    /**
     * Route files whose first call changes the kind of its callback: the recorded route file, the changed call,
     * and how the message shows the call and the entry
     *
     * @return array<string, array{Closure(Router): void, Closure(Router): void, string, string}>
     */
    public static function changedCallbackKinds(): array
    {
        $show = [UserController::class, 'show'];

        return [
            'a cacheable call against a closure entry' => [
                static fn(Router $r) => $r->respond('GET', '/a', fn() => null),
                static fn(Router $r) => $r->respond('GET', '/a', $show),
                'GET /a => ' . UserController::class . '::show',
                'GET /a => {closure}',
            ],
            'a closure call against a cacheable entry' => [
                static function (Router $r) use ($show): void {
                    $r->respond('GET', '/a', $show);
                    $r->respond('GET', '/b', fn() => null);
                },
                static fn(Router $r) => $r->respond('GET', '/a', fn() => null),
                'GET /a => {closure}',
                'GET /a => ' . UserController::class . '::show',
            ],
        ];
    }

    /**
     * A call whose callback is a closure where the entry holds a cacheable callback, or the reverse, does not
     * match its entry
     *
     * @param Closure(Router): void $recorded The route file that wrote the cache
     * @param Closure(Router): void $replay The changed call
     * @param string $registered How the message shows the call
     * @param string $cached How the message shows the entry
     * @throws Throwable
     */
    #[DataProvider('changedCallbackKinds')]
    public function testACallbackOfAnotherKindThrows(
        Closure $recorded,
        Closure $replay,
        string $registered,
        string $cached
    ): void {
        $this->record($recorded);
        $router = new Router();
        $router->useRouteCache($this->file);

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('respond() call #0 registers ' . $registered . ', but the cache file '
            . $this->file . ' holds ' . $cached . ' at that position.');
        $replay($router);
    }

    /**
     * @return array<string, array{AbstractRouteFactory, string}>
     */
    public static function changedClosureFactories(): array
    {
        return [
            'path' => [self::prefixingFactory('/v1'), 'GET /v1/ping => {closure} (name: p)'],
            'name' => [self::renamingFactory('-x'), 'GET /ping => {closure} (name: p-x)'],
        ];
    }

    /**
     * A closure route is built again on each request. A factory that builds it with another path or name
     * than it did when the cache was written makes the cache stale.
     *
     * @param AbstractRouteFactory $factory The route factory of the replay
     * @param string $built How the message shows the route it builds
     * @throws Throwable
     */
    #[DataProvider('changedClosureFactories')]
    public function testClosureWhoseFactoryOutputChangedThrows(AbstractRouteFactory $factory, string $built): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/ping', fn() => 'pong', name: 'p');
        };
        $this->record($register);
        $router = new Router(routeFactory: $factory);
        $router->useRouteCache($this->file);

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('respond() call #0 registers ' . $built . ', but the cache file '
            . $this->file . ' holds GET /ping => {closure} (name: p) at that position.');
        $register($router);
    }

    /**
     * @throws Throwable
     */
    public function testReplayCountMismatchThrowsOnTheFirstMatch(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/b', fn() => null);
            $router->respond('GET', '/c', [UserController::class, 'show']);
        });
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->respond('GET', '/b', fn() => null);

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('Route cache is stale: the route files made 2 respond() calls, but the cache '
            . 'file ' . $this->file . ' holds 3 routes. The routes changed after the cache was written: delete the '
            . 'cache file and reload.');
        $router->match('/a', 'GET');
    }

    /**
     * A warm start that skips the route file makes no respond() call, so the count is not checked
     *
     * @throws Throwable
     */
    public function testAWarmStartWithoutTheRouteFileMatches(): void
    {
        $this->record();
        $router = new Router();
        $router->useRouteCache($this->file);

        $this->assertSame([[], ['"GET" /a'], [[]]], self::described($router->match('/a', 'GET')));
    }

    /**
     * A warm start whose route file runs but stops early fails the count check
     *
     * @throws Throwable
     */
    public function testAWarmStartWithAShortRouteFileThrows(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/b', [UserController::class, 'show']);
        });
        $router = new Router();
        $this->assertTrue($router->useRouteCache($this->file));
        $router->respond('GET', '/a', [UserController::class, 'show']);

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('the route files made 1 respond() calls');
        $router->match('/a', 'GET');
    }

    /**
     * @throws Throwable
     */
    public function testReplayPastTheEndThrows(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/b', fn() => null);
        };
        $this->record($register);
        $router = new Router();
        $router->useRouteCache($this->file);
        $register($router);

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('Route cache is stale: respond() call #2 registers GET /c => '
            . UserController::class . '::list, but the cache file ' . $this->file . ' holds only 2 routes. The '
            . 'routes changed after the cache was written: delete the cache file and reload.');
        $router->respond('GET', '/c', [UserController::class, 'list']);
    }

    /**
     * A closure middleware registered before a cached middleware runs before it, as it does without the cache
     *
     * @throws Throwable
     */
    public function testClosureMiddlewareKeepsItsOrderAgainstCachedMiddleware(): void
    {
        $register = static function (Router $router): void {
            $router->middleware(fn() => null, 'GET');
            $router->middleware([UserController::class, 'show']);
            $router->respond('GET', '/a', [UserController::class, 'show']);
        };
        $this->record($register);
        $router = new Router();
        $router->useRouteCache($this->file);
        $register($router);

        $this->assertSame(['"GET" *', 'null *'], self::described($router->match('/a', 'GET'))[0]);
        self::assertMatchesUncached($register, $router, [['/a', 'GET']]);
    }

    /**
     * A route registered outside the "if" runs although useRouteCache() returned true. The message says to
     * move the route into the route file, because deleting the cache file does not help.
     *
     * @throws Throwable
     */
    public function testRouteOutsideTheIfThrowsTheMisuseMessage(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/users/[i:id]', [UserController::class, 'show']);
            $router->get('/health', [UserController::class, 'list']);
        });
        $router = new Router();
        $this->assertTrue($router->useRouteCache($this->file));

        $this->expectException(RouteCacheStaleException::class);
        $this->expectExceptionMessage('Route cache misuse: respond() call #0 registers GET /health => '
            . UserController::class . '::list after useRouteCache() returned true, and the cache file ' . $this->file
            . ' holds GET /users/[i:id] => ' . UserController::class . '::show at that position. Register every '
            . 'route in the route file that runs only when useRouteCache() returns false; deleting the cache file '
            . 'does not fix this.');
        $router->get('/health', [UserController::class, 'list']);
    }

    /**
     * dispatch() never hands a route cache error to the onError() handlers. The error leaves dispatch(), and
     * the response is marked 500.
     *
     * @throws Throwable
     */
    public function testDispatchDoesNotHandRouteCacheExceptionsToOnError(): void
    {
        $this->record(static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/b', fn() => null);
        });
        $router = new Router();
        $handled = false;
        $router->onError(static function () use (&$handled): void {
            $handled = true;
        });
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);

        try {
            $router->dispatch(MockRequestFactory::create('/a'), null, false);
            $this->fail('dispatch() must throw');
        } catch (RouteCacheStaleException) {
            $this->assertFalse($handled);
            $this->assertSame(500, $router->response()->code());
        }
    }

    /**
     * getPathFor() throws for a closure route that the route file has not registered yet, and works once the
     * route file has registered it
     *
     * @throws Throwable
     */
    public function testGetPathForBeforeAClosureIsRegisteredThrowsRouteCacheException(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/c', fn() => null, name: 'c');
            $router->respond('GET', '/l', [UserController::class, 'show'], name: 'l');
        };
        $this->record($register);
        $router = new Router();
        $router->useRouteCache($this->file);

        $this->assertSame('/l', $router->getPathFor('l'));
        try {
            $router->getPathFor('c');
            $this->fail('getPathFor() must throw');
        } catch (RouteCacheException $e) {
            $this->assertSame(
                'Route #0 ("/c") is a closure route the route file has not registered yet',
                $e->getMessage()
            );
        }
        $register($router);
        $this->assertSame('/c', $router->getPathFor('c'));
    }

    /**
     * A loaded cache records nothing and writes nothing
     *
     * @throws Throwable
     */
    public function testALoadedCacheRecordsNothing(): void
    {
        $this->record();
        $before = (string)file_get_contents($this->file);
        $cache = new RouteCache($this->file);
        $cache->load();
        $index = new FilterRefineRouteIndex();
        $route = new Route(fn() => null, '/z');

        $cache->record($index->addRoute($route), 'GET', '/z', '', null, null, $route);
        $cache->markFailed();
        $cache->close($index);
        $this->assertFalse($cache->hasClosures());
        $this->assertSame($before, (string)file_get_contents($this->file));
    }

    /**
     * A PHP error the cache file raises does not reach an app error handler that throws
     *
     * @throws Throwable
     */
    public function testLoadRaisesNoPhpErrorFromTheFile(): void
    {
        file_put_contents($this->file, '<?php return $undefined;');

        $this->underThrowingErrorHandler(function (): void {
            $this->assertFalse($this->quietCache()->load());
        });
    }

    /**
     * A closure route is never built from the cache: asked before the route file registered it, it throws
     *
     * @throws Throwable
     */
    public function testAClosureEntryThrowsRouteCacheException(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/c', fn() => null, name: 'c');
        $router->match('/', 'GET');
        $data = $this->cached();
        $data['closures'] = false;
        $this->writeCached($data);
        $warm = new Router();
        $this->assertTrue($warm->useRouteCache($this->file));

        $this->expectException(RouteCacheException::class);
        $this->expectExceptionMessage('Route #0 ("/c") is a closure route the route file has not registered yet');
        $warm->getPathFor('c');
    }

    /**
     * A stored callback that is no longer callable (a method removed by a deploy that kept the cache file)
     * throws a RouteCacheException that names the route and the callback
     *
     * @throws Throwable
     */
    public function testAStoredCallbackThatIsNoLongerCallableThrowsRouteCacheException(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', 'phpversion');
        $router->match('/', 'GET');
        $data = $this->cached();
        $data['entries'][0]['source'] = 'JaguaNoSuchClass::method';
        $this->writeCached($data);
        $warm = new Router();
        $warm->useRouteCache($this->file);

        try {
            $warm->match('/a', 'GET');
            $this->fail('match() must throw');
        } catch (RouteCacheException $e) {
            $this->assertSame(
                'The cached route #0 ("/a") has a callback that is no longer callable: \'JaguaNoSuchClass::method\'',
                $e->getMessage()
            );
            $this->assertInstanceOf(InvalidCallableException::class, $e->getPrevious());
        }
    }

    /**
     * @throws Throwable
     */
    public function testAnEntryTheCacheLacksThrowsRouteCacheException(): void
    {
        $this->record();
        $cache = new RouteCache($this->file);
        $cache->load();

        $this->expectException(RouteCacheException::class);
        $this->expectExceptionMessage('The route cache has no entry #7');
        $cache->entry(7);
    }

    /**
     * A warm Router is freed as soon as the app drops it: the route index does not hold it
     *
     * @throws Throwable
     */
    public function testAWarmRouterIsFreedWithoutTheCycleCollector(): void
    {
        $this->record();
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->match('/a', 'GET');
        $weak = WeakReference::create($router);

        $wasEnabled = gc_enabled();
        gc_disable();
        try {
            unset($router);
            $this->assertNull($weak->get());
        } finally {
            if ($wasEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * An injected route index that outlives its Router still builds the cached routes
     *
     * @throws Throwable
     */
    public function testAnIndexThatOutlivesItsRouterStillBuildsTheCachedRoutes(): void
    {
        $this->record();
        $index = new FilterRefineRouteIndex();
        $router = new Router(routeIndex: $index);
        $router->useRouteCache($this->file);
        unset($router);

        $route = $index->routeAt(0);

        $this->assertSame('/a', $route->originalPath);
        $this->assertSame('a', $route->getName());
    }

    /**
     * Asserts that a Router matches each request as a Router without a cache does, after the same route file
     *
     * @param Closure(Router): void $register The route file
     * @param Router $router The Router under test, with its routes registered
     * @param list<array{string, string}> $requests Each request as a URI and a method
     *
     * @throws Throwable
     */
    private static function assertMatchesUncached(Closure $register, Router $router, array $requests): void
    {
        $uncached = new Router();
        $register($uncached);
        foreach ($requests as [$uri, $method]) {
            self::assertSame(
                self::described($uncached->match($uri, $method)),
                self::described($router->match($uri, $method)),
                $method . ' ' . $uri
            );
        }
    }

    /**
     * What a match found, comparable across two Routers: the method and full path of each route, and the params
     *
     * @return array{array<int, string>, array<int, string>, array<int, array<int|string, string|null>>}
     */
    private static function described(MatchResult $result): array
    {
        $describe = static fn(Route $route): string => json_encode($route->method) . ' ' . $route->namespace
            . $route->originalPath;

        return [array_map($describe, $result->middleware), array_map($describe, $result->routes), $result->params];
    }

    /**
     * A route factory that records the path and the namespace of each route it builds
     *
     * @return AbstractRouteFactory&object{built: list<string>, namespaces: list<string>}
     */
    private static function countingFactory(): AbstractRouteFactory
    {
        return new class extends AbstractRouteFactory {
            /** @var list<string> */
            public array $built = [];

            /** @var list<string> */
            public array $namespaces = [];

            /** @throws InvalidArgumentException */
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                $this->built[] = (string)$path;
                $this->namespaces[] = $this->namespace;

                return $this->newRoute($callback, $path, $method, $name);
            }
        };
    }

    /**
     * A route factory that puts a suffix after every name
     *
     * @param string $suffix The suffix
     */
    private static function renamingFactory(string $suffix): AbstractRouteFactory
    {
        return new class ($suffix) extends AbstractRouteFactory {
            public function __construct(private readonly string $suffix)
            {
                parent::__construct();
            }

            /** @throws InvalidArgumentException */
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                return $this->newRoute($callback, $path, $method, $name === null ? null : $name . $this->suffix);
            }
        };
    }

    /**
     * A route factory that puts a prefix before every path
     *
     * @param string $prefix The prefix
     */
    private static function prefixingFactory(string $prefix): AbstractRouteFactory
    {
        return new class ($prefix) extends AbstractRouteFactory {
            public function __construct(private readonly string $prefix)
            {
                parent::__construct();
            }

            /** @throws InvalidArgumentException */
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                return $this->newRoute($callback, $this->prefix . $path, $method, $name);
            }
        };
    }

    /**
     * A RouteCache for the test file with a logger that keeps the notice of an ignored file out of the output
     *
     * @throws InvalidArgumentException Never: the test file is absolute
     */
    private function quietCache(): RouteCache
    {
        return new RouteCache($this->file, new RecordingLogger());
    }

    /**
     * The array the cache file returns
     *
     * @return array<mixed>
     */
    private function cached(): array
    {
        $data = include $this->file;
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * Writes $data as the cache file, the way a hand edit of the file would
     *
     * @param array<mixed> $data
     */
    private function writeCached(array $data): void
    {
        file_put_contents($this->file, '<?php return ' . var_export($data, true) . ';');
    }

    /**
     * With a loaded cache and no route file, routeSource() reads the source from the cache entry
     *
     * @throws Throwable
     */
    public function testRouteSourceComesFromTheCacheWhenLoaded(): void
    {
        $this->record();
        $router = new Router();

        $this->assertTrue($router->useRouteCache($this->file));
        $ordinal = array_key_first($router->match('/a', 'GET')->routes);
        $this->assertNotNull($ordinal);
        $this->assertSame([UserController::class, 'show'], $router->routeSource($ordinal));
    }

    /**
     * The route cache stores a bare string and stays warm: the class it names is never looked for
     *
     * @throws Throwable
     */
    public function testABareStringComesFromTheCache(): void
    {
        $this->record(static fn(Router $router) => $router->get('/a', 'App\\NoSuchHandler'));
        $router = new Router();

        $this->assertTrue($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::Warm, $router->routeCacheState());
        $ordinal = array_key_first($router->match('/a', 'GET')->routes);
        $this->assertNotNull($ordinal);
        $this->assertSame('App\\NoSuchHandler', $router->routeSource($ordinal));
    }

    /**
     * A function a deploy removed reads as a bare string: match() finds its route, which throws when it runs
     *
     * @throws Throwable
     */
    public function testARemovedFunctionInTheCacheThrowsWhenTheRouteRuns(): void
    {
        $this->record(static fn(Router $router) => $router->get('/a', 'phpversion'));
        $data = $this->cached();
        $data['entries'][0]['source'] = 'jagua_no_such_function';
        $this->writeCached($data);
        $router = new Router();
        $router->useRouteCache($this->file);

        $routes = $router->match('/a', 'GET')->routes;

        $ordinal = array_key_first($routes);
        $this->assertNotNull($ordinal);
        $this->expectException(InvalidCallableException::class);
        $this->expectExceptionMessage('route callback jagua_no_such_function');
        ($routes[$ordinal]->callback)();
    }

    /**
     * In a replayed cache the closure route has a null source, as its cache entry holds, and the lazy one its pair
     *
     * @throws Throwable
     */
    public function testRouteSourceIsNullForAReplayedClosureRoute(): void
    {
        $register = static function (Router $router): void {
            $router->respond('GET', '/a', [UserController::class, 'show']);
            $router->respond('GET', '/b', fn() => null);
        };
        $this->record($register);
        $router = new Router();

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::CacheWithClosures, $router->routeCacheState());
        $register($router);
        $lazy = array_key_first($router->match('/a', 'GET')->routes);
        $closure = array_key_first($router->match('/b', 'GET')->routes);
        $this->assertNotNull($lazy);
        $this->assertNotNull($closure);
        $this->assertSame([UserController::class, 'show'], $router->routeSource($lazy));
        $this->assertNull($router->routeSource($closure));
    }

    /**
     * While the first request records the cache, routeSource() reads the callback respond() got
     *
     * @throws Throwable
     */
    public function testRouteSourceWhileRecording(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show']);

        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
        $ordinal = array_key_first($router->match('/a', 'GET')->routes);
        $this->assertNotNull($ordinal);
        $this->assertSame([UserController::class, 'show'], $router->routeSource($ordinal));
    }

    /**
     * With a loaded cache, an ordinal no route has throws InvalidRouteOrdinalException, as without the cache
     *
     * @throws Throwable
     */
    public function testRouteSourceRejectsAnUnknownOrdinalWithALoadedCache(): void
    {
        $this->record();
        $router = new Router();
        $this->assertTrue($router->useRouteCache($this->file));

        try {
            $router->routeSource(99);
            $this->fail('routeSource() accepted an ordinal no route has');
        } catch (InvalidRouteOrdinalException $e) {
            $this->assertSame('No route has the ordinal 99', $e->getMessage());
            $this->assertInstanceOf(RouteCacheException::class, $e->getPrevious());
        }
    }

    /**
     * Records a cache file: the routes $register adds, or one route named "a" at "/a"
     *
     * @param Closure(Router): void|null $register Adds the routes to the recording Router
     * @param AbstractRouteFactory|null $factory The route factory of the recording Router
     *
     * @throws Throwable
     */
    private function record(?Closure $register = null, ?AbstractRouteFactory $factory = null): void
    {
        $router = new Router(routeFactory: $factory);
        $router->useRouteCache($this->file);
        if ($register === null) {
            $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
        } else {
            $register($router);
        }
        $router->match('/a', 'GET');
    }

    /**
     * Records one route with a route cache file, and returns what the logger got
     *
     * @param string $file The cache file
     *
     * @return list<array{level: mixed, message: string, context: array<mixed>}>
     * @throws Throwable
     */
    private function recordWith(string $file): array
    {
        $logger = new RecordingLogger();
        $router = new Router();
        $router->setLogger($logger);
        $router->useRouteCache($file);
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        return $logger->records;
    }

    /**
     * A logger that always throws, as Monolog does when a handler cannot write
     */
    private function throwingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /**
             * @param mixed $level
             * @param array<mixed> $context
             *
             * @throws RuntimeException Always: the log stream cannot be written
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('logger down');
            }
        };
    }

    /**
     * The route cache calls opcache_invalidate() only when the OPcache extension defines it, so the stand-in of
     * tests/opcache-stub.php is never reached without the extension
     */
    private function skipWithoutOpcache(): void
    {
        if (!function_exists('opcache_invalidate')) {
            $this->markTestSkipped('the OPcache extension is not loaded');
        }
    }

    /**
     * File modes do not stop root
     */
    private function skipAsRoot(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores file modes');
        }
    }

    /**
     * Sends error_log() to a file in the test directory, read by logLines()
     *
     * Call it in the test body: PHPUnit captures error_log() after setUp(), and restores the setting after the
     * test.
     */
    private function logToFile(): void
    {
        ini_set('error_log', $this->dir . '/error.log');
    }

    /**
     * The lines error_log() wrote since logToFile()
     *
     * @return list<string>
     */
    private function logLines(): array
    {
        $log = $this->dir . '/error.log';

        return is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /**
     * Runs $test under an error handler that turns every PHP error into an ErrorException, even under "@", as
     * some apps do
     *
     * @param Closure(): void $test
     */
    private function underThrowingErrorHandler(Closure $test): void
    {
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        try {
            $test();
        } finally {
            restore_error_handler();
        }
    }
}
