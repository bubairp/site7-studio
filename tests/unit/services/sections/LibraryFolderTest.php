<?php

namespace site7\studio\tests\unit\services\sections;

use Codeception\Test\Unit;
use site7\studio\services\sections\LibraryFolder;

class LibraryFolderTest extends Unit
{
    protected \UnitTester $tester;

    private string $dir;

    protected function _before(): void
    {
        $this->dir = sys_get_temp_dir() . '/site7-libfolder-' . uniqid();
        mkdir($this->dir);
    }

    protected function _after(): void
    {
        @unlink($this->dir . '/' . LibraryFolder::PREVIEW);
        @rmdir($this->dir);
    }

    public function testThePreviewScreenshotComesFirst(): void
    {
        file_put_contents($this->dir . '/' . LibraryFolder::PREVIEW, 'x');
        $package = ['dir' => $this->dir, 'manifest' => ['images' => [['file' => 'images/a.jpg']]]];

        $this->assertSame('preview.webp', LibraryFolder::picture($package));
    }

    public function testWithoutAPreviewItsFirstPictureShows(): void
    {
        $package = ['dir' => $this->dir, 'manifest' => ['images' => [['file' => 'images/a.jpg'], ['file' => 'images/b.jpg']]]];

        $this->assertSame('images/a.jpg', LibraryFolder::picture($package));
    }

    public function testWithNeitherThereIsNoPicture(): void
    {
        $this->assertNull(LibraryFolder::picture(['dir' => $this->dir, 'manifest' => ['images' => []]]));
    }
}
