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

use CompileError;
use InvalidArgumentException;
use Matecat\Jagua\Callback\CallableResolver;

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
 * - names: the route names, as [name, ordinal] pairs (a list, so a numeric name stays a string);
 * - index: the state of the route index (FilterRefineRouteIndex::exportCache());
 * - entries: one per respond() call, in registration order: [method, path, namespace, source, name, output,
 *   builtName], at the indexes the ENTRY_* constants name. The first five are what respond() got (the path
 *   as given, the namespace of the with() block); source is the callback when the cache can store it, else
 *   null (see sourceOf()). The last two are what the route factory built: the full path of the Route
 *   (namespace . originalPath) and its name. They differ from the inputs only for a custom factory that
 *   changes paths or names.
 *
 * @internal Router uses it; the file layout may change in any release (FORMAT says when).
 *
 * @phpstan-import-type CacheState from FilterRefineRouteIndex
 */
final class RouteCache
{
    /**
     * The version of the file layout. Raise it on any change to the keys or the entries: a file with
     * another version is ignored and written again.
     */
    public const int FORMAT = 1;

    /**
     * The indexes of an entry: what respond() got (method, path, namespace, source, name), then what the route
     * factory built (output: the full path of the Route; builtName: its name)
     */
    public const int ENTRY_METHOD = 0;
    public const int ENTRY_PATH = 1;
    public const int ENTRY_NAMESPACE = 2;
    public const int ENTRY_SOURCE = 3;
    public const int ENTRY_NAME = 4;
    public const int ENTRY_OUTPUT = 5;
    public const int ENTRY_BUILT_NAME = 6;

    /**
     * The value of the "format" key: the file layout and the route index state it holds
     */
    private const array FILE_FORMAT = [self::FORMAT, FilterRefineRouteIndex::CACHE_FORMAT];

    /**
     * The top-level keys a cache file must have, besides "format", which load() compares by value
     */
    private const array KEYS = ['count', 'closures', 'setup', 'eager', 'names', 'index', 'entries'];

    /**
     * One entry per recorded respond() call, keyed by the ordinal of its route
     *
     * @var array<int, array{0: string|array<string>|null, 1: string, 2: string, 3: string|array{string, string}|null,
     *                        4: string|null, 5: string, 6: string|null}>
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
     * The route names, as [name, ordinal] pairs
     *
     * @var list<array{0: string, 1: int}>
     */
    private array $names = [];

    /**
     * @param string $file The absolute path of the cache file: "/..." or, on Windows, "C:\..." or "C:/..."
     *
     * @throws InvalidArgumentException When the path is not absolute or holds a NUL byte
     */
    public function __construct(private readonly string $file)
    {
        if (str_contains($file, "\0") || preg_match('~^(/|[A-Za-z]:[\\\\/])~', $file) !== 1) {
            throw new InvalidArgumentException('The route cache file must be an absolute path with no NUL byte');
        }
    }

    /**
     * Reads the cache file. Returns null when there is none the Router can use: the file is missing or not
     * readable, it does not parse, it does not return an array, or the array has another format or lacks a
     * top-level key. The entries are not checked one by one: loading must stay cheap.
     *
     * is_file() runs before the include on purpose: with opcache.validate_timestamps=0, an include of a deleted
     * file still returns the script OPcache keeps, and the check is what makes "delete the cache file" work.
     * The file is included from a static closure, so it cannot see this object.
     *
     * @return array<mixed>|null
     */
    public function load(): ?array
    {
        if (!is_file($this->file) || !is_readable($this->file)) {
            return null;
        }
        try {
            // A plain "include": include_once would return true on a second load()
            $data = (static fn(string $file): mixed => include $file)($this->file); // NOSONAR php:S2003
        } catch (CompileError) {
            // ParseError is a CompileError
            return null;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FILE_FORMAT) {
            return null;
        }
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                return null;
            }
        }

        return $data;
    }

    /**
     * The form of a route callback the cache can store, or null when it cannot store it
     *
     * The cache stores a lazy callback, [SomeClass::class, 'method'] (as a two-item list), and a string: a
     * "SomeClass::method" callable or a function name. It cannot store a closure, an [$object, 'method'] array
     * or an invokable object: a route with one of those is registered again by the route file on each request.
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
        $builtName = $route->getName();
        $this->entries[$ordinal] = [
            self::ENTRY_METHOD => $method,
            self::ENTRY_PATH => $path,
            self::ENTRY_NAMESPACE => $namespace,
            self::ENTRY_SOURCE => $source,
            self::ENTRY_NAME => $name,
            self::ENTRY_OUTPUT => $route->namespace . $route->originalPath,
            self::ENTRY_BUILT_NAME => $builtName,
        ];
        if ($source === null) {
            $this->closures = true;
        } elseif ($route->isMiddleware || $route->isCustomRegex) {
            $this->eager[] = $ordinal;
        }
        if ($builtName !== null) {
            $this->names[] = [$builtName, $ordinal];
        }
    }

    /**
     * Records that the route file made a setup call (onError() and the like), which a skipped route file
     * would not make again
     */
    public function markSetup(): void
    {
        $this->setup = true;
    }

    /**
     * Writes the cache file
     *
     * @param CacheState $indexState The state of the route index: FilterRefineRouteIndex::exportCache()
     *
     * @return bool Whether the file was written
     */
    public function write(array $indexState): bool
    {
        $data = [
            'format' => self::FILE_FORMAT,
            'count' => count($this->entries),
            'closures' => $this->closures,
            'setup' => $this->setup,
            'eager' => $this->eager,
            'names' => $this->names,
            'index' => $indexState,
            'entries' => $this->entries,
        ];

        return file_put_contents($this->file, '<?php return ' . var_export($data, true) . ";\n") !== false;
    }
}
