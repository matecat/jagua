<?php

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Support\Differential;

use JsonException;
use Matecat\Jagua\Tests\Support\MateCatRouteTable;

/**
 * Route tables and URIs for the differential tests of the route index.
 *
 * A table is a list of [namespace, path] in registration order. Three kinds:
 * - "features": one or more routes for every piece of the route syntax, hand-written;
 * - "matecat": the MateCat route table from the fixture;
 * - "fuzz-N": tables generated from the route grammar with a fixed seed.
 *
 * The URIs of a table are, for each route, sample URIs that match it (every optional part
 * present or absent, each param filled with values of several shapes), then mutations of those
 * samples that should or might not match (a segment added or removed, a trailing or double
 * slash, an encoded slash, upper case), then a few fixed URIs. Everything is deterministic: the
 * same seed gives the same corpus.
 */
final class RouteCorpus
{
    /** Same grammar as RouteRegexCompiler::ROUTE_COMPILE_REGEX, with named groups. */
    private const string TOKEN = '`(?<pre>\\\\?(?:/|\.|))\[(?<type>[^:\]]*)(?::(?<name>[^:\]]*))?](?<opt>\?|)`';

    /** Values tried for each param type. The first one always matches the type. */
    private const array VALUES = [
        'i' => ['42', '0', 'abc', '4x'],
        'a' => ['abc42', 'ABC', 'a-b', ''],
        'h' => ['ff', 'DEADbeef', 'fg'],
        's' => ['a-b_c', 'abc', 'a.b'],
        '' => ['xyz', 'a.b', 'a-b', '%2F', 'x y'],
        '*' => ['x/y', 'x', 'a/b/c'],
        '**' => ['x/y', 'x', 'a/b/c'],
    ];

    /**
     * Every piece of the route syntax, plus the shapes that make prefix routing fragile.
     *
     * @return list<array{string, string}>
     */
    public static function featureTable(): array
    {
        return [
            ['', '*'],
            ['', '/'],
            ['', '/users'],
            ['', '/users/'],
            ['', '/users/?'],
            ['', '/users/new'],
            ['', '/users/[i:id]'],
            ['', '/users/[a:slug]'],
            ['', '/users/[h:hex]'],
            ['', '/users/[s:handle]'],
            ['', '/users/[:name]'],
            ['', '/users/[:name]/edit'],
            ['', '/users/[i:id]?'],
            ['', '/users/[i]'],
            ['', '/users/[i:id]/posts/[i:post]?'],
            ['', '/files/[*:path]'],
            ['', '/files/[*:path]/raw'],
            ['', '/blobs/[**:path]'],
            ['', '/feed/[:format]?'],
            ['', '/feed.[:format]'],
            ['', '/feeds.[:format]?'],
            ['', '/odd[/:sep]?'],
            ['', '/v[i:n]/x'],
            ['', '/y/[\d{4}:year]'],
            ['', '/translate/[:p]/[:lang]/[i:jid]-?[i:split]?-[:password]'],
            ['', '/analyze/[:name]/[i:pid]-[:password]'],
            ['', '/api/[:version]/status'],
            ['', '/api/v2/jobs'],
            ['', '/api/[*:rest]'],
            ['', '/check/'],
            ['', '/check'],
            ['', '/a/b/c/[i:id]'],
            ['', '/a/[:x]/c/d'],
            ['', '/[:lang]/about'],
            // An optional part in the middle of the path.
            ['', '/mid/[i:x]?/[i:y]'],
            ['', '/mid/[:a]?/end'],
            // Text after an optional "/" joins the segment before when the "/" is absent:
            // "/glue/[i:x]?-y" matches "/glue-y", "/ab/?cd" matches "/abcd".
            ['', '/glue/[i:x]?-y'],
            ['', '/ab/?cd'],
            // A run that holds a "?" is not escaped: its "." matches any char, "/" included.
            ['', '/q.v/x-?'],
            ['', '@^/regex/(?<id>[0-9]+)$'],
            ['', '@/contains'],
            ['', '!/login'],
            ['', '!@^/admin'],
            ['/ns', ''],
            ['/ns', '/x'],
            ['/ns', '/[i:id]'],
            ['/ns', '*'],
            ['/ns', '!/admin'],
            ['/ns/[:v]', '/item/[i:id]'],
            ['/ns/[:v]', '*'],
            ['/slash/', '*'],
            // UTF-8 segments: the filter compares bytes.
            ['', '/città'],
            ['', '/città/[:name]'],
            ['', '/日本/[i:id]?'],
            ['', '/[:l]/東京'],
            ['', '/café.[:fmt]?'],
            ['/ñ', '/x'],
        ];
    }

    /**
     * @return list<array{string, string}>
     *
     * @throws JsonException
     */
    public static function mateCatTable(): array
    {
        $table = [];
        foreach (MateCatRouteTable::routes() as $route) {
            $table[] = [$route['namespace'], $route['path']];
        }

        return $table;
    }

