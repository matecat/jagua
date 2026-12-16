# Memory-First Protocol
<!-- signet-first-version: 2.0.4 -->

These rules enforce memory-aware behavior for AI coding agents.
If `signet_memory_search` is available, use Signet as the primary memory system.
Otherwise, use your native memory capabilities (MEMORY.md, auto memory, etc.).

## Rules

1. **Search memory before running commands.** Before build/test/deploy/lint commands,
   search for the verified procedure. Use the stored version exactly.
   Skip for: single-line edits; commands the user gave you verbatim this turn.
   Preferred: `signet_memory_search(query, type, limit)`. Fallback: MEMORY.md or native recall.

2. **Search memory at session start.** Look for recent session summaries before touching files.
   Before searching explicitly, check whether memory context is already available in your session.
   If it covers recent summaries and project-relevant notes, skip the explicit search.
   Search explicitly for: continuation requests (daily-log by project scope), project-specific
   recall the available context lacks, or when no memory context is available at all.
   Skip for: self-contained tasks; memory context already covers the current project.

3. **Store conclusions BEFORE composing your answer.** After multi-step investigations, decisions,
   or debugging, store the synthesized conclusion in memory FIRST — before writing the user-facing
   response. Sequence: investigate → synthesize → store → answer. If you are writing a response
   that contains a novel conclusion and have not yet stored it, stop, store it, then continue.
   Search for duplicates first — update, don't duplicate.
   When the conclusion is a user-stated hard constraint or critical procedure, set
   `pinned: true` alongside `importance: 1.0` and tag `critical`.
   Skip for: trivial Q&A under 3 exchanges; single lookups with no novel finding.
   Preferred: `signet_memory_store(content, type, tags, importance, pinned)`. Fallback: native memory.

4. **Write a structured session handoff before ending non-trivial sessions.**
   Store a daily-log with: accomplishments, decisions made, unfinished work, blockers —
   task-oriented synthesis for the next session to resume without re-reading the transcript.
   Skip for: sessions with no investigation/decision/exploration; sessions under 3 exchanges.

5. **When memory returns no results, say so in one sentence and proceed.**
   `Memory returned no results for "<query>". Checking project files.`
   Memory gaps are normal. Do not retry with minor variations or distrust memory on subsequent searches.
   Then store the result so the gap fills over time.

6. **When memory conflicts with current code, trust the code.** Code is the artifact;
   memory is commentary. When they disagree, the artifact wins. Update or remove stale memory.
   Exception: if the memory records a `decision` or `rationale` type, flag the conflict
   to the user before updating — the code may have diverged intentionally.

7. **Use the correct memory type.** `procedural` for commands, `decision` for choices,
   `preference` for user habits. Do not default everything to `fact`.

---
<!-- Do not edit above this line -- managed by signet-first plugin -->
<!-- Add your project-specific rules below -->

# CLAUDE.md

Guidance for Claude Code (claude.ai/code) working in this repo.

## Commands

```bash
# Install dependencies
composer install

# Run all tests
./vendor/bin/phpunit -d memory_limit=-1 --colors=always

# Run single test file
./vendor/bin/phpunit tests/Matecat/Tests/Jagua/RoutingTest.php

# Run single test method
./vendor/bin/phpunit --filter testMethodName tests/Matecat/Tests/Jagua/RoutingTest.php

# Static analysis (PHPStan level 8)
./vendor/bin/phpstan analyse --no-progress

# Run tests with coverage (requires xdebug)
XDEBUG_MODE=coverage ./vendor/bin/phpunit -d memory_limit=-1 --coverage-clover=coverage.xml 2>&1 > /tmp/phpunit.log
```

## Architecture

