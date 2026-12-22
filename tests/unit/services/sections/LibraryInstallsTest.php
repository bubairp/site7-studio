<?php

namespace site7\studio\tests\unit\services\sections;

use Codeception\Test\Unit;
use site7\studio\services\sections\LibraryInstalls;

class LibraryInstallsTest extends Unit
{
    protected \UnitTester $tester;

    public function testUpdateOnlyForANewerLibraryVersion(): void
    {
        $package = ['manifest' => ['version' => '1.2.0']];

        $this->assertSame('1.2.0', LibraryInstalls::updateFor(['version' => '1.0.3'], $package));
        $this->assertNull(LibraryInstalls::updateFor(['version' => '1.2.0'], $package));
        $this->assertNull(LibraryInstalls::updateFor(['version' => '2.0.0'], $package));
    }

    public function testNoUpdateWithoutAnInstallRowOrALibraryVersion(): void
    {
        $this->assertNull(LibraryInstalls::updateFor(null, ['manifest' => ['version' => '1.2.0']]));
        $this->assertNull(LibraryInstalls::updateFor(['version' => '1.0.0'], ['manifest' => []]));
        $this->assertNull(LibraryInstalls::updateFor(['version' => '1.0.0'], null));
    }
}
