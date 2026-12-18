<?php

/**
 * Shared setup for the benchmark scripts in tools/bench/. See tools/bench/README.md.
 *
 * Environment:
 * - ROUTER_BENCH_DIR: a checkout of https://github.com/follestad/php-router-benchmark with its
 *   vendor/ installed. Needed for the suite data and for the competitor routers.
 *
 * Run every script with Xdebug off: php -d xdebug.mode=off tools/bench/<script>.php
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// xdebug_info('mode') lists the active modes; it is empty when Xdebug is off. ini_get() is not
// reliable here: it gives "" for -d xdebug.mode=off, and ignores the XDEBUG_MODE variable.
if (function_exists('xdebug_info') && xdebug_info('mode') !== []) {
    fwrite(STDERR, "Warning: Xdebug is on, timings are not meaningful. Use php -d xdebug.mode=off.\n");
}

/**
 * The php-router-benchmark checkout, or exit with a hint.
 */
function benchDataDir(): string
{
    $dir = getenv('ROUTER_BENCH_DIR');
    if ($dir === false || !is_dir($dir . '/src/TestData')) {
        fwrite(STDERR, "Set ROUTER_BENCH_DIR to a php-router-benchmark checkout (with vendor/ installed).\n");
        exit(1);
    }

    return rtrim($dir, '/');
}

/**
 * Loads a php-router-benchmark suite and builds the Jagua path of each route: every "**"
 * wildcard segment becomes a named param, in order.
 *
 * @param list<string> $paramNames for example ['[:one]', '[:two]']
 *
 * @return list<array{path: string, result: string, register: string}>
 *
 * @throws JsonException
 */
function benchLoadSuite(int $suite, array $paramNames): array
{
    /** @var list<array{wildcard_path: string, path: string, result: string}> $tests */
    $tests = json_decode(
        (string)file_get_contents(benchDataDir() . "/src/TestData/test_$suite.json"),
        true,
        flags: JSON_THROW_ON_ERROR
    );
    $out = [];
    foreach ($tests as $test) {
        $out[] = [
            'path' => $test['path'],
            'result' => $test['result'],
            'register' => benchRoutePath($test['wildcard_path'], $paramNames),
        ];
    }

    return $out;
}

/**
 * Replaces each "**" segment of a wildcard path with the next param name.
 *
 * @param list<string> $paramNames
 */
function benchRoutePath(string $wildcardPath, array $paramNames): string
{
    $segments = explode('/', trim($wildcardPath, '/'));
    $next = 0;
    foreach ($segments as $i => $segment) {
        if ($segment === '**') {
            $segments[$i] = $paramNames[$next++];
        }
    }

    return '/' . implode('/', $segments);
}

/**
 * The median of a list of numbers.
 *
 * @param list<float> $values
 */
function benchMedian(array $values): float
{
    sort($values);

    return $values[intdiv(count($values), 2)];
}
