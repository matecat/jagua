<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author          Chris O'Hara <cohara87@gmail.com>
 * @author          Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @author          Domenico Lupinetti (Ostico <ostico@gmail.com>) (contributor and v3 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link            https://github.com/matecat/jagua
 * @license         MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Exceptions;

use RuntimeException;

/**
 * HttpException
 *
 * An HTTP error exception
 */
class HttpException extends RuntimeException implements HttpExceptionInterface
{
    /**
     * The methods the URI allows, for the Allow header of a 405
     *
     * @var string[]
     */
    private array $allowedMethods = [];

    /**
     * Methods
     */

    /**
     * Create an HTTP exception from nothing but an HTTP code
     *
     * @param int $code
     *
     * @return HttpException
     */
    public static function createFromCode(int $code): HttpException
    {
        return new self('', $code);
    }

    /**
     * Create a 405 Method Not Allowed exception that carries the methods the URI allows
     *
     * YAGNI ignored: needed by the PSR-7/15/17 package because its PSR-15 error middleware must build the
     * Allow header of a 405 from the exception alone, without Jagua's Response.
     *
     * @param string[] $allowedMethods
     *
     * @return HttpException
     */
    public static function methodNotAllowed(array $allowedMethods): HttpException
    {
        $exception = self::createFromCode(405);
        $exception->allowedMethods = array_values($allowedMethods);

        return $exception;
    }

    /**
     * The methods the URI allows: set only on a 405 built by methodNotAllowed(), empty otherwise
     *
     * @return string[]
     */
    #[\Override]
    public function getAllowedMethods(): array
    {
        return $this->allowedMethods;
    }
}
