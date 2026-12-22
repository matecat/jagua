<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests;

use Matecat\Jagua\DataCollection\DataCollection;
use Matecat\Jagua\Exceptions\HttpException;
use Matecat\Jagua\Exceptions\RouteCacheException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Jagua\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionException;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Pins the rule that every concrete class of src is final, except the classes in OPEN. A new class is final
 * unless it joins that list. The abstract classes, AbstractResponse and AbstractRouteFactory, are the extension
 * points.
 */
class FinalClassesTest extends TestCase
{
    /**
     * The concrete classes that stay open: tests of the applications that use Jagua mock them, or another class
     * extends them.
     */
    private const array OPEN = [
        DataCollection::class,
        HttpException::class,
        Request::class,
        Response::class,
        RouteCacheException::class,
        Router::class,
    ];

    /**
     * Gives every concrete class of src, found through the PSR-4 path of its file.
     *
     * @return array<string, array{class-string}>
     *
     * @throws ReflectionException If a file of src does not hold the class its path names
     * @throws UnexpectedValueException If src cannot be read
     */
    public static function concreteClasses(): array
    {
        $src = dirname(__DIR__, 4) . '/src/Jagua/';
        $classes = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            /** @var class-string $class */
            $class = 'Matecat\\Jagua\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($src), -4));
            $reflection = new ReflectionClass($class);
            if (!$reflection->isInterface() && !$reflection->isTrait() && !$reflection->isEnum()
                && !$reflection->isAbstract()) {
                $classes[$class] = [$class];
            }
        }
        ksort($classes);

        return $classes;
    }

    /**
     * Checks that a concrete class is final, or open when it is in OPEN.
     *
     * @param class-string $class The class to check
     */
    #[DataProvider('concreteClasses')]
    public function testAConcreteClassIsFinalUnlessItIsOpen(string $class): void
    {
        $open = in_array($class, self::OPEN, true);
        $message = $class . ($open ? ' must stay open' : ' must be final');

        $this->assertSame(!$open, (new ReflectionClass($class))->isFinal(), $message);
    }

    /**
     * Checks that every class in OPEN is a concrete class of src, so the list does not keep a class that is gone.
     *
     * @throws ReflectionException
     * @throws UnexpectedValueException
     */
    public function testEveryOpenClassIsAConcreteClassOfSrc(): void
    {
        $this->assertSame([], array_values(array_diff(self::OPEN, array_keys(self::concreteClasses()))));
    }
}
