<?php

namespace site7\studio\tests\unit\services\blocks;

use Codeception\Test\Unit;
use site7\studio\services\blocks\BlockLooks;

/**
 * Block looks (docs/62): looks.json checked against the block's schema.json,
 * and the catalogue entry built from it. Fixture: tests/fixtures/looks/demo-block
 * (a dropdown, a lightswitch renamed "themeDark" in the layout, a plain text
 * renamed "heading", and a nested Matrix "demoStyle" holding a button group).
 */
class BlockLooksTest extends Unit
{
    protected \UnitTester $tester;

    private string $tmp = '';

    private function fixtureDir(): string
    {
        return dirname(__DIR__, 3) . '/fixtures/looks';
    }

    private function schema(): array
    {
        return json_decode(file_get_contents($this->fixtureDir() . '/demo-block/schema.json'), true);
    }

    private function looks(): array
    {
        return json_decode(file_get_contents($this->fixtureDir() . '/demo-block/looks.json'), true);
    }

    private function errors(array $looks): array
    {
        return BlockLooks::validateLooks($looks, $this->schema(), 'demo-block');
    }

    /** A temporary Library holding a copy of the fixture, for file-level cases. */
    private function tmpLibrary(): string
    {
        $this->tmp = sys_get_temp_dir() . '/site7-looks-' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/demo-block', 0777, true);
        foreach (['schema.json', 'looks.json', 'manifest.json'] as $file) {
            copy($this->fixtureDir() . "/demo-block/{$file}", "{$this->tmp}/demo-block/{$file}");
        }

        return $this->tmp;
    }