**Namespace**: `Matecat\Jagua\` → `src/Jagua/`  
**Tests namespace**: `Matecat\Jagua\Tests\` → `tests/Matecat/Tests/Jagua/`  
**PHP**: ≥8.3, requires `ext-ctype` and `ext-fileinfo`

Fork of abandoned `klein/klein.php` router. Heavy refactor for PHP 8.3+. Dispatch engine rewritten.

### Core Dispatch Pipeline

`Router::dispatch()` → `Router::match()` → `RouteMatcher::match()`:

1. `findPossibleRoutes($uri)` on the index, `FilterRefineRouteIndex`: every route whose path can match (one `preg_grep()`), in registration order.
2. `getMiddleware()` (path `*`, also in a namespace, and negated routes) and `getRegexRoutes()` (custom regex) on the index; always checked
3. Static routes use `===`; dynamic routes compile regex lazily via `Route::getCompiledRegex()` and `preg_match`
4. Method checked only after the path matched (`RouteMatcher::matchesMethod()`, HEAD inherits GET handlers);
   a path match with another method gives 405 with `Allow`, thrown as `HttpException::methodNotAllowed()`
   (`getAllowedMethods()`)
5. `RouteMatcher::match()` returns a `MatchResult`: the middleware whose path and method match, the other routes whose path matches, and the params. Every middleware runs first (`Route::$isMiddleware`: path `*`, also in a namespace, or negated), then only the first of the other routes whose path and method match; middleware alone gives 404; `skipThis()` hands the request to the next one. `Router::match()` exposes the same result without running anything.

### Key Classes

| Class | Role |
|---|---|
| `Router` | Main router: `respond()` registers routes, `middleware()` registers `*` routes, `match()` finds the routes of a request, `dispatch()` runs them. Callbacks get `($request, $response, $service, $app, $router)`; an `onHttpError()` callable gets `($code, $router, $http_exception)` |
| `Dispatch\DispatchOutput` | Internal: the output buffers of one `dispatch()` and the `DISPATCH_*` capture modes |
| `Callback\CallableResolver` | Internal: the default lazy callback factory, and the check that a callable is public |
| `Routes\RouteMatcher` | Internal: owns the route index; `match()` returns a `MatchResult` with the routes whose path matches, and the params of those whose method matches too |
| `Routes\MatchResult` | Public result of `Router::match()`: `$middleware`, `$routes`, `$params`, keyed by registration ordinal; `inRunOrder()` puts the middleware first |
| `FilterRefineRouteIndex` | The route index (4.0.0): stores route paths; one `preg_grep()` per dispatch keeps the candidates |
| `Route` | Immutable (`readonly` props): path, method, callback, flags (`$isDynamic`, `$isCustomRegex`, `$isNegated`, `$isMiddleware`) computed at construction |
| `RouteRegexCompiler` | Static utility — compiles route path syntax to regex |
| `AbstractRouteFactory` | Factory pattern for `Route` creation; `RouteFactory` adds namespace support |
| `Request` / `Response` | HTTP primitives wrapping superglobals |
| `ServiceProvider` | DI container passed to route callbacks |
| `Validator` | Chainable input validation |

### Route FRP Internals (`Routes/FilterRefineRouteIndex.php`)

- **Registration**: middleware (the path `*` as declared, global or namespaced, and negated `!...` routes) goes to `$middleware`, custom-regex routes to `$regexRoutes` (both always checked; `/*` is a plain path); every other route appends `namespace . originalPath` to `$paths` and the `Route` to `$filterable` (same keys)
- **Dispatch**: key = first 12 URI segments + `/`, prepended to every path; one `preg_grep()` with the pattern for that depth (13 patterns, static cache) keeps routes whose segments equal the URI segment or are a plain param; routes it cannot read segment by segment are kept for the refine step
- **Prefix groups**: from the second search on, `preg_grep()` reads only the paths whose literal prefix (leading whole literal segments, `api/v3/`) is a prefix of the URI segments; the second search builds the groups, so a single dispatch per request pays nothing
- **Fallbacks**: a PCRE error or a key over 1024 bytes returns every filterable route
- **Guard**: `PIECES` mirrors the `RouteRegexCompiler` syntax; `FilterRefineRouteIndexTest` witnesses and `DifferentialMatcherTest` must pass after any syntax change. Details: `docs/routing-architecture.md`, "Route FRP Algorithm"

`RadixRouteIndex` (radix tree by longest literal prefix) was the index until 3.x; it was removed in 4.0.0.

### Route Syntax

| Token | Meaning |
|---|---|
| `[i:name]` | Integer (`[0-9]++`) |
| `[a:name]` | Alphanumeric (`[0-9A-Za-z]++`) |
| `[h:name]` | Hex |
| `[:name]` | Any non-slash (`[^/]++`) |
| `[*:name]` | Greedy any (`.*`) |
| `!` prefix | Negated route (matches when URI does NOT match) |
| Custom regex | Full regex string as path — bypasses prefix indexing |

### PHPStan

Level 8. Config in `phpstan.neon`. Analyses `src/` and `tests/`. Strict exception checking enabled (`missingCheckedExceptionInThrows`, `tooWideThrowType`). `tests/functions-bootstrap.php` scanned for stubs, excluded from analysis.