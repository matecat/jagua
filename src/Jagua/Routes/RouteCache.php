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
use InvalidArgumentException;
use Matecat\Jagua\Callback\CallableResolver;
use Matecat\Jagua\Exceptions\RouteCacheException;
use Matecat\Jagua\Exceptions\RouteCacheStaleException;
use Matecat\Jagua\Log\ErrorLogLogger;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;

/**
 * The route cache file: what Router::useRouteCache() writes on the first match() and loads on the next requests
 *
 * The file is PHP code that returns one array, written with var_export() so that OPcache keeps it in memory.
 * Its keys:
 * - format: [RouteCache::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT]. A file with another format is ignored
 *   and written again, so a Jagua upgrade never reads a file it cannot understand;
 * - count: the number of respond() calls, one entry each;
 * - closures: whether some route has a callback the cache cannot store (a closure, an object), so the app must
 *   run its route file to register it again;
 * - setup: whether the route file called onError(), onHttpError(), afterDispatch() or setLazyCallbackFactory(),
 *   so the app must run its route file to make those calls again;
 * - eager: the ordinals of the stored middleware and custom regex routes, which are built when the file is loaded
 *   because every dispatch tests them;
 * - names: the ordinal of each route name, keyed by name (a numeric name is an int key); with two routes of the
 *   same name, the first one;
 * - duplicate: the first name two routes share, with their ordinals (see firstDuplicateName()), or null;
 * - index: the state of the route index (FilterRefineRouteIndex::exportCache());
 * - entries: one per respond() call, in registration order, with the keys method, path, namespace, source,
 *   name, output, builtName and regex (the ENTRY_* constants). The first five are what respond() got (the path
 *   as given, the namespace of the with() block); source is the callback when the cache can store it, else null
 *   (see sourceOf()). Output and builtName are what the route factory built: the full path of the Route
 *   (namespace . originalPath) and its name. They differ from the inputs only for a custom factory that
 *   changes paths or names. Regex is the compiled regex of the Route, so that a loaded cache does not compile it
 *   again; it is null for a route the cache cannot store, and for a route whose regex does not compile.
 *
 * @internal Router uses it; the file layout may change in any release (FORMAT says when).
 *
 * @phpstan-import-type CacheState from FilterRefineRouteIndex
 * @phpstan-type CacheEntry array{method: string|array<string>|null, path: string, namespace: string,
 *                                source: string|array{string, string}|null, name: string|null, output: string,
 *                                builtName: string|null, regex: string|null}
 */
final class RouteCache implements LoggerAwareInterface
{
    /**
     * The version of the file layout. Raise it on any change to the keys or the entries: a file with
     * another version is ignored and written again.
     */
    public const int FORMAT = 2;

    /**
     * The warning logged when OPcache keeps its copy of the file (opcache.restrict_api keeps the script out)
     */
    private const string STALE_COPY = 'Jagua route cache: OPcache keeps its copy of {file}, so the pool may serve '
        . 'the old routes until PHP-FPM reloads: {reason}';

    /**
     * The keys of an entry: what respond() got (method, path, namespace, source, name), then what the route
     * factory built (output: the full path of the Route; builtName: its name). record() writes them and
     * Router reads them, both through these constants. regex is the compiled regex of the Route, which close()
     * adds before it writes the file.
     */
    public const string ENTRY_METHOD = 'method';
    public const string ENTRY_PATH = 'path';
    public const string ENTRY_NAMESPACE = 'namespace';
    public const string ENTRY_SOURCE = 'source';
    public const string ENTRY_NAME = 'name';
    public const string ENTRY_OUTPUT = 'output';
    public const string ENTRY_BUILT_NAME = 'builtName';
    public const string ENTRY_REGEX = 'regex';

    /**
     * The value of the "format" key: the file layout and the route index state it holds
     */
    private const array FILE_FORMAT = [self::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT];

