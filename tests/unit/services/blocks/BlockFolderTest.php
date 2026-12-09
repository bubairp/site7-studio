<?php

namespace site7\studio\tests\unit\services\blocks;

use Codeception\Test\Unit;
use site7\studio\services\blocks\BlockFolder;

/**
 * Block folders (engine docs/25 step 4): looks.json and screenshots go from
 * the theme's templates/_blocks/<block>/ into the package; fields.yaml and
 * preview-data.yaml come back from the package.
 */
class BlockFolderTest extends Unit
{
    protected \UnitTester $tester;

    private string $tmp = '';

    protected function _before(): void
    {
        $this->tmp = sys_get_temp_dir() . '/blockfolder-' . bin2hex(random_bytes(4));
    }

    protected function _after(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            \yii\helpers\FileHelper::removeDirectory($this->tmp);
        }
    }

    private function write(string $relative, string $content): string
    {
        $file = "{$this->tmp}/{$relative}";
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $content);

        return $file;
    }

    public function testTheFolderIsFoundInTheFirstTemplatesThatHasOne(): void
    {
        $this->write('base/_blocks/cta/looks.json', '{}');
        $this->write('site/_blocks/cta.twig', 'x');
        $this->write('base/_blocks/plain/parts/a.twig', 'parts only');

        $this->assertSame("{$this->tmp}/base/_blocks/cta", BlockFolder::dir('cta', ["{$this->tmp}/site", "{$this->tmp}/base"]));
        $this->assertNull(BlockFolder::dir('plain', ["{$this->tmp}/base"]), 'parts alone are not a folder to sync');
        $this->assertNull(BlockFolder::dir('../cta', ["{$this->tmp}/base"]));
    }

    public function testThePackagesBlockHandleComesFromItsManifestOrMatrix(): void
    {
        $this->write('pkg/a/manifest.json', '{"importedFrom":{"sourceHandle":"ctaBanner"}}');
        $this->write('pkg/b/manifest.json', '{}');
        $this->write('pkg/b/matrix.yaml', "blocks:\n  - handle: awards\n");

        $this->assertSame('ctaBanner', BlockFolder::blockHandle("{$this->tmp}/pkg/a"));
        $this->assertSame('awards', BlockFolder::blockHandle("{$this->tmp}/pkg/b"));
        $this->assertNull(BlockFolder::blockHandle("{$this->tmp}/pkg/none"));
    }

    public function testSyncCopiesEachFileItsWayAndThenTheyAgree(): void
    {
        $folder = "{$this->tmp}/folder";
        $package = "{$this->tmp}/package";
        $this->write('folder/looks.json', '{"looks":["new"]}');
        $this->write('folder/preview/looks/dark.png', 'dark');
        $this->write('folder/fields.yaml', 'old fields');
        $this->write('package/looks.json', '{"looks":["old"]}');
        $this->write('package/preview/looks/gone.png', 'gone');
        $this->write('package/fields.yaml', 'fields from Craft');
        $this->write('package/preview/preview-data.yaml', 'block: {}');

        $this->assertSame(
            ['fields.yaml', 'looks.json', 'preview/looks/dark.png', 'preview/looks/gone.png', 'preview/preview-data.yaml'],
            BlockFolder::differences($folder, $package),
        );

        $copied = BlockFolder::sync($folder, $package);

        $this->assertContains('looks.json -> package', $copied);
        $this->assertContains('preview/looks/gone.png (removed) -> package', $copied);
        $this->assertContains('fields.yaml -> folder', $copied);
        $this->assertSame('{"looks":["new"]}', file_get_contents("{$package}/looks.json"));
        $this->assertSame('dark', file_get_contents("{$package}/preview/looks/dark.png"));
        $this->assertFileDoesNotExist("{$package}/preview/looks/gone.png");
        $this->assertSame('fields from Craft', file_get_contents("{$folder}/fields.yaml"));
        $this->assertSame('block: {}', file_get_contents("{$folder}/preview/preview-data.yaml"));
        $this->assertSame([], BlockFolder::differences($folder, $package));
        $this->assertSame([], BlockFolder::sync($folder, $package), 'a second sync has nothing to do');
    }

    public function testAMissingSourceLeavesTheOtherSideAlone(): void
    {
        $this->write('folder/fields.yaml', 'x');
        $this->write('package/looks.json', '{"looks":[]}');

        BlockFolder::sync("{$this->tmp}/folder", "{$this->tmp}/package");

        $this->assertSame('{"looks":[]}', file_get_contents("{$this->tmp}/package/looks.json"));
        $this->assertSame('x', file_get_contents("{$this->tmp}/folder/fields.yaml"));
    }
}
