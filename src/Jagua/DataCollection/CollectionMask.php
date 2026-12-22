<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\DataCollection;

/**
 * CollectionMask
 *
 * The mask rules of keys() and all(), which DataCollection and ReadOnlyDataCollection share. The collections call
 * it only with a mask: without one they return their array as it is.
 *
 * @internal
 */
final class CollectionMask
{
    /**
     * Returns the masked keys of an array, each once
     *
     * First the masked keys the array holds, in its order, then, when $fill_with_nulls is true, the ones it lacks,
     * in the order of the mask.
     *
     * @param array<array-key, mixed> $values The array to read
     * @param string[] $mask The keys to keep
     * @param bool $fill_with_nulls Whether the masked keys the array lacks are returned too
     *
     * @return list<array-key>
     */
    public static function keys(array $values, array $mask, bool $fill_with_nulls): array
    {
        // Keep the masked keys the array holds, in its order. They are unique, as the keys of an array are.
        $keys = array_intersect(array_keys($values), $mask);
        if ($fill_with_nulls) {
            // Append the masked keys it lacks, each once. The union operator would drop a mask entry whose
            // index the first part already uses, so array_merge() appends them.
            $keys = array_unique(array_merge($keys, $mask));
        }

        return array_values($keys);
    }

    /**
     * Returns the masked values of an array, indexed by key
     *
     * When $fill_with_nulls is true, the masked keys the array lacks are returned with a null value.
     *
     * @param array<array-key, mixed> $values The array to read
     * @param string[] $mask The keys to keep
     * @param bool $fill_with_nulls Whether the masked keys the array lacks are returned with a null value
     *
     * @return array<array-key, mixed>
     */
    public static function values(array $values, array $mask, bool $fill_with_nulls): array
    {
        // The masked keys the array holds, then a null for each one it lacks
        return array_intersect_key($values, array_flip($mask))
            + ($fill_with_nulls ? array_fill_keys($mask, null) : []);
    }
}