    /**
     * The top-level keys a cache file must have, besides "format", which load() compares by value, each with the
     * types its value may have, as get_debug_type() names them
     */
    private const array KEYS = [
        'count' => ['int' => true],
        'closures' => ['bool' => true],
        'setup' => ['bool' => true],
        'eager' => ['array' => true],
        'names' => ['array' => true],
        'duplicate' => ['array' => true, 'null' => true],
        'index' => ['array' => true],
        'entries' => ['array' => true],
    ];

    /**
     * One entry per recorded respond() call, keyed by the ordinal of its route
     *
     * @var array<int, CacheEntry>
     */
    private array $entries = [];

    /**
     * Whether some recorded route has a callback the cache cannot store
     */
    private bool $closures = false;

    /**
     * Whether a setup call (onError() and the like) was made while recording
     */
    private bool $setup = false;

    /**
     * The ordinals of the stored middleware and custom regex routes
     *
     * @var list<int>
     */
    private array $eager = [];

    /**
     * The ordinal of each route name; with two routes of the same name, the first one. PHP stores a numeric
     * name as an int key, which a lookup by the string still finds.
     *
     * @var array<array-key, int>
     */
    private array $names = [];

    /**
     * The state of the route index the loaded file holds; an empty index until load()
     *
     * @var CacheState
     */
    private array $indexState = ['paths' => [], 'byPrefix' => [], 'next' => 0];

    /**
     * The first name two routes share, with their ordinals: see firstDuplicateName()
     *
     * @var array{0: string, 1: int, 2: int}|null
     */
    private ?array $duplicateName = null;

    /**
     * Where the record is: see RouteCachePhase
     */
    private RouteCachePhase $phase = RouteCachePhase::Recording;

    /**
     * The number of respond() calls that replayCall() has checked against the loaded file
     */
    private int $calls = 0;

    /**
     * @param string $file The absolute path of the cache file: "/..." or, on Windows, "C:\..." or "C:/..."
     * @param LoggerInterface|null $logger The logger for the write warnings and the removal notice (see
     *                                     setLogger()); null for an ErrorLogLogger, made on the first line
     *
     * @throws InvalidArgumentException When the path is not absolute or holds a NUL byte
     */
    public function __construct(private readonly string $file, private ?LoggerInterface $logger = null)
    {
        self::assertPath($file);
    }

    /**
     * Gives the cache the logger for the write warnings and the removal notice: Router::setLogger() passes its
     * logger on, so a logger set after useRouteCache() gets the next line
     *
     * @param LoggerInterface $logger The logger of the app
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Reads the cache file. Returns false when there is none the Router can use: the file is missing or not
     * readable, it throws or prints output, it does not return an array, or the array has another format, lacks
     * a top-level key or holds a top-level value of the wrong type. An existing file that is not used is logged
     * as a notice with the reason. The entries are not checked one by one: loading must stay cheap.
     *
     * The file is included with no is_file() check first, to save a stat on every request. is_file() runs only
     * when the file cannot be used, so that a missing file is not logged. With opcache.validate_timestamps=0
     * OPcache keeps serving a deleted file: Route cache in the README says how to drop the cache.
     *
     * The file is included from a static closure, so it cannot see this object, under silently() and inside an
     * output buffer: the PHP error of a file that is missing or cannot be read does not reach the app, and the
     * include returns false; the text of a file that lacks "<?php" is not printed.
     *
     * A loaded cache records nothing and writes nothing: see RouteCachePhase::Loaded.
     *
     * @return bool Whether the file was loaded
     */
    public function load(): bool
    {
        $reason = $this->read();
        if ($reason !== null) {
            // A missing file is the normal state before the first request: only an existing file is worth a line
            if (is_file($this->file)) {
                $this->log(LogLevel::NOTICE, 'Jagua route cache: {file} ignored: {reason}', ['reason' => $reason]);
            }

            return false;
        }

        return true;
    }

