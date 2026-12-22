<?php

namespace site7\studio\tests\unit\services\sections;

use Codeception\Test\Unit;
use craft\helpers\FileHelper;
use site7\studio\services\sections\PackageZip;

class PackageZipTest extends Unit
{
    protected \UnitTester $tester;

    private string $dir;

    protected function _before(): void
    {
        $this->dir = sys_get_temp_dir() . '/site7-zip-' . uniqid();
        mkdir($this->dir . '/library', 0777, true);
    }

    protected function _after(): void
    {
        FileHelper::removeDirectory($this->dir);
    }

    public function testWhereAFileGoes(): void
    {
        $this->assertSame(['card', 'team-card', 'manifest.json'], PackageZip::place('cards/team-card/manifest.json'));
        $this->assertSame(['section', 'hero', 'images/ab12.webp'], PackageZip::place('sections/hero/images/ab12.webp'));
        $this->assertSame(['template', 'blog-post', 'preview.webp'], PackageZip::place('templates/blog-post/preview.webp'));
    }

    public function testFilesOutsideAPackageAreRefused(): void
    {
        foreach ([
            '../x/manifest.json',
            'cards/../../etc/manifest.json',
            '/cards/a/manifest.json',
            'cards/a/images/../manifest.json',
            'cards/a/images/x.php',
            'cards/a/run.sh',
            'cards/A/manifest.json',
            'other/a/manifest.json',
            'cards/a/images/sub/x.webp',
        ] as $name) {
            $this->assertNull(PackageZip::place($name), $name);
        }
    }

    public function testAPackageIsImported(): void
    {
        $zip = $this->zip(['cards/team-card/manifest.json' => $this->manifest('1.0.0'), 'cards/team-card/content.json' => '{}', 'cards/team-card/images/a1.webp' => 'x']);

        $result = (new PackageZip())->import($zip, $this->dir . '/library');

        $this->assertSame(['type' => 'card', 'handle' => 'team-card', 'version' => '1.0.0', 'title' => 'Team card', 'replaced' => false], $result);
        $this->assertFileExists($this->dir . '/library/cards/team-card/images/a1.webp');
        $this->assertSame([], glob($this->dir . '/library/.import-*'));
    }

    public function testOnlyANewerVersionReplacesIt(): void
    {
        $files = ['cards/team-card/manifest.json' => $this->manifest('1.0.1'), 'cards/team-card/content.json' => '{}', 'cards/team-card/images/a1.webp' => 'x'];
        (new PackageZip())->import($this->zip($files), $this->dir . '/library');

        $files['cards/team-card/manifest.json'] = $this->manifest('1.0.1');
        $this->assertRefused($files, 'only a newer version');

        $files['cards/team-card/manifest.json'] = $this->manifest('1.0.2');
        $this->assertTrue((new PackageZip())->import($this->zip($files), $this->dir . '/library')['replaced']);
    }

    public function testBadZipsAreRefused(): void
    {
        $ok = ['cards/team-card/manifest.json' => $this->manifest('1.0.0'), 'cards/team-card/content.json' => '{}', 'cards/team-card/images/a1.webp' => 'x'];
        $this->assertRefused($ok + ['../evil.php' => 'x'], 'not part of a package');
        $this->assertRefused($ok + ['cards/other/content.json' => '{}'], 'more than one package');
        $this->assertRefused(['cards/team-card/manifest.json' => $this->manifest('1.0.0')], 'content.json');
        $this->assertRefused(['cards/team-card/manifest.json' => $this->manifest('1.0.0'), 'cards/team-card/content.json' => '{}'], 'not in the zip');
        $this->assertRefused(['cards/other/manifest.json' => $this->manifest('1.0.0'), 'cards/other/content.json' => '{}'], 'does not match');
        $this->assertFalse(is_dir($this->dir . '/library/cards/team-card'));
    }

    private function assertRefused(array $files, string $message): void
    {
        try {
            (new PackageZip())->import($this->zip($files), $this->dir . '/library');
            $this->fail('Imported: ' . $message);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function manifest(string $version): string
    {
        return json_encode(['handle' => 'team-card', 'type' => 'card', 'version' => $version, 'title' => 'Team card', 'images' => [['file' => 'images/a1.webp']]]);
    }

    private function zip(array $files): string
    {
        $file = $this->dir . '/' . uniqid() . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        foreach ($files as $name => $data) {
            $zip->addFromString($name, $data);
        }
        $zip->close();

        return $file;
    }
}
