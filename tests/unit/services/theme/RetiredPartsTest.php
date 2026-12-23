<?php

namespace site7\studio\tests\unit\services\theme;

use Codeception\Test\Unit;
use site7\studio\services\theme\RetiredParts;

class RetiredPartsTest extends Unit
{
    protected \UnitTester $tester;

    private const F = 'dfab0b89-08b3-4f43-b5a2-921e6dce529e';
    private const T = '0b3036af-d40d-46e5-9c68-2f59a27225d7';

    private static function layout(string ...$fieldUids): array
    {
        return ['L' => ['tabs' => [['name' => 'Page', 'elements' => array_map(fn ($u) => ['type' => 'craft\\fieldlayoutelements\\CustomField', 'fieldUid' => $u, 'uid' => "el-$u"], $fieldUids)]]]];
    }

    public function testOnlyFieldsAndEntryTypesWithAUidAreParts(): void
    {
        $parts = RetiredParts::parts(['parts' => [
            ['path' => 'fields.' . self::F, 'label' => 'Page Style'],
            ['path' => 'sections.' . self::F],
            ['path' => 'fields.pageStyle'],
            ['path' => 'entryTypes.' . self::T],
        ]]);

        $this->assertSame(['fields.' . self::F, 'entryTypes.' . self::T], array_column($parts, 'path'));
        $this->assertSame('Page Style', $parts[0]['label']);
        $this->assertSame('entryTypes.' . self::T, $parts[1]['label']);
    }

    public function testLayoutsWithTheFieldLeaveOutTheRetiredOnes(): void
    {
        $config = [
            'entryTypes' => [
                'blog' => ['name' => 'Blog Post', 'fieldLayouts' => self::layout('a', self::F)],
                'page' => ['name' => 'Page', 'fieldLayouts' => self::layout('a')],
                self::T => ['name' => 'Page Style', 'fieldLayouts' => self::layout(self::F)],
            ],
            'categoryGroups' => ['cats' => ['name' => 'Topics', 'fieldLayouts' => self::layout(self::F)]],
        ];
        $found = RetiredParts::layoutsWith($config, self::F, ['entryTypes.' . self::T]);

        $this->assertSame(['entryTypes.blog' => 'Entry type “Blog Post”', 'categoryGroups.cats' => 'Category group “Topics”'], $found);
    }

    public function testWithoutFieldKeepsTheOtherElements(): void
    {
        $layouts = RetiredParts::withoutField(self::layout('a', self::F, 'b'), self::F);

        $this->assertSame(['el-a', 'el-b'], array_column($layouts['L']['tabs'][0]['elements'], 'uid'));
    }

    public function testAnEntryTypeIsUsedElsewhereOnlyByWhatIsNotRetired(): void
    {
        $config = [
            'fields' => [self::F => ['name' => 'Page Style', 'settings' => ['entryTypes' => [self::T]]]],
            'entryTypes' => [self::T => ['name' => 'Page Style']],
            'users' => ['fieldLayouts' => ['x' => self::T]],
        ];
        $retired = ['fields.' . self::F, 'entryTypes.' . self::T];

        $this->assertSame([], RetiredParts::usedElsewhere($config, $retired, self::T));

        $config['sections'] = ['s' => ['name' => 'Styles', 'entryTypes' => [['uid' => self::T]]]];
        $this->assertSame(['sections “Styles”'], RetiredParts::usedElsewhere($config, $retired, self::T));
    }
}
