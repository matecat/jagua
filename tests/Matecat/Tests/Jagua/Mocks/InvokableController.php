<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\Mocks;

/**
 * A controller object that is a callback by itself: the route cache cannot store it, so it is not cacheable
 */
class InvokableController
{
    public function __invoke(): string
    {
        return 'invoked';
    }
}