    /**
     * Routes where a segment is not a whole step of the path, or a special char acts across
     * segments. A filter that walks the path one segment at a time must keep them. All compile.
     *
     * @return list<array{string, string}>
     */
    public static function fragileTable(): array
    {
        $paths = [
            '/a/x/b|c?', '/a/*b?', '/a/+b?', '/a/{2}b?', '/a//?b', '/a/?/?b', '/x/a/?/?b', '/[:x]/?y',
            '/a/b/[:x]?-c', '/a.b/c?', '/a/.b?', '/(a/b)?/c', '/a(/b)?', '/a/[*:r]', '/a/[**:r]',
            'users/[i:id]', '[*:r]', '.b?', '[i:n]/a', '/a/b$/c?', '/a/[i:x]/[i:y]', '/[i:id]?[*:r]',
            '/a.b', '/a+b', '/a|b', '/a/b', '/a/[i:n]', '/a/[:n]/c', '/[:l]/a/[h:n]', '', '/',
            '/a/[i:x]?', '/a/[i:x]?/c', '/a/b/?', '/a/b?', '/a/[:x].[:y]?', '/a/[i:x]-?[i:y]?-[:z]',
            '/ab/?cd', '/a/b/c/d/e/f/g/h/i/j/k/l/m/n', '/a/b/c/d/e/f/g/h/i/j/k/l/m/[i:n]',
            '/a/b/c/d/e/f/g/h/i/j/k/l/[*:r]', '/a/[\d{2}:y]', '/a/{0}b?', '/a/{0,1}b?', '/a/[a/b:n]?',
            '/a/[.+/.+:n]?',
        ];

        return array_map(static fn(string $path): array => ['', $path], $paths);
    }

    /**
     * The URIs for fragileTable(): a few fixed ones, then every path of one to three words.
     *
     * @return list<string>
     */
    public static function fragileUris(): array
    {
        $words = [
            'a', 'b', 'c', 'ab', 'bc', 'abc', 'abcd', 'cd', 'x', 'y', '', 'a.b', 'aXb', '7', 'zzz', 'a|b',
            'a+b', 'aa', '-c', 'b-c', 'users', '7-8-z', '7--z', 'x.y', '42',
        ];
        $uris = [
            '', 'a', 'users/7', '/a/b/c/d/e/f/g/h/i/j/k/l/m/n', '/a/b/c/d/e/f/g/h/i/j/k/l/m/7',
            '/a/b/c/d/e/f/g/h/i/j/k/l/m/n/o', '/a/b/c/d/e/f/g/h/i/j/k/l/zz/top', '/a/b/c/d/e/f/g/h/i/j/k/l',
            '/a/b/c/d/e/f/g/h/i/j/k/l/m',
        ];
        foreach ($words as $w1) {
            $uris[] = "/$w1";
            $uris[] = $w1;
            foreach ($words as $w2) {
                $uris[] = "/$w1/$w2";
                foreach ($words as $w3) {
                    $uris[] = "/$w1/$w2/$w3";
                }
            }
        }

        return $uris;
    }

    /**
     * A table generated from the route grammar. Literals come from a small vocabulary, so routes
     * share prefixes and overlap, which is where an index can go wrong.
     *
     * @return list<array{string, string}>
     */
    public static function fuzzTable(int $seed, int $size = 40): array
    {
        mt_srand($seed);
        $literals = ['a', 'b', 'c', 'users', 'api', 'v1'];
        $namespaces = ['/api', '/api/[:v]', '/a/b'];
        $table = [];
        $seen = [];
        while (count($table) < $size) {
            $namespace = mt_rand(1, 5) === 1 ? $namespaces[mt_rand(0, count($namespaces) - 1)] : '';
            $kind = mt_rand(1, 40);
            if ($kind === 1) {
                $path = '*';
            } elseif ($kind === 2) {
                $path = '!/' . $literals[mt_rand(0, count($literals) - 1)];
            } else {
                $path = self::fuzzPath($literals);
            }
            $key = $namespace . ' ' . $path;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $table[] = [$namespace, $path];
        }

        return $table;
    }

    /**
     * Sample URIs, their mutations and a few fixed URIs for a table. Sorted, without duplicates.
     *
     * @param list<array{string, string}> $table
     *
     * @return list<string>
     */
    public static function uris(array $table, int $seed): array
    {
        mt_srand($seed);
        $uris = ['/' => true, '' => true, '//' => true, '/nope' => true, '/users/' => true, '/a/b/c/d/e/f' => true];
        foreach ($table as [$namespace, $path]) {
            if ($path === '*' && $namespace === '') {
                continue;
            }
            $full = ltrim($path, '!');
            if (str_starts_with($full, '@')) {
                continue;
            }
            foreach (self::samples($namespace . $full) as $sample) {
                $uris[$sample] = true;
                foreach (self::mutations($sample) as $mutation) {
                    $uris[$mutation] = true;
                }
            }
        }
        $uris = array_map('strval', array_keys($uris));
        sort($uris);

        return $uris;
    }