    /**
     * Includes the cache file and takes its values: see load()
     *
     * @return string|null Why the file cannot be used, or null when it was loaded
     */
    private function read(): ?string
    {
        $file = $this->file;
        // The try always sets both, as the catch returns; set here for the IDE, which cannot see past the finally
        $data = $error = null;
        ob_start();
        try {
            // A plain "include": include_once would return true on a second load()
            [$data, $error] = self::silently(static fn(): mixed => include $file); // NOSONAR php:S2003
        } catch (Throwable $e) {
            // A ParseError, or what the file throws
            return self::describe($e);
        } finally {
            $output = ob_get_clean();
        }
        if ($output !== '') {
            return 'it prints output';
        }
        if (!is_array($data)) {
            return $error ?? 'it does not return an array';
        }
        if (($data['format'] ?? null) !== self::FILE_FORMAT) {
            return 'it has another format';
        }
        foreach (self::KEYS as $key => $types) {
            if (!array_key_exists($key, $data)) {
                return 'it lacks the key "' . $key . '"';
            }
            $type = get_debug_type($data[$key]);
            if (!isset($types[$type])) {
                return 'the key "' . $key . '" holds ' . $type;
            }
        }
        /** @var array{closures: bool, setup: bool, eager: list<int>, names: array<array-key, int>,
         *            duplicate: array{0: string, 1: int, 2: int}|null, index: CacheState,
         *            entries: array<int, CacheEntry>} $data */
        $this->closures = $data['closures'];
        $this->setup = $data['setup'];
        $this->eager = $data['eager'];
        $this->names = $data['names'];
        $this->duplicateName = $data['duplicate'];
        $this->indexState = $data['index'];
        $this->entries = $data['entries'];
        $this->phase = RouteCachePhase::Loaded;

        return null;
    }

    /**
     * Whether the app must run its route file although the cache was loaded: some route has a callback the
     * cache cannot store, or the route file made a setup call
     */
    public function needsReplay(): bool
    {
        return $this->closures || $this->setup;
    }

    /**
     * Whether the cache file was loaded. When it was, the routes come from the file, and the Router sends each
     * respond() call to replayCall().
     */
    public function isLoaded(): bool
    {
        return $this->phase === RouteCachePhase::Loaded;
    }

    /**
     * Checks the next respond() call against the entry that the loaded file holds at the same position, and
     * returns that position, which is the ordinal of the route
     *
     * The route file runs with a loaded file in two cases: the cache holds a closure route or a setup call, or
     * the app runs the route file although useRouteCache() returned true. Each call must have the same method,
     * path, namespace, callback and name as its entry. When a call differs, either the routes changed after the
     * file was written, or (after useRouteCache() returned true) the app registers a route outside its route
     * file.
     *
     * @param string|array<string>|null $method The method or methods given to respond(), as names
     * @param string $path The path given to respond(), "*" when it was null
     * @param string $namespace The namespace of the with() block around the call, "" outside one
     * @param string|array{string, string}|null $source The callback as sourceOf() gives it
     * @param string|null $name The name given to respond()
     *
     * @return int The ordinal of the route
     * @throws RouteCacheStaleException When the call differs from its entry, or when the file holds no entry at
     *                                  that position
     */
    public function replayCall(
        string|array|null $method,
        string $path,
        string $namespace,
        string|array|null $source,
        ?string $name
    ): int {
        $call = $this->calls++;
        $entry = $this->entries[$call] ?? null;
        if (
            $entry !== null
            && $entry[self::ENTRY_METHOD] === $method
            && $entry[self::ENTRY_PATH] === $path
            && $entry[self::ENTRY_NAMESPACE] === $namespace
            && $entry[self::ENTRY_SOURCE] === $source
            && $entry[self::ENTRY_NAME] === $name
        ) {
            return $call;
        }

        $registered = self::describeRoute($method, $namespace . $path, $source, $name);
        if ($entry === null) {
            throw RouteCacheStaleException::pastTheEnd($call, $registered, $this->file, count($this->entries));
        }
        $cached = self::describeRoute(
            $entry[self::ENTRY_METHOD],
            $entry[self::ENTRY_NAMESPACE] . $entry[self::ENTRY_PATH],
            $entry[self::ENTRY_SOURCE],
            $entry[self::ENTRY_NAME]
        );
        // Without a replay, useRouteCache() returned true, so the app was not expected to run its route file
        throw $this->needsReplay()
            ? RouteCacheStaleException::callMismatch($call, $registered, $this->file, $cached)
            : RouteCacheStaleException::afterWarm($call, $registered, $this->file, $cached);
    }

