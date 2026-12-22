<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

namespace Matecat\Jagua\Tests\Mocks {

    /**
     * The switch of the opcache_invalidate() stand-in below
     */
    final class OpcacheStub
    {
        /**
         * @var string|null The warning the next opcache_invalidate() calls raise, as a restrictive
         *                  opcache.restrict_api makes OPcache do; null lets OPcache answer
         */
        public static ?string $restricted = null;
    }
}

namespace Matecat\Jagua\Routes {

    use Matecat\Jagua\Tests\Mocks\OpcacheStub;

    /**
     * Stands in for \opcache_invalidate() in RouteCache: PHP looks an unqualified call up in the namespace first
     *
     * opcache.restrict_api can only be set when PHP starts, so a test sets OpcacheStub::$restricted instead.
     *
     * @param string $filename The script to drop
     * @param bool $force Whether to drop it even when it did not change
     *
     * @return bool What OPcache answers, or false with the warning of OpcacheStub::$restricted
     */
    function opcache_invalidate(string $filename, bool $force = false): bool
    {
        if (OpcacheStub::$restricted !== null) {
            trigger_error(OpcacheStub::$restricted, E_USER_WARNING);

            return false;
        }

        return \opcache_invalidate($filename, $force);
    }
}
