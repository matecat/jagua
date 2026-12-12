<?php
/**
 * Velo - A fast & flexible router for PHP (formerly klein.php)
 *
 * @author      Chris O'Hara <cohara87@gmail.com>
 * @author      Trevor Suarez (Rican7) (contributor and v2 refactorer)
 * @copyright   (c) Chris O'Hara
 * @link        https://github.com/matecat/velo
 * @license     MIT
 */

namespace Matecat\Velo\Tests\DataCollection;

use Matecat\Velo\DataCollection\ServerDataCollection;
use Matecat\Velo\Tests\AbstractVeloTestCase;

/**
 * ServerDataCollectionTest
 */
class ServerDataCollectionTest extends AbstractVeloTestCase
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