    /**
     * Checks that a closure route has the path and the name that the loaded file holds. The route factory
     * builds a closure route again on each request, so its output can change.
     *
     * @param int $ordinal The ordinal replayCall() returned for the route
     * @param Route $route The Route the route factory built
     *
     * @throws RouteCacheStaleException When the path or the name differs from the entry
     */
    public function checkBuilt(int $ordinal, Route $route): void
    {
        if ($this->builtMatches($ordinal, $route)) {
            return;
        }

        $entry = $this->entries[$ordinal];
        throw RouteCacheStaleException::callMismatch(
            $ordinal,
            self::describeRoute($route->method, $route->namespace . $route->originalPath, null, $route->getName()),
            $this->file,
            self::describeRoute(
                $entry[self::ENTRY_METHOD],
                $entry[self::ENTRY_OUTPUT],
                null,
                $entry[self::ENTRY_BUILT_NAME]
            )
        );
    }

    /**
     * Whether the route factory built a route with the full path and the name that the entry holds
     *
     * The full path is the namespace followed by the path, as the factory left them on the Route.
     *
     * @param int $ordinal The ordinal of the entry
     * @param Route $route The Route the route factory built for that entry
     */
    public function builtMatches(int $ordinal, Route $route): bool
    {
        $entry = $this->entries[$ordinal];

        return $entry[self::ENTRY_OUTPUT] === $route->namespace . $route->originalPath
            && $entry[self::ENTRY_BUILT_NAME] === $route->getName();
    }

    /**
     * The name of a route as an error message shows it: " (name: user)", or "" when the route has no name
     *
     * @param string|null $name The name of the route
     */
    public static function nameNote(?string $name): string
    {
        return $name === null ? '' : ' (name: ' . $name . ')';
    }

    /**
     * Describes a route the way the stale messages show it, for example
     * "GET /users/[i:id] => UserController::show (name: user)"
     *
     * Several methods are joined with "|". A route with no method shows "*". A callback that the cache cannot
     * store shows "{closure}".
     *
     * @param string|array<string>|null $method The method or methods of the route
     * @param string $path The full path: the namespace followed by the path
     * @param string|array{string, string}|null $source The callback, in the form sourceOf() returns
     * @param string|null $name The name of the route, or null when it has none
     */
    private static function describeRoute(
        string|array|null $method,
        string $path,
        string|array|null $source,
        ?string $name
    ): string {
        return (is_array($method) ? implode('|', $method) : ($method ?? '*')) . ' ' . $path . ' => '
            . (is_array($source) ? implode('::', $source) : ($source ?? '{closure}'))
            . self::nameNote($name);
    }

    /**
     * Whether some route has a callback the cache cannot store (a closure, an object)
     */
    public function hasClosures(): bool
    {
        return $this->closures;
    }

    /**
     * Whether the route file made a setup call (onError() and the like) before the first match()
     */
    public function hasSetup(): bool
    {
        return $this->setup;
    }

    /**
     * The entry of the route at an ordinal: see the class docblock
     *
     * @param int $ordinal The ordinal of the route
     *
     * @return CacheEntry
     * @throws RouteCacheException When the cache has no entry at the ordinal
     */
    public function entry(int $ordinal): array
    {
        return $this->entries[$ordinal]
            ?? throw new RouteCacheException('The route cache has no entry #' . $ordinal);
    }

    /**
     * The ordinals of the stored middleware and custom regex routes, which the Router builds when it loads the
     * cache
     *
     * @return list<int>
     */
    public function eagerOrdinals(): array
    {
        return $this->eager;
    }

