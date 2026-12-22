<?php

namespace site7\studio\tests\unit\services\features;

use Codeception\Test\Unit;
use site7\studio\services\features\FeatureInstaller;

class FeatureInstallerTest extends Unit
{
    protected \UnitTester $tester;

    private const BLOGS = '11111111-1111-1111-1111-111111111111';
    private const CATS = '22222222-2222-2222-2222-222222222222';
    private const PAGES = '33333333-3333-3333-3333-333333333333';

    /**
     * A blog package: posts 10 and 11 (11 has nested block 12, 12 shows picture 50), category 20, list page 30
     * (nested block 31, which shows picture 51), and picture 52 nothing in the package uses.
     */
    private function content(): array
    {
        $entry = fn (int $id, ?string $section, ?int $owner = null) => ['id' => $id, 'sectionId' => $section ? '@uid:' . $section : null, 'primaryOwnerId' => $owner];

        return [
            'entries' => [
                $entry(10, self::BLOGS), $entry(11, self::BLOGS), $entry(12, null, 11),
                $entry(20, self::CATS), $entry(30, self::PAGES), $entry(31, null, 30),
            ],
            'elements' => array_map(fn ($id) => ['id' => $id], [10, 11, 12, 20, 30, 31, 50, 51, 52]),
            'elements_sites' => [['elementId' => 30, 'slug' => 'blogs'], ['elementId' => 10, 'slug' => 'blogs']],
            'elements_owners' => [['elementId' => 12, 'ownerId' => 11], ['elementId' => 31, 'ownerId' => 30]],
            'relations' => [['sourceId' => 12, 'targetId' => 50], ['sourceId' => 31, 'targetId' => 51], ['sourceId' => 10, 'targetId' => 20], ['sourceId' => 10, 'targetId' => 999]],
            'assets' => [['id' => 50], ['id' => 51], ['id' => 52]],
        ];
    }

    public function testTopEntriesAreTheFeatureSectionsOnly(): void
    {
        $ids = FeatureInstaller::topEntryIds($this->content(), [self::BLOGS, self::CATS]);
        sort($ids);
        $this->assertSame([10, 11, 20], $ids);
    }

    public function testTheListPageIsOutsideTheFeatureSections(): void
    {
        // Post 10 has the slug "blogs" too: the page is the one in another section
        $this->assertSame(30, FeatureInstaller::pageRow($this->content(), 'blogs', [self::BLOGS, self::CATS])['id']);
        $this->assertNull(FeatureInstaller::pageRow($this->content(), 'nope', [self::BLOGS]));
        $this->assertNull(FeatureInstaller::pageRow($this->content(), '', [self::BLOGS]));
    }

    public function testWithoutSamplesOnlyTheListPageAndWhatItShows(): void
    {
        $this->assertSame([30, 31, 51], FeatureInstaller::withOwnedAndRelated($this->content(), [30]));
    }

    public function testWithSamplesNestedEntriesPicturesAndCategoriesComeAlong(): void
    {
        // 999 is outside the package (a link to another feature): left out; picture 52 is used by nothing here
        $ids = FeatureInstaller::withOwnedAndRelated($this->content(), [10, 11, 20, 30]);
        $this->assertSame([10, 11, 12, 20, 30, 31, 50, 51], $ids);
    }

    public function testSectionsGoUnderTheirHeading(): void
    {
        $sources = [
            ['key' => '*', 'type' => 'native'],
            ['heading' => 'Content', 'type' => 'heading'],
            ['key' => 'section:services', 'type' => 'native'],
            ['heading' => 'Categories', 'type' => 'heading'],
            ['key' => 'section:old', 'type' => 'native'],
            ['heading' => 'Builder', 'type' => 'heading'],
        ];
        $out = FeatureInstaller::withSources($sources, ['blogs' => 'Content', 'cats' => 'Categories', 'reviews' => 'Reviews']);
        $keys = array_map(fn ($s) => $s['key'] ?? '[' . $s['heading'] . ']', $out);
        $this->assertSame(['*', '[Content]', 'section:services', 'section:blogs', '[Categories]', 'section:old', 'section:cats', '[Builder]', '[Reviews]', 'section:reviews'], $keys);
    }

    public function testASectionListedAlreadyIsMovedNotDoubled(): void
    {
        $sources = [
            ['heading' => 'Content', 'type' => 'heading'],
            ['heading' => 'Categories', 'type' => 'heading'],
            ['key' => 'section:blogs', 'type' => 'native', 'tableAttributes' => ['status']],
        ];
        $out = FeatureInstaller::withSources($sources, ['blogs' => 'Content']);
        $this->assertSame(['Content', 'section:blogs', 'Categories'], array_map(fn ($s) => $s['key'] ?? $s['heading'], $out));
        $this->assertSame(['status'], $out[1]['tableAttributes']);
    }
}
