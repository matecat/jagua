<?php

declare(strict_types=1);

namespace Matecat\Tests\Klein;

use Klein\Request;
use Throwable;

/**
 * The route index (FilterRefineRouteIndex): every route whose path and method match runs, in
 * registration order, as in upstream klein. A route with a longer literal prefix does not hide
 * the others.
 */
class MultiMatchDispatchTest extends AbstractKleinTestCase
{
    /**
     * @throws Throwable
     */
    public function testAStaticRouteNoLongerHidesAParamRoute(): void
    {
        $this->klein_app->respond('GET', '/users/[:name]', function (): void {
            echo 'profile';
        });
        $this->klein_app->respond('GET', '/users/new', function (): void {
            echo 'new-form';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('profilenew-form', 200, '/users/new');
        $this->assertDispatch('profile', 200, '/users/alice');
    }

    /**
     * A route with another method no longer turns a match of a param route into a 405. Where no
     * route accepts the method, Allow lists the methods of every route whose path matches.
     *
     * @throws Throwable
     */
    public function testAPathMatchWithAnotherMethodNoLongerHidesAParamRoute(): void
    {
        $this->klein_app->respond('GET', '/user/[:key]', function (Request $request): void {
            echo 'uid:' . $request->param('key');
        });
        $this->klein_app->respond('PUT', '/user/metadata', function (): void {
            echo 'metadata-saved';
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('uid:metadata', 200, '/user/metadata');
        $this->assertDispatch('metadata-saved', 200, '/user/metadata', 'PUT');
        $this->assertDispatch('405', 405, '/user/metadata', 'POST');
        $this->assertSame('GET, PUT', $this->klein_app->response()->headers()->get('Allow'));
        $this->assertDispatch('', 200, '/user/metadata', 'OPTIONS');
        $this->assertSame('GET, PUT', $this->klein_app->response()->headers()->get('Allow'));
        $this->assertDispatch('uid:abc-def', 200, '/user/abc-def');
        $this->assertDispatch('', 200, '/user/metadata', 'HEAD');
    }

    /**
     * A guard with a shorter literal prefix runs with the deeper routes, in registration order.
     *
     * @throws Throwable
     */
    public function testAGuardRunsWithTheDeeperRoutes(): void
    {
        $this->klein_app->respond('GET', '/api/[*:rest]', function (): void {
            echo 'guard|';
        });
        $this->klein_app->respond('GET', '/api/v1/users', function (): void {
            echo 'users';
        });
        $this->klein_app->respond('GET', '/api/v1/[:what]', function (Request $request): void {
            echo '|what:' . $request->param('what');
        });
        $this->registerHttpErrorEcho();

        $this->assertDispatch('guard|users|what:users', 200, '/api/v1/users');
        $this->assertDispatch('guard||what:jobs', 200, '/api/v1/jobs');
        $this->assertDispatch('guard|', 200, '/api/v2');
        $this->assertDispatch('404', 404, '/other');
    }
}
