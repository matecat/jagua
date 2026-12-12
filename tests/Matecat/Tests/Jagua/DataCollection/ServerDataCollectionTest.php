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

namespace Matecat\Jagua\Tests\DataCollection;

use Matecat\Jagua\DataCollection\ServerDataCollection;
use Matecat\Jagua\Tests\AbstractJaguaTestCase;

/**
 * ServerDataCollectionTest
 */
class ServerDataCollectionTest extends AbstractJaguaTestCase
{

    /*
     * Data Providers and Methods
     */

    /*
     * Tests
     */

    public function testHasPrefix(): void
    {
        $this->assertTrue(ServerDataCollection::hasPrefix('dog_wierd', 'dog'));
        $this->assertTrue(ServerDataCollection::hasPrefix('_dog_wierd', '_dog'));
        $this->assertFalse(ServerDataCollection::hasPrefix('_dog_wierd', 'dog'));
    }

}
