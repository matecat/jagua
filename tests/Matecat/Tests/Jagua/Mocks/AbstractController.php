<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

use Matecat\Jagua\Request;

/**
 * An abstract class: only its concrete static methods can run as lazy callbacks
 */
abstract class AbstractController
{
    abstract public static function run(): void;

    public static function concrete(Request $request): void
    {
        echo 'concrete:' . $request->uri();
    }

    public function show(): void
    {
        echo 'never runs';
    }
}
