<?php
/**
 * Jagua - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Domenico Lupinetti (Ostico <ostico@gmail.com>)
 * @link        https://github.com/matecat/jagua
 * @license     MIT
 */

declare(strict_types=1);

namespace Matecat\Jagua\Tests\DataCollection;

use Error;
use JsonException;
use Matecat\Jagua\DataCollection\DataCollection;
use Matecat\Jagua\DataCollection\ReadableDataCollectionInterface;
use Matecat\Jagua\DataCollection\ReadOnlyDataCollection;
use Matecat\Jagua\Exceptions\ReadOnlyCollectionException;
use Matecat\Jagua\Tests\AbstractJaguaTestCase;
use OutOfBoundsException;
use ReflectionClass;

/**
 * ReadOnlyDataCollectionTest
 */
class ReadOnlyDataCollectionTest extends AbstractJaguaTestCase
{
    private const array VALUES = ['id' => '7', 'name' => 'ann', 'empty' => null, 0 => 'zero'];

    /**
     * The values are public, so a caller reads them as an array, and readonly, so nobody can change them
     */
    public function testTheValuesArePublicAndCannotBeReassigned(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertSame(self::VALUES, $collection->values);

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Cannot modify readonly property');
        // @phpstan-ignore property.readOnlyAssignOutOfClass (the test proves PHP refuses it)
        $collection->values = [];
    }

    /**
     * The class is final, so no subclass can add a write that breaks the read-only promise
     */
    public function testTheClassIsFinal(): void
    {
        $this->assertTrue((new ReflectionClass(ReadOnlyDataCollection::class))->isFinal());
    }

    /**
     * of() builds a collection, and gives one shared instance for every empty array, since it cannot change
     */
    public function testOfSharesOneEmptyInstance(): void
    {
        $empty = ReadOnlyDataCollection::of([]);

        $this->assertSame([], $empty->values);
        $this->assertSame($empty, ReadOnlyDataCollection::of([]));
        $this->assertSame(self::VALUES, ReadOnlyDataCollection::of(self::VALUES)->values);
        $this->assertNotSame(ReadOnlyDataCollection::of(self::VALUES), ReadOnlyDataCollection::of(self::VALUES));
    }

    /**
     * get() gives the value, or the default when the key is missing or holds null, as DataCollection::get() does
     */
    public function testGetGivesTheValueOrTheDefault(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertSame('7', $collection->get('id'));
        $this->assertSame('d', $collection->get('missing', 'd'));
        $this->assertSame('d', $collection->get('empty', 'd'));
        $this->assertNull($collection->get('missing'));
        $this->assertSame('zero', $collection->get('0'));
    }

    /**
     * exists() is true for a key that holds null, unlike isset()
     */
    public function testExistsIsTrueForAKeyThatHoldsNull(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertTrue($collection->exists('id'));
        $this->assertTrue($collection->exists('empty'));
        $this->assertFalse($collection->exists('missing'));
    }

    /**
     * @throws OutOfBoundsException The expected exception
     */
    public function testGetOrThrowThrowsForAMissingKey(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertSame('ann', $collection->getOrThrow('name', 'no name'));

        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('no id');
        $collection->getOrThrow('missing', 'no id');
    }

    /**
     * all() and keys() take the same mask as DataCollection: keep only the masked keys, and fill the missing
     * ones with null unless told not to
     */
    public function testAllAndKeysApplyTheMask(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertSame(self::VALUES, $collection->all());
        $this->assertSame(['id' => '7', 'other' => null], $collection->all(['id', 'other']));
        $this->assertSame(['id' => '7'], $collection->all(['id', 'other'], false));
        $this->assertSame(['id', 'name', 'empty', 0], $collection->keys());
        $this->assertSame(['id', 'other'], $collection->keys(['id', 'other']));
        $this->assertSame(['id'], $collection->keys(['id', 'other'], false));
    }

    /**
     * A masked key that exists can sit at one index in the collection and at another in the mask. keys() must
     * still return every masked key once, as a list: the keys the collection holds first, in its order, then
     * the missing ones, in the order of the mask.
     */
    public function testMaskedKeysAreAListOfEveryMaskedKeyOnce(): void
    {
        foreach ([new DataCollection(self::VALUES), new ReadOnlyDataCollection(self::VALUES)] as $collection) {
            $this->assertSame(['name', 'other'], $collection->keys(['name', 'other']));
            $this->assertSame(['id', 'name', 'other'], $collection->keys(['other', 'name', 'id', 'name']));
            $this->assertSame(['name'], $collection->keys(['name', 'other'], false));
        }
    }

