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

use ArrayIterator;
use Matecat\Jagua\Exceptions\ReadOnlyCollectionException;
use OutOfBoundsException;

/**
 * ReadOnlyDataCollection
 *
 * The data a request arrives with: the GET, POST and named params, the cookies, the server vars, the headers
 * and the uploaded files. The values are fixed when the collection is built. They are public, so a caller that
 * reads many of them, or needs speed, reads the array; the methods give the same API as DataCollection for
 * reading. Array and property syntax can read but not write: a write throws ReadOnlyCollectionException.
 * Property syntax reads the public $values property for the name "values", so a key named "values" is read with
 * get('values') or array syntax.
 *
 * It does not extend DataCollection, because a readonly property cannot replace a mutable one. A PSR-7 bridge
 * maps each collection to a ServerRequestInterface part (query params, parsed body, cookie params, server
 * params, uploaded files, attributes) by reading the values, with no copy and no way for one side to change
 * what the other sees.
 *
 * Final: a subclass could take back the guarantee that the values never change, and of() always builds this class.
 */
final class ReadOnlyDataCollection implements ReadableDataCollectionInterface
{
    /**
     * Builds the collection
     *
     * The array must hold no PHP reference: an element bound with & still follows later writes to its variable.
     *
     * @param array<array-key, mixed> $values The values of the collection, fixed from now on
     */
    public function __construct(public readonly array $values = [])
    {
    }

    /**
     * Builds the collection, or gives the shared empty collection for an empty array
     *
     * The collection cannot change, so one empty instance serves every caller, and an empty array costs no
     * allocation.
     *
     * The array must hold no PHP reference: an element bound with & still follows later writes to its variable.
     *
     * @param array<array-key, mixed> $values The values of the collection, fixed from now on
     *
     * @return self
     */
    public static function of(array $values): self
    {
        static $empty = new self();

        return [] === $values ? $empty : new self($values);
    }

    /**
     * Returns the keys, with the mask and the null filling of DataCollection::keys()
     *
     * @param string[]|null $mask The keys to keep, or null for every key
     * @param bool $fill_with_nulls Whether the masked keys the collection lacks are returned too
     *
     * @return list<array-key>
     */
    public function keys(?array $mask = null, bool $fill_with_nulls = true): array
    {
        // Without a mask, the array as it is
        if (null === $mask) {
            return array_keys($this->values);
        }

        return CollectionMask::keys($this->values, $mask, $fill_with_nulls);
    }

    /**
     * Returns the values, with the mask and the null filling of DataCollection::all()
     *
     * @param string[]|null $mask The keys to keep, or null for every key
     * @param bool $fill_with_nulls Whether the masked keys the collection lacks are returned with a null value
     *
     * @return array<array-key, mixed>
     */
    public function all(?array $mask = null, bool $fill_with_nulls = true): array
    {
        // Without a mask, the array as it is
        if (null === $mask) {
            return $this->values;
        }

        return CollectionMask::values($this->values, $mask, $fill_with_nulls);
    }

    /**
     * Returns the value of a key, or the default when the key is missing or holds null
     *
     * @param string $key The key to read
     * @param mixed $default_val The value to return when the key gives none
     *
     * @return mixed
     */
    public function get(string $key, mixed $default_val = null): mixed
    {
        return $this->values[$key] ?? $default_val;
    }

    /**
     * Returns the value of a key, and throws when the key is missing or holds null
     *
     * @param string $key The key to read
     * @param string $errorMessage The message of the exception
     *
     * @return mixed
     * @throws OutOfBoundsException When the key gives no value
     */
    public function getOrThrow(string $key, string $errorMessage): mixed
    {
        return $this->values[$key] ?? throw new OutOfBoundsException($errorMessage);
    }

    /**
     * Tells whether the collection holds a key, even one whose value is null
     *
     * @param string $key The key to look for
     *
     * @return bool
     */
    public function exists(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    /**
     * Tells whether the collection holds no value
     *
     * @return bool
     */
    public function isEmpty(): bool
    {
        return [] === $this->values;
    }

    /**
     * Returns the value of a key read as a property, or null when it gives none
     *
     * @param string $key The key to read
     *
     * @return mixed
     */
    public function __get(string $key): mixed
    {
        return $this->get($key);
    }

    /**
     * Refuses a write through property syntax
     *
     * Without this method PHP would add a dynamic property, which would hide the value __get() gives.
     *
     * @param string $key The key of the write
     * @param mixed $value The value of the write
     *
     * @return void
     * @throws ReadOnlyCollectionException Always
     */
    public function __set(string $key, mixed $value): void
    {
        throw ReadOnlyCollectionException::forKey($key);
    }

    /**
     * Tells whether the collection holds a key read as a property, even one whose value is null
     *
     * @param string $key The key to look for
     *
     * @return bool
     */
    public function __isset(string $key): bool
    {
        return $this->exists($key);
    }

    /**
     * Refuses an unset through property syntax
     *
     * @param string $key The key of the unset
     *
     * @return void
     * @throws ReadOnlyCollectionException Always
     */
    public function __unset(string $key): void
    {
        throw ReadOnlyCollectionException::forKey($key);
    }

    /**
     * Returns an iterator over the values
     *
     * @return ArrayIterator<array-key, mixed>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->values);
    }

    /**
     * Returns the value of a key read with array syntax, or null when it gives none
     *
     * @param int|string $offset The key to read
     *
     * @return mixed
     */
    public function offsetGet(mixed $offset): mixed
    {
        // An int key, such as the 7 of "?7=a", reads as its string, which PHP turns back into the int key
        return $this->get((string)$offset);
    }

    /**
     * Refuses a write through array syntax
     *
     * @param int|string $offset The key of the write
     * @param mixed $value The value of the write
     *
     * @return void
     * @throws ReadOnlyCollectionException Always
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw ReadOnlyCollectionException::forKey((string)$offset);
    }

    /**
     * Tells whether the collection holds a key read with array syntax, even one whose value is null
     *
     * @param int|string $offset The key to look for
     *
     * @return bool
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->exists((string)$offset);
    }

    /**
     * Refuses an unset through array syntax
     *
     * @param int|string $offset The key of the unset
     *
     * @return void
     * @throws ReadOnlyCollectionException Always
     */
    public function offsetUnset(mixed $offset): void
    {
        throw ReadOnlyCollectionException::forKey((string)$offset);
    }

    /**
     * Returns the number of values
     *
     * @return int
     */
    public function count(): int
    {
        return count($this->values);
    }

    /**
     * Returns the values for json_encode() as an object, as ReadableDataCollectionInterface requires
     */
    public function jsonSerialize(): object
    {
        return (object)$this->values;
    }
}
