<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;

/**
 * A class for the lazy callbacks: [UserController::class, 'method']
 */
class UserController
{
    public static int $instances = 0;

    public function __construct()
    {
        self::$instances++;
    }

    public static function list(Request $request): void
    {
        echo 'static:' . $request->uri();
    }

    public function show(Request $request): void
    {
        echo 'show:' . $request->param('id');
    }

    public function named(): string
    {
        return 'returned';
    }

    public static function doubled(int $value): int
    {
        return $value * 2;
    }

    public function tripled(int $value): int
    {
        return $value * 3;
    }

    /**
     * @throws LockedResponseException
     */
    public function replace(): Response
    {
        return (new Response())->body('replaced');
    }

    protected function hidden(): void
    {
        echo 'hidden';
    }
}