    protected function _after(): void
    {
        if ($this->tmp !== '' && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->tmp);
        }
        $this->tmp = '';
    }

    public function testTheFixtureIsValid(): void
    {
        $this->assertSame([], $this->errors($this->looks()));
        $this->assertSame([], (new BlockLooks($this->fixtureDir()))->check('demo-block'));
        $this->assertSame(['demo-block'], (new BlockLooks($this->fixtureDir()))->handles());
    }

    public function testFieldsResolveByTheirLayoutHandleAndThroughNestedMatrix(): void
    {
        $field = BlockLooks::resolveField($this->schema(), 'themeDark')['field'];
        $this->assertSame('lightswitch', $field['type']);
        $this->assertSame('Theme dark', $field['name'], 'the layout label wins');
        $this->assertFalse($field['default']);

        $nested = BlockLooks::resolveField($this->schema(), 'demoStyle.align')['field'];
        $this->assertSame('buttonGroup', $nested['type']);
        $this->assertSame(['left', 'center'], array_column($nested['options'], 'value'));
        $this->assertSame('left', $nested['default']);

        $this->assertArrayHasKey('error', BlockLooks::resolveField($this->schema(), 'switchOff'), "the field's own handle isn't the block's name for it");
    }

    public function testDataThatIsNotAnObject(): void
    {
        $this->assertCount(1, $this->errors([]));
        $this->assertStringContainsString('JSON object', BlockLooks::validateLooks('x', $this->schema(), 'demo-block')[0]);
    }

    public function testBlockMustBeThePackageHandle(): void
    {
        $looks = $this->looks();
        $looks['block'] = 'other';
        $this->assertSame(['"block" must be the package handle "demo-block".'], $this->errors($looks));
    }

    public function testLooksMustBeANonEmptyList(): void
    {
        $looks = $this->looks();
        $looks['looks'] = [];
        $this->assertSame(['"looks" must be a non-empty list.'], $this->errors($looks));
    }

    public function testKeysMustBeUniqueSlugs(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['key'] = 'Fancy Dark';
        $this->assertSame(['look #2: "key" must be a slug (a-z, 0-9, single hyphens).'], $this->errors($looks));

        $looks['looks'][1]['key'] = 'plain';
        $this->assertSame(["look 'plain': the key is used twice."], $this->errors($looks));
    }

    public function testLabelIsRequired(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['label'] = ' ';
        $this->assertSame(["look 'fancy-dark': \"label\" is required."], $this->errors($looks));
    }

    public function testExactlyOneDefault(): void
    {
        $looks = $this->looks();
        $looks['looks'][0]['default'] = false;
        $this->assertSame(['exactly one look must have "default": true (0 do).'], $this->errors($looks));

        $looks['looks'][0]['default'] = true;
        $looks['looks'][1]['default'] = true;
        $this->assertSame(['exactly one look must have "default": true (2 do).'], $this->errors($looks));

        $looks['looks'][1]['default'] = 'yes';
        $this->assertSame(["look 'fancy-dark': \"default\" must be true or false."], $this->errors($looks));
    }

    public function testValuesMustBeANonEmptyObject(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['values'] = [];
        $this->assertSame(["look 'fancy-dark': \"values\" must be an object with at least one field."], $this->errors($looks));
    }

    public function testUnknownField(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['values']['nope'] = 'x';
        $looks['looks'][1]['values']['demoStyle.nope'] = 'x';
        $this->assertSame([
            "look 'fancy-dark': \"nope\": the block has no field \"nope\".",
            "look 'fancy-dark': \"demoStyle.nope\": \"demoStyle\" has no field \"nope\".",
        ], $this->errors($looks));
    }

    public function testDropdownValueMustBeAnOption(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['values']['displayMode'] = 'loud';
        $looks['looks'][1]['values']['demoStyle.align'] = 'right';
        $this->assertSame([
            "look 'fancy-dark': \"displayMode\": \"loud\" is not one of its options (plain, fancy).",
            "look 'fancy-dark': \"demoStyle.align\": \"right\" is not one of its options (left, center).",
        ], $this->errors($looks));
    }

    public function testLightswitchValueMustBeBoolean(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['values']['themeDark'] = 'true';
        $this->assertSame(["look 'fancy-dark': \"themeDark\" is a lightswitch: the value must be true or false."], $this->errors($looks));
    }

    public function testOnlyStyleFieldsCanBeSet(): void
    {
        $looks = $this->looks();
        $looks['looks'][1]['values']['heading'] = 'Hello';
        $errors = $this->errors($looks);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('"heading" is not a style field (craft\\fields\\PlainText)', $errors[0]);

        $looks = $this->looks();
        $looks['looks'][1]['values']['displayMode.align'] = 'left';
        $this->assertSame(["look 'fancy-dark': \"displayMode.align\": \"displayMode\" is not a Matrix field, so it has no \"align\"."], $this->errors($looks));
    }

    public function testMissingAndBrokenFiles(): void
    {
        $library = $this->tmpLibrary();
        file_put_contents("{$library}/demo-block/looks.json", '{ not json');
        $errors = (new BlockLooks($library))->check('demo-block');
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('demo-block: looks.json is not valid JSON', $errors[0]);

        unlink("{$library}/demo-block/schema.json");
        copy($this->fixtureDir() . '/demo-block/looks.json', "{$library}/demo-block/looks.json");
        $this->assertSame(['demo-block: schema.json is missing.'], (new BlockLooks($library))->check('demo-block'));
    }

    public function testCatalogEntry(): void
    {
        $library = $this->tmpLibrary();
        mkdir("{$library}/demo-block/preview/looks", 0777, true);
        file_put_contents("{$library}/demo-block/preview/looks/fancy-dark.png", 'png');

        $looks = new BlockLooks($library);
        $errors = [];
        $catalog = $looks->catalog($errors);
        $this->assertSame([], $errors);
        $this->assertCount(1, $catalog['blocks']);
        $block = $catalog['blocks'][0];

        $this->assertSame('demo-block', $block['handle']);
        $this->assertSame('demoBlock', $block['entryType']);
        $this->assertSame('Demo Block', $block['name']);
        $this->assertSame(['demoStyle.align', 'displayMode', 'themeDark'], array_column($block['styleFields'], 'path'), 'only fields looks use, sorted');
        $this->assertSame(['plain', 'fancy-dark'], array_column($block['looks'], 'key'), 'authored order');
        $this->assertTrue($block['looks'][0]['default']);
        $this->assertFalse($block['looks'][1]['default']);
        $this->assertSame(['demoStyle.align', 'displayMode', 'themeDark'], array_keys($block['looks'][1]['values']), 'values sorted');
        $this->assertNull($block['looks'][0]['preview']);
        $this->assertSame('preview/looks/fancy-dark.png', $block['looks'][1]['preview']);

        $this->assertSame('fancy', $looks->look('demo-block', 'fancy-dark')['values']['displayMode']);
        $this->assertNull($looks->look('demo-block', 'nope'));
        $this->assertNull($looks->look('../demo-block', 'plain'));
        $this->assertSame('demoBlock', $looks->entryTypeHandle('demo-block'));
    }

    public function testABlockWithInvalidLooksIsListedWithoutThem(): void
    {
        $library = $this->tmpLibrary();
        $data = $this->looks();
        $data['looks'][0]['default'] = false;
        file_put_contents("{$library}/demo-block/looks.json", json_encode($data));

        $errors = [];
        $catalog = (new BlockLooks($library))->catalog($errors);
        $this->assertSame(['demo-block'], array_column($catalog['blocks'], 'handle'));
        $this->assertSame([], $catalog['blocks'][0]['looks']);
        $this->assertSame(['demo-block: exactly one look must have "default": true (0 do).'], $errors);
    }

    public function testEveryBlockPackageIsInTheCatalogWithOrWithoutLooks(): void
    {
        $library = $this->tmpLibrary();
        unlink("{$library}/demo-block/looks.json");
        mkdir("{$library}/demo-block/preview", 0777, true);
        file_put_contents("{$library}/demo-block/preview/preview.png", 'png');
        // Not a block: a package of another type is never listed
        mkdir("{$library}/demo-kit");
        copy("{$library}/demo-block/schema.json", "{$library}/demo-kit/schema.json");
        file_put_contents("{$library}/demo-kit/manifest.json", json_encode(['handle' => 'demo-kit', 'type' => 'starterkit']));

        $errors = [];
        $catalog = (new BlockLooks($library))->catalog($errors);
        $this->assertSame([], $errors);
        $this->assertSame(['demo-block'], array_column($catalog['blocks'], 'handle'));
        $this->assertSame([], $catalog['blocks'][0]['looks']);
        $this->assertSame('preview/preview.png', $catalog['blocks'][0]['preview']);
        $this->assertSame([], (new BlockLooks($library))->handles(), 'handles() still lists only packages with looks');
    }

    /** "darkest" / "lightest" colour values compare the colour library's colours by luminance */
    public function testLuminance(): void
    {
        $this->assertEqualsWithDelta(1.0, BlockLooks::luminance('#fff'), 0.0001);
        $this->assertEqualsWithDelta(0.0, BlockLooks::luminance('000000'), 0.0001);
        $this->assertLessThan(BlockLooks::luminance('#f6efe1'), BlockLooks::luminance('#2a2b2f'));
        $this->assertNull(BlockLooks::luminance('primary'));
    }
}