    /**
     * The state of the route index the file holds, for FilterRefineRouteIndex::importCache()
     *
     * @return CacheState
     */
    public function indexState(): array
    {
        return $this->indexState;
    }

    /**
     * The ordinal of the route with a name, or null when no route has it; with two routes of the same name,
     * the first one (see firstDuplicateName())
     *
     * @param string $name The name of the route, as the route factory built it
     */
    public function ordinalNamed(string $name): ?int
    {
        return $this->names[$name] ?? null;
    }

    /**
     * The first name two routes share, with the ordinals of the two routes, or null when every name is unique
     *
     * It is the name whose second route comes first, which is the pair RouteCollection::prepareNamed() reports
     * without the cache.
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    public function firstDuplicateName(): ?array
    {
        return $this->duplicateName;
    }

    /**
     * The form of a route callback the cache can store, or null when it cannot store it
     *
     * The cache stores a lazy callback, [SomeClass::class, 'method'] (as a two-item list), and a string: a
     * "SomeClass::method" callable, a function name or a class name. It cannot store a closure, an
     * [$object, 'method'] array or an invokable object: a route with one of those is registered again by the
     * route file on each request.
     *
     * @param mixed $callback The callback as the app gave it to respond(), before Router wraps it in a Closure
     *
     * @return string|array{string, string}|null
     */
    public static function sourceOf(mixed $callback): string|array|null
    {
        return is_string($callback) ? $callback : CallableResolver::lazyParts($callback);
    }

    /**
     * Records one respond() call and the Route it built
     *
     * Only while recording: a route recorded once the first match() wrote the file removes the file, which
     * lacks it.
     *
     * @param int $ordinal The ordinal the route index gave the route
     * @param string|array<string>|null $method The method or methods given to respond(), as names
     * @param string $path The path given to respond(), "*" when it was null
     * @param string $namespace The namespace of the with() block around the call, "" outside one
     * @param string|array{string, string}|null $source The callback as sourceOf() gives it
     * @param string|null $name The name given to respond()
     * @param Route $route The Route the route factory built
     */
    public function record(
        int $ordinal,
        string|array|null $method,
        string $path,
        string $namespace,
        string|array|null $source,
        ?string $name,
        Route $route
    ): void {
        if ($this->phase !== RouteCachePhase::Recording) {
            if ($this->phase === RouteCachePhase::Written) {
                // The file lacks this route: an app that registers routes after the first match() records on
                // every request (correct, uncached) instead of serving a table without the route
                $this->phase = RouteCachePhase::Closed;
                $reason = self::remove($this->file, $this->logger ??= new ErrorLogLogger());
                if ($reason === null) {
                    $this->log(
                        LogLevel::NOTICE,
                        'Jagua route cache: {file} removed: a route was registered after the first match()'
                    );
                } else {
                    $this->log(
                        LogLevel::WARNING,
                        'Jagua route cache: cannot remove {file}, which lacks a route registered after the first '
                        . 'match(): {reason}',
                        ['reason' => $reason]
                    );
                }
            }

            return;
        }
        $builtName = $route->getName();
        $this->entries[$ordinal] = [
            self::ENTRY_METHOD => $method,
            self::ENTRY_PATH => $path,
            self::ENTRY_NAMESPACE => $namespace,
            self::ENTRY_SOURCE => $source,
            self::ENTRY_NAME => $name,
            self::ENTRY_OUTPUT => $route->namespace . $route->originalPath,
            self::ENTRY_BUILT_NAME => $builtName,
            self::ENTRY_REGEX => null,
        ];
        if ($source === null) {
            $this->closures = true;
        } elseif ($route->isMiddleware || $route->isCustomRegex) {
            $this->eager[] = $ordinal;
        }
        if ($builtName === null) {
            return;
        }
        if (!isset($this->names[$builtName])) {
            $this->names[$builtName] = $ordinal;
        } else {
            // In registration order, the first repeat is the pair RouteCollection::prepareNamed() reports
            $this->duplicateName ??= [$builtName, $this->names[$builtName], $ordinal];
        }
    }

