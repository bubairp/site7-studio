<?php

namespace site7\studio\tests\unit\services\features;

use Codeception\Test\Unit;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use site7\studio\services\features\FeatureUpdater;

class FeatureUpdaterTest extends Unit
{
    protected \UnitTester $tester;

    private static function packed(array $options): array
    {
        return ProjectConfigHelper::packAssociativeArrays(['x' => $options])['x'];
    }

    private static function unpacked(array $options): array
    {
        return ProjectConfigHelper::unpackAssociativeArrays(['x' => $options])['x'];
    }

    public function testNewOptionsComeAtTheEndAndAreNeverTheDefault(): void
    {
        $site = self::packed([
            ['label' => 'Text', 'value' => 'text', 'default' => ''],
            ['label' => 'Mine', 'value' => 'mine', 'default' => '1'],
        ]);
        $package = self::packed([
            ['label' => 'Text', 'value' => 'text', 'default' => '1'],
            ['label' => 'Yes / no', 'value' => 'boolean', 'default' => '1'],
        ]);
        $r = FeatureUpdater::mergeOptions($site, $package);

        $this->assertSame(['Yes / no'], $r['added']);
        $this->assertSame([
            ['label' => 'Text', 'value' => 'text', 'default' => ''],
            ['label' => 'Mine', 'value' => 'mine', 'default' => '1'],
            ['label' => 'Yes / no', 'value' => 'boolean', 'default' => ''],
        ], self::unpacked($r['options']));
    }

    public function testOptionsTheSiteRemovedOrRenamedAreNotTouched(): void
    {
        $site = self::packed([['label' => 'My text', 'value' => 'text', 'default' => '']]);
        $r = FeatureUpdater::mergeOptions($site, self::packed([['label' => 'Text', 'value' => 'text', 'default' => '']]));

        $this->assertSame([], $r['added']);
        $this->assertSame($site, $r['options']);
    }

    private static function el(string $uid, ?string $field = null): array
    {
        return ['type' => $field ? 'craft\\fieldlayoutelements\\CustomField' : 'craft\\fieldlayoutelements\\Tip', 'uid' => $uid, 'fieldUid' => $field];
    }