    /**
     * URIs built from a route path: all optional parts present, all absent, and a few random
     * mixes; every param filled with each of its values in turn.
     *
     * @return list<string>
     */
    public static function samples(string $path): array
    {
        $pieces = self::tokenize($path);
        $out = [];
        $variants = [['present' => true, 'value' => 0], ['present' => false, 'value' => 0]];
        for ($i = 0; $i < 4; $i++) {
            $variants[] = ['present' => null, 'value' => null];
        }
        // One variant per extra value of each type, so every value shape is tried at least once.
        for ($v = 1; $v < 5; $v++) {
            $variants[] = ['present' => true, 'value' => $v];
        }
        foreach ($variants as $variant) {
            $uri = '';
            foreach ($pieces as $piece) {
                if (is_string($piece)) {
                    $uri .= self::literal($piece, $variant['present']);
                    continue;
                }
                $present = !$piece['opt'] || ($variant['present'] ?? (mt_rand(0, 1) === 1));
                if (!$present) {
                    continue;
                }
                // A custom type is a regex: its own text (a literal like "/" or "-") is a
                // candidate, next to a few common shapes.
                $values = self::VALUES[$piece['type']]
                    ?? [str_replace('\\', '', $piece['type']), '2024', 'q', 'abcd'];
                $index = $variant['value'] ?? mt_rand(0, count($values) - 1);
                $uri .= str_replace('\\', '', $piece['pre']) . $values[$index % count($values)];
            }
            $out[$uri] = true;
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * @return list<string>
     */
    private static function mutations(string $uri): array
    {
        $segments = explode('/', $uri);
        $out = [
            $uri . '/',
            $uri . '/extra',
            $uri . '//',
            strtoupper($uri),
            str_replace('/', '//', $uri),
            $uri . '%2Fx',
            // A trailing newline: "$" in a route must not match before it.
            $uri . "\n",
        ];
        if (count($segments) > 2) {
            $out[] = implode('/', array_slice($segments, 0, -1));
            $copy = $segments;
            $copy[mt_rand(1, count($copy) - 1)] = 'zz';
            $out[] = implode('/', $copy);
        }

        return $out;
    }

    /**
     * Splits a path into literal strings and tokens.
     *
     * @return list<string|array{pre: string, type: string, name: string, opt: bool}>
     */
    private static function tokenize(string $path): array
    {
        $pieces = [];
        $offset = 0;
        preg_match_all(self::TOKEN, $path, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            [$text, $start] = $match[0];
            if ($start > $offset) {
                $pieces[] = substr($path, $offset, $start - $offset);
            }
            $pieces[] = [
                'pre' => $match['pre'][0],
                'type' => $match['type'][0],
                'name' => $match['name'][0],
                'opt' => $match['opt'][0] === '?',
            ];
            $offset = $start + strlen($text);
        }
        if ($offset < strlen($path)) {
            $pieces[] = substr($path, $offset);
        }

        return $pieces;
    }

    /**
     * A literal part of a path: each "?" makes the char before it optional.
     */
    private static function literal(string $literal, ?bool $present): string
    {
        $out = '';
        $length = strlen($literal);
        for ($i = 0; $i < $length; $i++) {
            $char = $literal[$i];
            if ($char === '?') {
                continue;
            }
            $optional = ($literal[$i + 1] ?? '') === '?';
            if ($optional && !($present ?? (mt_rand(0, 1) === 1))) {
                continue;
            }
            $out .= $char;
        }

        return $out;
    }

    /**
     * @param list<string> $literals
     */
    private static function fuzzPath(array $literals): string
    {
        $depth = mt_rand(1, 4);
        $segments = [];
        $names = 0;
        for ($i = 0; $i < $depth; $i++) {
            $last = $i === $depth - 1;
            $name = 'p' . $names;
            $roll = mt_rand(1, 20);
            if ($roll <= 9) {
                $segments[] = '/' . $literals[mt_rand(0, count($literals) - 1)];
                continue;
            }
            $names++;
            $segments[] = match (true) {
                $roll <= 12 => "/[:$name]",
                $roll === 13 => "/[i:$name]",
                $roll === 14 => "/[a:$name]",
                $roll === 15 => "/[i:$name]-[:{$name}b]",
                $roll === 16 => "/v[i:$name]",
                $roll === 17 => $last ? "/[:$name]?" : "/[h:$name]",
                $roll === 18 => $last ? "/[*:$name]" : "/[s:$name]",
                $roll === 19 => $last ? ".[:$name]?" : "/[:$name]",
                default => $last ? '/?' : '/' . $literals[mt_rand(0, count($literals) - 1)],
            };
        }

        return implode('', $segments);
    }
}
