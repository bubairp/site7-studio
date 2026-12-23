<?php

namespace site7\studio\tests\unit\services\theme;

use Codeception\Test\Unit;
use site7\studio\services\theme\ThemeUpdater;

/**
 * A Theme update that changes themes/site7 must reach vendor/site7/theme
 * when Composer copies the folder (symlink false): its version stays the
 * same, so only a reinstall copies the new templates.
 */
class ThemeUpdaterCopiedPackagesTest extends Unit
{
    protected \UnitTester $tester;

    private string $root;

    protected function _before()
    {
        $this->root = sys_get_temp_dir() . '/site7-copied-' . bin2hex(random_bytes(4));
        foreach (['themes/site7', 'plugins/linked', 'plugins/notinstalled', 'vendor/site7/theme', 'vendor/acme/linked'] as $dir) {
            mkdir("{$this->root}/{$dir}", 0777, true);
        }
        file_put_contents("{$this->root}/themes/site7/composer.json", json_encode(['name' => 'site7/theme']));
        file_put_contents("{$this->root}/plugins/linked/composer.json", json_encode(['name' => 'acme/linked']));
        file_put_contents("{$this->root}/plugins/notinstalled/composer.json", json_encode(['name' => 'acme/gone']));
        file_put_contents("{$this->root}/composer.json", json_encode(['repositories' => [
            ['type' => 'path', 'url' => 'themes/site7', 'options' => ['symlink' => false]],
            ['type' => 'path', 'url' => 'plugins/linked', 'options' => ['symlink' => true]],
            ['type' => 'path', 'url' => 'plugins/notinstalled', 'options' => ['symlink' => false]],
            ['type' => 'composer', 'url' => 'https://composer.craftcms.com'],
        ]]));
    }

    protected function _after()
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testOnlyCopiedInstalledFoldersWithChangedFiles(): void
    {
        $this->assertSame(['site7/theme'], ThemeUpdater::copiedPackagesChanged($this->root, [
            'themes/site7/templates/_includes/footer/basicFooter.twig',
            'plugins/linked/src/Plugin.php',
            'plugins/notinstalled/src/X.php',
            'config/general.php',
        ]));
    }

    public function testNothingWhenTheFolderDidNotChange(): void
    {
        $this->assertSame([], ThemeUpdater::copiedPackagesChanged($this->root, ['themes/site7x/a.twig', 'web/assets/x.css']));
        $this->assertSame([], ThemeUpdater::copiedPackagesChanged("{$this->root}/missing", ['themes/site7/a.twig']));
    }
}
