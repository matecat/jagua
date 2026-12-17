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
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\InvalidCallableException;
use Matecat\Jagua\HttpMethod;
use Matecat\Jagua\Router;
use Matecat\Jagua\Routes\FilterRefineRouteIndex;
use Matecat\Jagua\Routes\Route;
use Matecat\Jagua\Routes\RouteCache;
use Matecat\Jagua\Routes\RouteCacheState;
use Matecat\Jagua\Routes\RouteFactory;
use Matecat\Jagua\Tests\Mocks\InvokableController;
use Matecat\Jagua\Tests\Mocks\MockRequestFactory;
use Matecat\Jagua\Tests\Mocks\RecordingLogger;
use Matecat\Jagua\Tests\Mocks\UserController;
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
            ['format', 'count', 'closures', 'setup', 'eager', 'names', 'index', 'entries'],
            array_keys($data)
        );
        $this->assertSame([RouteCache::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT], $data['format']);
        $this->assertSame(2, $data['count']);
        $this->assertTrue($data['closures']);
        $this->assertFalse($data['setup']);
        $this->assertSame([], $data['eager']);
        $this->assertSame([['user', 0]], $data['names']);
        $this->assertSame(
            ['GET', '/users/[i:id]', '', [UserController::class, 'show'], 'user', '/users/[i:id]', 'user'],
            $data['entries'][0]
        );
        $this->assertNull($data['entries'][1][RouteCache::ENTRY_SOURCE]);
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
            ['off', 'record', 'warm', 'replay_closures', 'replay_setup'],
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
        $factory = new class extends RouteFactory {
            public function build(
                callable $callback,
                ?string $path = Route::STAR_PATH,
                string|array|null $method = null,
                ?string $name = null
            ): Route {
                return parent::build($callback, '/v1' . $path, $method, $name === null ? null : 'v1.' . $name);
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
            [['GET', 'POST'], '/a', '/ns', UserController::class . '::list', 'a', '/ns/v1/a', 'v1.a'],
            $data['entries'][0]
        );
        $this->assertSame([null, '*', '', 'strlen', null, '/v1*', null], $data['entries'][1]);
        $this->assertSame([['v1.a', 0]], $data['names']);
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
    public function testNumericNameStaysAString(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show'], name: '123');
        $router->match('/a', 'GET');

        $data = $this->cached();
        $this->assertSame([['123', 0]], $data['names']);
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
            $this->assertNull((new RouteCache($this->file))->load());
            $router = new Router();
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
        $this->assertFalse((new RouteCache($this->file))->load()['setup'] ?? true);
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

        gc_disable();
        try {
            unset($router);
            $this->assertNull($weak->get());
        } finally {
            gc_enable();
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
        ];
    }

    /**
     * useRouteCache() does not load the file yet, so this test passes whatever the file holds; it starts to
     * check the fallback once loading is wired (route cache plan, Task 5)
     *
     * @throws Throwable
     */
    #[DataProvider('corruptCacheFiles')]
    public function testCorruptCacheFileFallsBackToRecordMode(string $content): void
    {
        file_put_contents($this->file, $content);
        $router = new Router();

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->match('/a', 'GET');

        $data = $this->cached();
        $this->assertSame([RouteCache::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT], $data['format']);
    }

    /**
     * Until loading is wired, a valid cache file is recorded again too, never half used
     *
     * @throws Throwable
     */
    public function testValidCacheFileIsRecordedAgainForNow(): void
    {
        $this->record();
        $router = new Router();

        $this->assertFalse($router->useRouteCache($this->file));
        $this->assertSame(RouteCacheState::Record, $router->routeCacheState());
        $router->respond('GET', '/a', [UserController::class, 'show']);
        $router->respond('GET', '/b', [UserController::class, 'show']);
        $router->match('/b', 'GET');

        $this->assertSame(2, $this->cached()['count']);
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

        $this->assertSame($this->cached(), (new RouteCache($this->file))->load());
    }

    /**
     * @throws Throwable
     */
    public function testLoadRejectsAMissingFile(): void
    {
        $this->assertNull((new RouteCache($this->file))->load());
        $this->assertNull((new RouteCache($this->dir))->load());
    }

    /**
     * @throws Throwable
     */
    public function testLoadRejectsAnUnreadableFile(): void
    {
        $this->skipAsRoot();
        file_put_contents($this->file, '<?php return [];');
        chmod($this->file, 0);

        $this->assertNull((new RouteCache($this->file))->load());
    }

    /**
     * @throws Throwable
     */
    #[DataProvider('corruptCacheFiles')]
    public function testLoadRejectsACorruptFile(string $content): void
    {
        file_put_contents($this->file, $content);

        $this->assertNull((new RouteCache($this->file))->load());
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

        $this->assertSame($data, (new RouteCache($this->file))->load());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function topLevelKeys(): array
    {
        $keys = [];
        foreach (['format', 'count', 'closures', 'setup', 'eager', 'names', 'index', 'entries'] as $key) {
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
        file_put_contents($this->file, '<?php return ' . var_export($data, true) . ';');

        $this->assertNull((new RouteCache($this->file))->load());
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
     * Records a cache file with one route
     *
     * @throws Throwable
     */
    private function record(): void
    {
        $router = new Router();
        $router->useRouteCache($this->file);
        $router->respond('GET', '/a', [UserController::class, 'show'], name: 'a');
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