    /**
     * Records that the route file made a setup call (onError() and the like), which a skipped route file
     * would not make again
     *
     * Only a call before the first match() counts: a later one runs during or after the dispatch, which a warm
     * start runs too (onError() inside a catch-all route callback, as klein.php showed it).
     */
    public function markSetup(): void
    {
        if ($this->phase === RouteCachePhase::Recording) {
            $this->setup = true;
        }
    }

    /**
     * Records that a route registration (a respond() call or a with() block) threw while recording (the app may
     * have caught it): the table may lack a route, so close() writes nothing
     */
    public function markFailed(): void
    {
        if ($this->phase === RouteCachePhase::Recording) {
            $this->phase = RouteCachePhase::Failed;
        }
    }

    /**
     * Ends the record at the first match(): registration is over, so the route table is complete. It writes the
     * file once; later calls do nothing.
     *
     * After a markFailed() it writes nothing and logs a warning that says why.
     *
     * A loaded file is never written. Instead, when the route file ran (see replayCall()), this method checks
     * that the route file made one respond() call for each route the file holds. A warm start that skipped the
     * route file made no call, so it is not checked. Each later call repeats the check, with the same result,
     * because a respond() call made after the first match() already throws in replayCall().
     *
     * @param FilterRefineRouteIndex $index The route index the routes were recorded in
     *
     * @throws RouteCacheStaleException When a route file ran with a loaded file and made fewer respond() calls
     *                                  than the file holds routes
     */
    public function close(FilterRefineRouteIndex $index): void
    {
        if ($this->phase === RouteCachePhase::Loaded) {
            $this->checkReplayCount();
        } elseif ($this->phase === RouteCachePhase::Recording) {
            $this->phase = RouteCachePhase::Closed;
            $this->storeRegexes($index);
            if ($this->write($index->exportCache())) {
                $this->phase = RouteCachePhase::Written;
            }
        } elseif ($this->phase === RouteCachePhase::Failed) {
            $this->phase = RouteCachePhase::Closed;
            $this->log(
                LogLevel::WARNING,
                'Jagua route cache: {file} not written: a route registration threw while the routes were recorded'
            );
        }
    }

    /**
     * Stores in each entry the compiled regex of its Route, so that a loaded cache does not compile and validate
     * it again on each request
     *
     * A route the cache cannot store keeps no regex: the route file registers it again, which compiles it. A route
     * whose regex does not compile keeps none either: the write must not fail, and the matcher reports the error
     * when it tests the route, as it does without the cache.
     *
     * @param FilterRefineRouteIndex $index The route index the routes were recorded in
     */
    private function storeRegexes(FilterRefineRouteIndex $index): void
    {
        foreach ($this->entries as $ordinal => $entry) {
            if ($entry[self::ENTRY_SOURCE] === null) {
                continue;
            }
            try {
                $this->entries[$ordinal][self::ENTRY_REGEX] = $index->routeAt($ordinal)->getCompiledRegex();
            } catch (RuntimeException) {
                // RoutePathCompilationException, or a compile that failed inside PCRE: the entry keeps no regex
            }
        }
    }

    /**
     * Checks that a route file that ran with the loaded file made one respond() call for each route the file
     * holds
     *
     * @throws RouteCacheStaleException When the route file made another number of respond() calls
     */
    private function checkReplayCount(): void
    {
        $count = count($this->entries);
        if ($this->calls === $count) {
            return;
        }
        // No call means that the route file did not run, which is correct only for a warm start
        if ($this->calls === 0 && !$this->needsReplay()) {
            return;
        }

        throw RouteCacheStaleException::countMismatch($this->calls, $this->file, $count);
    }

