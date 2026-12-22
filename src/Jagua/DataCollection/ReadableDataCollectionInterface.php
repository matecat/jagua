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

use ArrayAccess;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use OutOfBoundsException;

/**
 * ReadableDataCollectionInterface
 *
 * The read API that DataCollection and ReadOnlyDataCollection share. Code that only reads a collection takes
 * this type, so it accepts the read-only request data and a mutable bag alike. A PSR-7 bridge reads the
 * request parts through it without depending on which class holds them.
 *
 * Array syntax can always read. A write through array syntax depends on the class: DataCollection stores the
 * value, and ReadOnlyDataCollection throws ReadOnlyCollectionException. json_encode() gives the values as a JSON
 * object, also when there is no value or the keys are 0 to n, where an array would give [] and [...]: the shape
 * stays the same whatever the collection holds.
 *
 * @extends IteratorAggregate<array-key, mixed>
 * @extends ArrayAccess<array-key, mixed>
 */
interface ReadableDataCollectionInterface extends IteratorAggregate, ArrayAccess, Countable, JsonSerializable
{
    /**
     * Returns the keys of the collection
     *
     * With a mask, only the masked keys are returned, each once: first the ones the collection holds, in its
     * order, then, when $fill_with_nulls is true, the ones it lacks, in the order of the mask.
     *
     * @param string[]|null $mask The keys to keep, or null for every key
     * @param bool $fill_with_nulls Whether the masked keys the collection lacks are returned too
     *
     * @return list<array-key>
     */
    public function keys(?array $mask = null, bool $fill_with_nulls = true): array;

    /**
     * Returns the values of the collection, indexed by key
     *
     * With a mask, only the masked keys are returned. When $fill_with_nulls is true, the masked keys that the
     * collection lacks are returned with a null value.
     *
     * @param string[]|null $mask The keys to keep, or null for every key
     * @param bool $fill_with_nulls Whether the masked keys the collection lacks are returned with a null value
     *
     * @return array<array-key, mixed>
     */
    public function all(?array $mask = null, bool $fill_with_nulls = true): array;

    /**
     * Returns the value of a key, or the default when the key is missing or holds null
     *
     * @param string $key The key to read
     * @param mixed $default_val The value to return when the key is missing or holds null
     */
    public function get(string $key, mixed $default_val = null): mixed;

    /**
     * Returns the value of a key, or throws when the key is missing or holds null
     *
     * @param string $key The key to read
     * @param string $errorMessage The message of the exception
     *
     * @throws OutOfBoundsException When the key is missing or holds null
     */
    public function getOrThrow(string $key, string $errorMessage): mixed;

    /**
     * Tells whether the key exists, even when it holds null
     *
     * @param string $key The key to look for
     */
    public function exists(string $key): bool;

    /**
     * Tells whether the collection holds no values
     */
    public function isEmpty(): bool;
}