    public function testCountIsEmptyAndIteration(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertCount(4, $collection);
        $this->assertFalse($collection->isEmpty());
        $this->assertTrue((new ReadOnlyDataCollection())->isEmpty());
        $this->assertSame(self::VALUES, iterator_to_array($collection));
    }

    /**
     * Array and property syntax read the values, as on DataCollection
     */
    public function testArrayAndPropertySyntaxRead(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertSame('7', $collection['id']);
        $this->assertNull($collection['missing']);
        $this->assertTrue(isset($collection['empty']));
        $this->assertFalse(isset($collection['missing']));
        // @phpstan-ignore property.notFound (property syntax reads a key through __get())
        $this->assertSame('ann', $collection->name);
        $this->assertTrue(isset($collection->empty));
        $this->assertFalse(isset($collection->missing));
    }

    public function testArraySyntaxCannotSet(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->expectException(ReadOnlyCollectionException::class);
        $collection['id'] = '8';
    }

    public function testArraySyntaxCannotUnset(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->expectException(ReadOnlyCollectionException::class);
        unset($collection['id']);
    }

    /**
     * Without __set(), PHP would add a dynamic property that hides the value __get() gives
     */
    public function testPropertySyntaxCannotSet(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->expectException(ReadOnlyCollectionException::class);
        // @phpstan-ignore property.notFound (the test proves the write throws)
        $collection->id = '8';
    }

    public function testPropertySyntaxCannotUnset(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->expectException(ReadOnlyCollectionException::class);
        unset($collection->id);
    }

    /**
     * A request with "?7=a" holds the int key 7: array syntax reads it, and a write or an unset of it throws the
     * exception of every other write, not a TypeError
     */
    public function testArraySyntaxTakesAnIntKey(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->assertSame('zero', $collection[0]);
        $this->assertTrue(isset($collection[0]));
        $this->assertFalse(isset($collection[1]));
        foreach ([static fn() => $collection[0] = 'x', static function () use ($collection): void {
            unset($collection[0]);
        }] as $write) {
            try {
                $write();
                $this->fail('A write of an int key must throw.');
            } catch (ReadOnlyCollectionException $e) {
                $this->assertStringContainsString("'0'", $e->getMessage());
            }
        }
    }

    /**
     * The message names the key and the collection, not the request: the class serves other code too
     */
    public function testTheMessageOfAWriteNamesTheKey(): void
    {
        $collection = new ReadOnlyDataCollection(self::VALUES);

        $this->expectException(ReadOnlyCollectionException::class);
        $this->expectExceptionMessage("Cannot change 'id': the collection is read-only");
        $collection['id'] = '8';
    }

    /**
     * json_encode() gives the values as a JSON object, as it does for DataCollection, even with no value or with
     * keys 0 to n, which PHP encodes as a JSON array
     *
     * @throws JsonException
     */
    public function testJsonEncodeGivesTheValuesAsAnObject(): void
    {
        $this->assertSame('{"id":"7","name":"ann","empty":null,"0":"zero"}', json_encode(
            new ReadOnlyDataCollection(self::VALUES),
            JSON_THROW_ON_ERROR
        ));
        $this->assertSame('{}', json_encode(ReadOnlyDataCollection::of([]), JSON_THROW_ON_ERROR));
        $this->assertSame(
            '{"0":"a","1":"b"}',
            json_encode(ReadOnlyDataCollection::of(['a', 'b']), JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Code that only reads takes either collection through the shared read interface, and gets the same answers
     */
    public function testBothCollectionsShareTheReadInterface(): void
    {
        $read = static fn(ReadableDataCollectionInterface $c): array => [
            $c->get('id'),
            $c->get('missing', 'dflt'),
            $c->exists('empty'),
            $c->isEmpty(),
            $c->all(['id']),
            $c->keys(['id']),
            $c['name'],
            isset($c['missing']),
            count($c),
            iterator_to_array($c),
        ];

        $readOnly = $read(new ReadOnlyDataCollection(self::VALUES));

        $this->assertSame($read(new DataCollection(self::VALUES)), $readOnly);
        $this->assertSame(['7', 'dflt', true, false], array_slice($readOnly, 0, 4));
    }
}
