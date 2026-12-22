<?php

namespace site7\studio\tests\unit\models\packages;

use Codeception\Test\Unit;
use site7\studio\models\packages\PackageManifest;

class PackageManifestTest extends Unit
{
    protected \UnitTester $tester;

    public function testOnlyThemeAndDesignAreTypes()
    {
        $this->assertSame(['theme', 'design'], PackageManifest::TYPES);
    }

    /**
     * Keys of the old package types (sections, kits) are dropped, so an older
     * manifest.json still loads.
     */
    public function testUnknownKeysAreDropped()
    {
        $manifest = new PackageManifest([
            'schemaVersion' => '1',
            'type' => 'theme',
            'handle' => 'demo-theme',
            'name' => 'Demo Theme',
            'version' => '1.0.0',
            'craftSections' => [['handle' => 'blog']],
            'navigation' => [['label' => 'Home', 'url' => '/']],
        ]);

        $this->assertSame('demo-theme', $manifest->handle);
        $this->assertSame('theme', $manifest->type);
        $this->assertFalse(property_exists($manifest, 'craftSections'));
        $this->assertSame([], $manifest->ownedFiles);
    }

    /**
     * Round-trips ownedFiles and requires through json_encode/decode,
     * mirroring how PackageReader loads manifest.json off disk.
     */
    public function testRoundTripsThroughJson()
    {
        $data = [
            'schemaVersion' => '1',
            'type' => 'design',
            'handle' => 'demo-design',
            'name' => 'Demo Design',
            'version' => '1.2.0',
            'requires' => ['themes' => ['demo-theme']],
            'ownedFiles' => [
                ['sourcePath' => 'css/design.css', 'targetPath' => 'web/designs/demo-design/design.css', 'type' => 'frontend-css'],
            ],
        ];

        $manifest = new PackageManifest(json_decode(json_encode($data), true));

        $this->assertSame($data['ownedFiles'], $manifest->ownedFiles);
        $this->assertSame($data['requires'], $manifest->requires);
        $this->assertSame('1.2.0', $manifest->version);
    }
}