    /**
     * Writes the cache file
     *
     * The data goes to a temp file in the same directory, made by tempnam() (an unpredictable name, created
     * exclusively), which is renamed onto the file: a concurrent request never reads a half-written file. Then
     * OPcache drops the old copy of the file it may hold.
     *
     * A write that fails (the directory is missing or not writable, the disk is full) removes the temp file,
     * logs a warning with the path and the reason, and returns false: it never throws and never raises a PHP
     * error, so an app error handler that turns warnings into exceptions does not turn a cache problem into a
     * 500.
     *
     * @param CacheState $indexState The state of the route index: FilterRefineRouteIndex::exportCache()
     *
     * @return bool Whether the file was written
     */
    private function write(array $indexState): bool
    {
        $file = $this->file;
        $code = '<?php return ' . var_export($this->data($indexState), true) . ";\n";
        [$replaced, $error] = self::silently(static fn(): bool|string => self::replaceFile($file, $code));
        if ($replaced !== true) {
            $reason = is_string($replaced) ? $replaced : ($error ?? 'unknown reason');
            $this->log(LogLevel::WARNING, 'Jagua route cache: cannot write {file}: {reason}', ['reason' => $reason]);

            return false;
        }
        self::dropFromOpcache($file, $this->logger ??= new ErrorLogLogger());

        return true;
    }

