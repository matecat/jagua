<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Routes;

/**
 * The routes that match one request, as Router::match() finds them
 *
 * Router::dispatch() runs every route in $middleware first, then the first route of $routes that has
 * params; skipThis() hands over to the next one. inRunOrder() gives that order. A consumer that runs
 * the routes itself follows the same rule.
 *
 * Example: with "*" (ordinal 0), "GET /users/[i:id]" (1) and "POST /users/[i:id]" (2), a request
 * "GET /users/7" gives $middleware [0 => "*"], $routes [1 => GET route, 2 => POST route] and
 * $params [0 => [], 1 => ["id" => "7", ...]]. The POST route has no params: it matches the path
 * only, so it can feed the Allow header of a 405 answer.
 *
 * YAGNI ignored: needed by the PSR-7/15/17 package because its PSR-15 request handler must find the
 * route of a ServerRequestInterface without Router::dispatch(), which runs Jagua's own Request and
 * Response.
 *
 * @internal Used by matecat/jagua-psr-http; not part of the API for Jagua applications. It stays backward
 *           compatible within a major version: matecat/jagua-psr-http requires matecat/jagua ^4.0.
 */
final readonly class MatchResult
{
    /**
     * @param array<int, Route>                          $middleware The middleware ("*" or negated) whose path and
     *                                                               method match, keyed by registration ordinal, in
     *                                                               registration order
     * @param array<int, Route>                          $routes     The other routes whose path matches, whatever
     *                                                               the method, keyed by registration ordinal, in
     *                                                               registration order
     * @param array<int, array<int|string, string|null>> $params     The params the path regex captured, keyed by
     *                                                               registration ordinal, for every route whose
     *                                                               path and method both match. An optional
     *                                                               param absent from the URI is null
     */
    public function __construct(
        public array $middleware,
        public array $routes,
        public array $params,
    ) {
    }

    /**
     * The routes in the order Router::dispatch() tries them: the middleware, then the other routes
     *
     * @return array<int, Route> keyed by registration ordinal
     */
    public function inRunOrder(): array
    {
        // Both lists are keyed by registration ordinal, so the keys never collide: "+" keeps every route.
        return $this->middleware === [] ? $this->routes : $this->middleware + $this->routes;
    }
}
