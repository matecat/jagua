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

namespace Matecat\Jagua\DataCollection;

/**
 * HeaderDataCollection
 *
 * A DataCollection for HTTP headers
 */
class HeaderDataCollection extends DataCollection
{
    /**
     * Builds the collection from server vars, with the keys normalize() gives
     *
     * A key that is already a header name, such as "Content-Type", is dropped: to keep headers as given, build an
     * empty collection and set() or replace() them.
     *
     * @param array<array-key, mixed> $headers
     */
    public function __construct(array $headers = [])
    {
        parent::__construct(self::normalize($headers));
    }

    /**
     * Turns server vars into headers: "HTTP_FOO_BAR" becomes "Foo-Bar" and "CONTENT_TYPE" becomes "Content-Type"
     *
     * The key is matched in any case. A key that starts with neither "HTTP_" nor "CONTENT_" is dropped. Of the keys
     * that differ only in case, the last one wins, as array_change_key_case() keeps it. Request::overrideHeader()
     * relies on this mapping: keep the two in step.
     *
     * @param array<array-key, mixed> $server The server vars
     *
     * @return array<string, mixed> The headers
     */
    public static function normalize(array $server): array
    {
        $headers = [];
        foreach (array_change_key_case($server) as $key => $value) {
            $strArr = explode('_', (string)$key);

            if ($strArr[0] === 'http') {
                array_shift($strArr);
            } elseif ($strArr[0] !== 'content') {
                continue;
            }

            $headers[implode('-', array_map(ucfirst(...), $strArr))] = $value;
        }

        return $headers;
    }
}
