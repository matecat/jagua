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
 * A subclass, for the scoped method names of a lazy callback: [AdminUserController::class, 'UserController::list']
 */
class AdminUserController extends UserController
{
}