    public function testNewLayoutElementsGoAfterTheOneBeforeThemAndTheSiteOrderStays(): void
    {
        $site = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('b', 'fb'), self::el('a', 'fa'), self::el('mine', 'fm')]]]]];
        $package = ['L' => ['tabs' => [
            ['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('a', 'fa'), self::el('new', 'fn'), self::el('b', 'fb'), self::el('gone', 'fx')]],
            ['uid' => 'T2', 'name' => 'SEO', 'elements' => [self::el('seo', 'fs')]],
        ]]];
        $r = FeatureUpdater::mergeLayouts($site, $package, fn (string $uid) => $uid !== 'fx');

        $this->assertSame(['new', 'seo'], array_column($r['added'], 'uid'));
        $tabs = $r['layouts']['L']['tabs'];
        $this->assertSame(['b', 'a', 'new', 'mine'], array_column($tabs[0]['elements'], 'uid'));
        $this->assertSame('SEO', $tabs[1]['name']);
        $this->assertSame(['seo'], array_column($tabs[1]['elements'], 'uid'));
    }

    public function testAFieldTheSiteHasUnderAnotherElementIsNotAddedTwice(): void
    {
        $site = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('site-a', 'fa')]]]]];
        $package = ['L' => ['tabs' => [['uid' => 'T9', 'name' => 'Content', 'elements' => [self::el('pkg-a', 'fa'), self::el('new', 'fn')]]]]];
        $r = FeatureUpdater::mergeLayouts($site, $package, fn () => true);

        // Matched by tab name; the new element goes after the site's own element for that field
        $this->assertSame(['site-a', 'new'], array_column($r['layouts']['L']['tabs'][0]['elements'], 'uid'));
    }

    public function testNothingNewLeavesTheLayoutAsItWas(): void
    {
        $site = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('a', 'fa')]]]]];
        $r = FeatureUpdater::mergeLayouts($site, $site, fn () => true);

        $this->assertSame([], $r['added']);
        $this->assertSame($site, $r['layouts']);
    }

    public function testTheSameFieldUnderAnotherHandleIsAdded(): void
    {
        $site = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Page', 'elements' => [self::el('a', 'fa'), self::el('off', 'fs') + ['handle' => 'hideFooterNewsletter']]]]]];
        $package = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Page', 'elements' => [
            self::el('a', 'fa'), self::el('hide', 'fs') + ['handle' => 'hideTitleHere'], self::el('off', 'fs') + ['handle' => 'hideFooterNewsletter'],
        ]]]]];
        $r = FeatureUpdater::mergeLayouts($site, $package, fn () => true);

        $this->assertSame(['hide'], array_column($r['added'], 'uid'));
        $this->assertSame(['a', 'hide', 'off'], array_column($r['layouts']['L']['tabs'][0]['elements'], 'uid'));
    }

    public function testSameLayoutComparesTabsOrderAndElements(): void
    {
        $a = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Page', 'elements' => [self::el('a', 'fa'), self::el('b', 'fb')]]]]];
        $sameOtherKey = ['X' => ['uid' => 'X', 'tabs' => [['uid' => 'T7', 'name' => 'Page', 'elements' => [self::el('a', 'fa'), self::el('b', 'fb')]]]]];
        $reordered = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Page', 'elements' => [self::el('b', 'fb'), self::el('a', 'fa')]]]]];
        $narrower = ['L' => ['tabs' => [['uid' => 'T1', 'name' => 'Page', 'elements' => [self::el('a', 'fa') + ['width' => 50], self::el('b', 'fb')]]]]];

        $this->assertTrue(FeatureUpdater::sameLayout($a, $sameOtherKey));
        $this->assertFalse(FeatureUpdater::sameLayout($a, $reordered));
        $this->assertFalse(FeatureUpdater::sameLayout($a, $narrower));
    }

    public function testReplaceLayoutKeepsTheSiteKeyAndLeavesOutFieldsNotHere(): void
    {
        $site = ['S' => ['tabs' => [['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('a', 'fa')]]]]];
        $package = ['P' => ['tabs' => [
            ['uid' => 'T1', 'name' => 'Page', 'elements' => [self::el('tip'), self::el('a', 'fa'), self::el('x', 'fx')]],
            ['uid' => 'T2', 'name' => 'Gone', 'elements' => [self::el('y', 'fx')]],
        ]]];
        $r = FeatureUpdater::replaceLayout($site, $package, fn (string $uid) => $uid !== 'fx');

        $this->assertSame(['S'], array_keys($r));
        $this->assertSame(['Page'], array_column($r['S']['tabs'], 'name'));
        $this->assertSame(['tip', 'a'], array_column($r['S']['tabs'][0]['elements'], 'uid'));
    }

    public function testNewLayoutKeepsTheSitesElementUidsAndItsOwnFieldsAtTheEndOfTheirTab(): void
    {
        $site = ['S' => ['tabs' => [
            ['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('mine', 'fm'), self::el('site-b', 'fb'), self::el('my-tip'), self::el('site-a', 'fa')]],
            ['uid' => 'T5', 'name' => 'Extra', 'elements' => [self::el('x', 'fx')]],
        ]]];
        $package = ['P' => ['tabs' => [
            ['uid' => 'T2', 'name' => 'Page', 'elements' => [self::el('pkg-a', 'fa')]],
            ['uid' => 'T1', 'name' => 'Content', 'elements' => [self::el('pkg-b', 'fb'), self::el('new', 'fn')]],
        ]]];
        $r = FeatureUpdater::newLayout($site, $package, fn () => true);
        $tabs = $r['layouts']['S']['tabs'];

        $this->assertSame(['mine', 'x'], array_column($r['own'], 'uid'));
        $this->assertSame(['Page', 'Content', 'Extra'], array_column($tabs, 'name'));
        $this->assertSame(['site-a'], array_column($tabs[0]['elements'], 'uid'));
        $this->assertSame(['site-b', 'new', 'mine'], array_column($tabs[1]['elements'], 'uid'));
        $this->assertSame('T5', $tabs[2]['uid']);

        $dropped = FeatureUpdater::newLayout($site, $package, fn () => true, true);
        $this->assertSame(['Page', 'Content'], array_column($dropped['layouts']['S']['tabs'], 'name'));
        $this->assertSame(['site-b', 'new'], array_column($dropped['layouts']['S']['tabs'][1]['elements'], 'uid'));
    }

    public function testNewEntryTypesAreAddedToTheSectionWhenTheyAreHere(): void
    {
        $r = FeatureUpdater::mergeTypes(['t1', ['uid' => 't2']], ['t1', 't2', 't3', 't4'], fn (string $uid) => $uid !== 't4');

        $this->assertSame(['t3'], $r['added']);
        $this->assertSame(['t1', ['uid' => 't2'], 't3'], $r['list']);
    }

    public function testChangedSettingsAreListedButMergedOnesAreNot(): void
    {
        $site = ['name' => 'Price', 'handle' => 'price', 'settings' => ['decimals' => 0, 'options' => [1], 'min' => null]];
        $package = ['name' => 'Plan price', 'handle' => 'price', 'settings' => ['decimals' => 2, 'options' => [1, 2], 'min' => null], 'searchable' => true];

        $this->assertSame(['name', 'settings.decimals', 'searchable'], FeatureUpdater::changedKeys($site, $package, ['settings.options']));
        $this->assertSame([], FeatureUpdater::changedKeys($site, $site));
    }

    public function testAnUpdateIsAvailableForANewerVersionOnly(): void
    {
        $record = ['version' => '1.0.0', 'fingerprint' => 'aaa'];

        $this->assertTrue(FeatureUpdater::available(['version' => '1.1.0', 'fingerprint' => 'bbb'], $record));
        $this->assertFalse(FeatureUpdater::available(['version' => '1.0.0', 'fingerprint' => 'aaa'], $record));
        $this->assertFalse(FeatureUpdater::available(['version' => '0.9.0', 'fingerprint' => 'ccc'], $record));
        // No record (the feature came before installs were recorded): Check for changes instead
        $this->assertFalse(FeatureUpdater::available(['version' => '1.1.0'], null));
    }

    public function testLabels(): void
    {
        $this->assertSame('Entry type “Pricing plan”', FeatureUpdater::label('entryTypes.x', ['name' => 'Pricing plan', 'handle' => 'pricingPlan']));
        $this->assertSame('Filesystem “images”', FeatureUpdater::label('fs.images', []));
    }
}