    /**
     * Replaces a file with the given content through a temp file in its directory and a rename
     *
     * Call it under silently(): each file call may raise a PHP error.
     *
     * @param string $file The file to replace
     * @param string $code The new content
     *
     * @return bool|string True when the file was replaced; else the temp file is removed, and it returns why when
     *                     the directory cannot take the file, or false when a file call failed (its PHP error
     *                     says why)
     */
    private static function replaceFile(string $file, string $code): bool|string
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            return 'the parent path is not a directory';
        }
        $tmp = tempnam($dir, 'jagua');
        if ($tmp === false) {
            return false;
        }
        // tempnam() makes the file in the system temp dir, with a notice, when it cannot make it in $dir: a rename
        // from there would not be atomic
        if (dirname($tmp) !== realpath($dir)) {
            unlink($tmp);

            return 'the directory is not writable';
        }
        $replaced = file_put_contents($tmp, $code) === strlen($code)
            && chmod($tmp, 0644 & ~umask())
            && rename($tmp, $file);
        if (!$replaced) {
            unlink($tmp);
        }

        return $replaced;
    }

    /**
     * Removes a cache file, and drops it from OPcache, with no PHP error
     *
     * @param string $file The cache file: an absolute path, as the constructor takes
     * @param LoggerInterface|null $logger Gets a warning when OPcache keeps its copy; error_log() by default
     *
     * @return bool Whether the file is gone: true for a file that was already missing, even when OPcache keeps
     *              its copy
     * @throws InvalidArgumentException When the path is not absolute or holds a NUL byte
     */
    public static function delete(string $file, ?LoggerInterface $logger = null): bool
    {
        self::assertPath($file);

        return self::remove($file, $logger ?? new ErrorLogLogger()) === null;
    }

    /**
     * Removes a file with no PHP error, and drops it from OPcache
     *
     * The file is gone when unlink() removed it, or when it is missing from a directory this process can search
     * (or from a missing directory). In a directory with no search (x) permission file_exists() is false too,
     * though the file is still there.
     *
     * @param string $file The file
     * @param LoggerInterface $logger Gets a warning when OPcache keeps its copy
     *
     * @return string|null Why the file is still there, or null when it is gone (it was missing too)
     */
    private static function remove(string $file, LoggerInterface $logger): ?string
    {
        $dir = dirname($file);
        [$removed, $error] = self::silently(
            static fn(): bool => unlink($file) || (!file_exists($file) && (is_dir($dir . '/.') || !is_dir($dir)))
        );
        self::dropFromOpcache($file, $logger);

        return $removed ? null : ($error ?? 'unknown reason');
    }

    /**
     * @param string $file A cache file path
     *
     * @throws InvalidArgumentException When the path is not absolute or holds a NUL byte
     */
    private static function assertPath(string $file): void
    {
        if (str_contains($file, "\0") || preg_match('~^(/|[A-Za-z]:[\\\\/])~', $file) !== 1) {
            throw new InvalidArgumentException('The route cache file must be an absolute path with no NUL byte');
        }
    }

    /**
     * Logs a line about the cache file, with the file as {file}
     *
     * An app logger that throws (Monolog rethrows the error of a handler that cannot write, and a read-only disk
     * stops the cache file and the log file together) must not turn a cache problem into an exception: the line
     * goes to error_log() then, with what the logger threw.
     *
     * @param LogLevel::WARNING|LogLevel::NOTICE $level The level
     * @param string $message The line, with {placeholders}
     * @param array<string, string> $context The values of the placeholders besides {file}
     */
    private function log(string $level, string $message, array $context = []): void
    {
        self::logTo($this->logger ??= new ErrorLogLogger(), $this->file, $level, $message, $context);
    }

    /**
     * Logs a line about a cache file to $logger, with the file as {file}: see log()
     *
     * @param LoggerInterface $logger The logger
     * @param string $file The cache file
     * @param LogLevel::WARNING|LogLevel::NOTICE $level The level
     * @param string $message The line, with {placeholders}
     * @param array<string, string> $context The values of the placeholders besides {file}
     */
    private static function logTo(
        LoggerInterface $logger,
        string $file,
        string $level,
        string $message,
        array $context = []
    ): void {
        $context = ['file' => $file] + $context;
        try {
            self::emit($logger, $level, $message, $context);
        } catch (Throwable $e) {
            $context['error'] = self::describe($e);
            self::emit(new ErrorLogLogger(), $level, $message . ' (the app logger threw: {error})', $context);
        }
    }

    /**
     * The class and message of $e, for a log line
     */
    private static function describe(Throwable $e): string
    {
        return get_debug_type($e) . ': ' . $e->getMessage();
    }

    /**
     * Logs through warning() or notice(), which unlike log() declare no Psr\Log\InvalidArgumentException
     *
     * @param LoggerInterface $logger The logger
     * @param LogLevel::WARNING|LogLevel::NOTICE $level The level
     * @param string $message The line
     * @param array<string, string> $context The values of the placeholders
     */
    private static function emit(LoggerInterface $logger, string $level, string $message, array $context): void
    {
        if ($level === LogLevel::WARNING) {
            $logger->warning($message, $context);
        } else {
            $logger->notice($message, $context);
        }
    }

    /**
     * Drops a file from OPcache, so that the next include reads it again from disk
     *
     * OPcache memory belongs to the PHP-FPM pool: from the CLI this drops only the CLI's own copy. When
     * opcache.restrict_api keeps this script out, OPcache keeps its copy and warns: $logger gets the warning, since
     * the pool may serve the old routes until it reloads.
     *
     * @param string $file The cache file
     * @param LoggerInterface $logger Gets a warning when OPcache keeps its copy
     */
    private static function dropFromOpcache(string $file, LoggerInterface $logger): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        [, $error] = self::silently(static fn(): bool => opcache_invalidate($file, true));
        if ($error !== null) {
            self::logTo($logger, $file, LogLevel::WARNING, self::STALE_COPY, ['reason' => $error]);
        }
    }

    /**
     * Calls $call with PHP errors kept from the app: "@" is not enough, because an app error handler that throws
     * is called under "@" too
     *
     * @template T
     *
     * @param Closure(): T $call
     *
     * @return array{T, string|null} What $call returned, and the message of the first PHP error it raised
     */
    private static function silently(Closure $call): array
    {
        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error ??= $message;

            return true;
        });
        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return [$result, $error];
    }

    /**
     * The array the cache file returns: see the class docblock
     *
     * @param CacheState $indexState The state of the route index
     *
     * @return array<string, mixed>
     */
    private function data(array $indexState): array
    {
        return [
            'format' => self::FILE_FORMAT,
            'count' => count($this->entries),
            'closures' => $this->closures,
            'setup' => $this->setup,
            'eager' => $this->eager,
            'names' => $this->names,
            'duplicate' => $this->duplicateName,
            'index' => $indexState,
            'entries' => $this->entries,
        ];
    }
}
