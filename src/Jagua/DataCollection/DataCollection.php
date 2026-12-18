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

use ArrayIterator;
use OutOfBoundsException;

/**
 * DataCollection
 *
 * A generic collection class to contain array-like data, specifically
 * designed to work with HTTP data (request params, session data, etc.)
 *
 * Inspired by @fabpot's Symfony 2's HttpFoundation
 * @link https://github.com/symfony/HttpFoundation/blob/master/ParameterBag.php
 *
 * @phpstan-consistent-constructor
 */
class DataCollection implements ReadableDataCollectionInterface
{
    /**
     * Class properties
     */

    /**
     * Collection of data attributes
     *
     * @var array<array-key, mixed>
     */
    protected array $attributes = [];


    /**
     * Methods
     */

    /**
     * Constructor
     *
     * @param array<array-key, mixed> $attributes The data attributes of this collection
     *
     */
    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
    }

    /**
     * Returns all the key names in the collection
     *
     * If an optional mask array is passed, this only
     * returns the keys that match the mask
     *
     * @param string[]|null $mask The parameter mask array
     * @param boolean $fill_with_nulls Whether to fill the returned array with
     *                                    values to match the given mask, even if they don't exist in the collection
     *
     * @return list<array-key>
     */
    public function keys(?array $mask = null, bool $fill_with_nulls = true): array
    {
        // Without a mask, return the array without a call to the helper. The helper gives the same result, so
        // removing this guard is an equivalent mutant.
        // @infection-ignore-all
        if (null === $mask) {
            return array_keys($this->attributes);
        }

        return self::maskKeys($this->attributes, $mask, $fill_with_nulls);
    }

    /**
     * Returns the keys of an array, with the mask rules of keys()
     *
     * ReadOnlyDataCollection shares these rules, so they are static and take the array.
     *
     * @param array<array-key, mixed> $attributes The array to read
     * @param string[]|null $mask The keys to keep, or null for every key
     * @param bool $fill_with_nulls Whether the masked keys the array lacks are returned too
     *
     * @return list<array-key>
     */
    public static function maskKeys(array $attributes, ?array $mask, bool $fill_with_nulls): array
    {
        if (null !== $mask) {
            // Keep the masked keys the array holds, in its order. They are unique, as the keys of an array are.
            $keys = array_intersect(array_keys($attributes), $mask);
            if ($fill_with_nulls) {
                // Append the masked keys it lacks, each once. The union operator would drop a mask entry whose
                // index the first part already uses, so array_merge() appends them.
                $keys = array_unique(array_merge($keys, $mask));
            }

            return array_values($keys);
        }

        return array_keys($attributes);
    }

    /**
     * Returns all the attributes in the collection
     *
     * If an optional mask array is passed, this only
     * returns the keys that match the mask
     *
     * @param string[]|null $mask The parameter mask array
     * @param boolean $fill_with_nulls Whether to fill the returned array with
     *                                    values to match the given mask, even if they don't exist in the collection
     *
     * @return array<string, mixed>
     */
    public function all(?array $mask = null, bool $fill_with_nulls = true): array
    {
        // Without a mask, return the array without a call to the helper. The helper gives the same result, so
        // removing this guard is an equivalent mutant.
        // @infection-ignore-all
        if (null === $mask) {
            return $this->attributes;
        }

        return self::maskValues($this->attributes, $mask, $fill_with_nulls);
    }

    /**
     * Returns the values of an array, with the mask rules of all()
     *
     * ReadOnlyDataCollection shares these rules, so they are static and take the array.
     *
     * @param array<array-key, mixed> $attributes The array to read
     * @param string[]|null $mask The keys to keep, or null for every key
     * @param bool $fill_with_nulls Whether the masked keys the array lacks are returned with a null value
     *
     * @return array<array-key, mixed>
     */
    public static function maskValues(array $attributes, ?array $mask, bool $fill_with_nulls): array
    {
        if (null !== $mask) {
            /*
             * Make sure that each key in the mask has at least a
             * null value, since the user will expect the key to exist
             */
            if ($fill_with_nulls) {
                $filled = array_fill_keys($mask, null);
            } else {
                $filled = [];
            }

            /*
             * Remove all the keys from the attributes
             * that aren't in the mask
             */

            return array_intersect_key(
                $attributes,
                array_flip($mask)
            ) + $filled;
        }

        return $attributes;
    }

    /**
     * Return an attribute of the collection
     *
     * Return a default value if the key doesn't exist
     *
     * @param string $key The name of the parameter to return
     * @param mixed|null $default_val The default value of the parameter if it contains no value
     *
     * @return mixed
     *
     */
    public function get(string $key, mixed $default_val = null): mixed
    {
        return $this->attributes[$key] ?? $default_val;
    }

    /**
     * @param string $key
     * @param string $errorMessage
     * @return mixed
     * @throws OutOfBoundsException
     */
    public function getOrThrow(string $key, string $errorMessage): mixed
    {
        return $this->attributes[$key] ?? throw new OutOfBoundsException($errorMessage);
    }

    /**
     * Set an attribute of the collection
     *
     * @param string $key The name of the parameter to set
     * @param mixed $value The value of the parameter to set
     *
     * @return static
     */
    public function set(string $key, mixed $value): static
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    /**
     * Replace the collection's attributes
     *
     * @param array<string, mixed> $attributes The attributes to replace the collection's with
     *
     * @return static
     */
    public function replace(array $attributes = []): static
    {
        $this->attributes = $attributes;

        return $this;
    }

    /**
     * Merge attributes with the collection's attributes
     *
     * Optionally allows a second boolean parameter to merge the attributes
     * into the collection in a "hard" manner, using the "array_replace"
     * method instead of the usual "array_merge" method
     *
     * @param array<string, mixed> $attributes The attributes to merge into the collection
     * @param boolean $hard Whether to make the merge "hard"
     *
     * @return static
     */
    public function merge(array $attributes = [], bool $hard = false): static
    {
        // Don't waste our time with an "array_merge" call if the array is empty
        if (!empty($attributes)) {
            // Hard merge?
            if ($hard) {
                $this->attributes = array_replace(
                    $this->attributes,
                    $attributes
                );
            } else {
                $this->attributes = array_merge(
                    $this->attributes,
                    $attributes
                );
            }
        }

        return $this;
    }

    /**
     * See if an attribute exists in the collection
     *
     * @param string $key The name of the parameter
     *
     * @return boolean
     */
    public function exists(string $key): bool
    {
        // Don't use "isset", since it returns false for null values
        return array_key_exists($key, $this->attributes);
    }

    /**
     * Remove an attribute from the collection
     *
     * @param string $key The name of the parameter
     *
     * @return void
     */
    public function remove(string $key): void
    {
        unset($this->attributes[$key]);
    }

    /**
     * Clear the collection's contents
     *
     * Semantic alias of a no-argument `$this->replace` call
     *
     * @return static
     */
    public function clear(): static
    {
        return $this->replace();
    }

    /**
     * Check if the collection is empty
     *
     * @return boolean
     */
    public function isEmpty(): bool
    {
        return empty($this->attributes);
    }

    /**
     * A quick convenience method to get an empty clone of the
     * collection. Great for dependency injection. :)
     *
     * @return static
     */
    public function cloneEmpty(): static
    {
        return new static();
    }


    /*
     * Magic method implementations
     */

    /**
     * Magic "__get" method
     *
     * Allows the ability to arbitrarily request an attribute from
     * this instance while treating it as an instance property
     *
     * @param string $key The name of the parameter to return
     *
     * @return mixed
     * @see get()
     */
    public function __get(string $key)
    {
        return $this->get($key);
    }

    /**
     * Magic "__set" method
     *
     * Allows the ability to arbitrarily set an attribute from
     * this instance while treating it as an instance property
     *
     * @param string $key The name of the parameter to set
     * @param mixed $value The value of the parameter to set
     *
     * @return void
     * @see set()
     */
    public function __set(string $key, mixed $value)
    {
        $this->set($key, $value);
    }

    /**
     * Magic "__isset" method
     *
     * Allows the ability to arbitrarily check the existence of an attribute
     * from this instance while treating it as an instance property
     *
     * @param string $key The name of the parameter
     *
     * @return boolean
     * @see exists()
     */
    public function __isset(string $key)
    {
        return $this->exists($key);
    }

    /**
     * Magic "__unset" method
     *
     * Allows the ability to arbitrarily remove an attribute from
     * this instance while treating it as an instance property
     *
     * @param string $key The name of the parameter
     *
     * @return void
     * @see remove()
     */
    public function __unset(string $key)
    {
        $this->remove($key);
    }


    /*
     * Interface required method implementations
     */

    /**
     * Get the aggregate iterator
     *
     * IteratorAggregate interface required method
     *
     * @return ArrayIterator<string,mixed>
     * @see IteratorAggregate::getIterator
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->attributes);
    }

    /**
     * Get an attribute via array syntax
     *
     * Allows the access of attributes of this instance while treating it like an array
     *
     * @param string $offset The name of the parameter to return
     *
     * @return mixed
     * @see ArrayAccess::offsetGet
     * @see get()
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * Set an attribute via array syntax
     *
     * Allows the access of attributes of this instance while treating it like an array
     *
     * @param string $offset The name of the parameter to set
     * @param mixed $value The value of the parameter to set
     *
     * @return void
     * @see set()
     * @see ArrayAccess::offsetSet
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->set($offset, $value);
    }

    /**
     * Check existence an attribute via array syntax
     *
     * Allows the access of attributes of this instance while treating it like an array
     *
     * @param string $offset The name of the parameter
     *
     * @return boolean
     * @see ArrayAccess::offsetExists
     * @see exists()
     */
    public function offsetExists($offset): bool
    {
        return $this->exists($offset);
    }

    /**
     * Remove an attribute via array syntax
     *
     * Allows the access of attributes of this instance while treating it like an array
     *
     * @param string $offset The name of the parameter
     *
     * @return void
     * @see ArrayAccess::offsetUnset
     * @see remove()
     */
    public function offsetUnset($offset): void
    {
        $this->remove($offset);
    }

    /**
     * Count the attributes via a simple "count" call
     *
     * Allows the use of the "count" function (or any internal counters)
     * to simply count the number of attributes in the collection.
     *
     * @return int
     * @see Countable::count
     */
    public function count(): int
    {
        return count($this->attributes);
    }
}
