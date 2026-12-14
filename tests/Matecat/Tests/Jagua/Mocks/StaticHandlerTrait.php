<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

/**
 * A trait for the lazy callbacks: PHP calls [StaticHandlerTrait::class, 'run'] like a class method
 */
trait StaticHandlerTrait // @phpstan-ignore trait.unused
{
    public static function run(): void
    {
        echo 'trait:run';
    }
}
