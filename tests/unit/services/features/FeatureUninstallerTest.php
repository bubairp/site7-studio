<?php

namespace site7\studio\tests\unit\services\features;

use Codeception\Test\Unit;
use site7\studio\services\features\FeatureUninstaller;

class FeatureUninstallerTest extends Unit
{
    protected \UnitTester $tester;

    public function testOnlyUsesOutsideTheFeatureKeepAPart(): void
    {
        $config = [
            'sections' => ['s1' => ['handle' => 'pricingPlans', 'entryTypes' => ['et1']]],
            'entryTypes' => [
                'et1' => ['fieldLayouts' => ['l1' => ['tabs' => [['elements' => [['fieldUid' => 'f-own'], ['fieldUid' => 'f-shared']]]]]]],
                'et-other' => ['fieldLayouts' => ['l2' => ['tabs' => [['elements' => [['fieldUid' => 'f-shared']]]]]]],
            ],
            'fields' => ['f-own' => ['handle' => 'own'], 'f-shared' => ['handle' => 'shared']],
            // These only name UIDs: no use
            'users' => ['groups' => ['g' => ['permissions' => ['viewentries:s1', 'f-own']]]],
            'meta' => ['__names__' => ['f-own' => 'Own', 'et1' => 'Plan']],
            'elementSources' => ['craft\\elements\\Entry' => [['key' => 'section:s1', 'tableAttributes' => ['field:f-own']]]],
            'graphql' => ['schemas' => ['x' => ['scope' => ['sections.s1:read', 'entrytypes.et1:read']]]],
        ];
        $own = ['sections.s1', 'entryTypes.et1', 'fields.f-own', 'fields.f-shared'];

        $this->assertSame(['f-shared'], FeatureUninstaller::usedElsewhere($config, $own, ['s1', 'et1', 'f-own', 'f-shared']));
    }

    public function testAnEntryTypeAnotherSectionUsesIsKept(): void
    {
        $config = [
            'sections' => ['s1' => ['entryTypes' => ['et1']], 's-other' => ['entryTypes' => [['uid' => 'et1']]]],
            'entryTypes' => ['et1' => []],
        ];

        $this->assertSame(['et1'], FeatureUninstaller::usedElsewhere($config, ['sections.s1', 'entryTypes.et1'], ['s1', 'et1']));
    }

    public function testTheSidebarLosesTheSectionsAndHeadingsLeftEmpty(): void
    {
        $sources = [
            ['type' => 'heading', 'heading' => 'Content'],
            ['key' => 'section:pages', 'type' => 'native'],
            ['type' => 'heading', 'heading' => 'Pricing'],
            ['key' => 'section:p1', 'type' => 'native'],
            ['key' => 'section:p2', 'type' => 'native'],
            ['type' => 'heading', 'heading' => 'Shop'],
            ['key' => 'section:shop', 'type' => 'native'],
            ['key' => 'section:p3', 'type' => 'native'],
        ];
        $left = FeatureUninstaller::withoutSources($sources, ['p1', 'p2', 'p3']);

        $this->assertSame(
            ['Content', 'section:pages', 'Shop', 'section:shop'],
            array_map(fn ($s) => $s['heading'] ?? $s['key'], $left)
        );
    }

    public function testAHeadingAtTheEndWithNothingUnderItGoes(): void
    {
        $left = FeatureUninstaller::withoutSources([['key' => 'section:a', 'type' => 'native'], ['type' => 'heading', 'heading' => 'X'], ['key' => 'section:b', 'type' => 'native']], ['b']);

        $this->assertSame([['key' => 'section:a', 'type' => 'native']], $left);
    }
}
