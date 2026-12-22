<?php

namespace site7\studio\tests\unit\services\features;

use Codeception\Test\Unit;
use site7\studio\services\features\FeatureBuilder;
use site7\studio\services\features\FeatureSchema;

class FeatureSchemaTest extends Unit
{
    protected \UnitTester $tester;

    private const BLOGS = '11111111-1111-1111-1111-111111111111';
    private const PAGES = '22222222-2222-2222-2222-222222222222';
    private const PEOPLE = '33333333-3333-3333-3333-333333333333';
    private const POST = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    private const PAGE = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
    private const PERSON = 'cccccccc-cccc-cccc-cccc-cccccccccccc';
    private const IMAGE = 'dddddddd-dddd-dddd-dddd-dddddddddddd';
    private const AUTHOR = 'eeeeeeee-eeee-eeee-eeee-eeeeeeeeeeee';
    private const CATS = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
    private const BUILDER = '99999999-9999-9999-9999-999999999999';
    private const ELEMENT = '88888888-8888-8888-8888-888888888888';

    /** Blogs (post: image, author → People, categories), Pages (page: image, builder → element), People (person: image) */
    private function schema(): array
    {
        $item = fn (string $path, string $handle, array $config = []) => ['path' => $path, 'handle' => $handle, 'config' => ['handle' => $handle] + $config];

        return [
            'pageBuilderField' => self::BUILDER,
            'items' => [
                $item('fields.' . self::IMAGE, 'image'),
                $item('fields.' . self::AUTHOR, 'postAuthor', ['settings' => ['sources' => ['section:' . self::PEOPLE]]]),
                $item('fields.' . self::CATS, 'blogCategories'),
                $item('entryTypes.' . self::ELEMENT, 'elHeading', ['fieldLayouts' => ['x' => ['fieldUid' => self::IMAGE]]]),
                $item('fields.' . self::BUILDER, 'pageBuilder', ['settings' => ['entryTypes' => [self::ELEMENT]]]),
                $item('entryTypes.' . self::POST, 'blogPost', ['fieldLayouts' => ['x' => ['a' => self::IMAGE, 'b' => self::AUTHOR, 'c' => self::CATS]]]),
                $item('entryTypes.' . self::PAGE, 'page', ['fieldLayouts' => ['x' => ['a' => self::IMAGE, 'b' => self::BUILDER]]]),
                $item('entryTypes.' . self::PERSON, 'person', ['fieldLayouts' => ['x' => ['a' => self::IMAGE]]]),
                $item('sections.' . self::BLOGS, 'blogs', ['entryTypes' => [self::POST]]),
                $item('sections.' . self::PAGES, 'standardPages', ['entryTypes' => [self::PAGE]]),
                $item('sections.' . self::PEOPLE, 'people', ['entryTypes' => [self::PERSON]]),
            ],
        ];
    }

    public function testAFeatureOwnsWhatOnlyItUses(): void
    {
        $split = FeatureSchema::split($this->schema(), ['blogs']);

        $this->assertSame(['postAuthor', 'blogCategories', 'blogPost', 'blogs'], array_column($split['own'], 'handle'));
        // The Image field is shared (pages and people use it); the People section a field may link to is not taken
        $this->assertSame(['image'], array_column($split['needs'], 'handle'));
        $this->assertSame([], $split['missing']);
    }

    public function testThePageBuildersPartsAreTheBaseThemes(): void
    {
        $schema = $this->schema();
        // Only Pages are outside: without the page builder's field as base, the element would still be shared
        $split = FeatureSchema::split($schema, ['standardPages']);
        $this->assertSame(['page', 'standardPages'], array_column($split['own'], 'handle'));
        $this->assertEqualsCanonicalizing(['image', 'pageBuilder', 'elHeading'], array_column($split['needs'], 'handle'));
    }

    public function testMissingSectionsAreSaid(): void
    {
        $split = FeatureSchema::split($this->schema(), ['blogs', 'shop']);
        $this->assertSame(['shop'], $split['missing']);
    }

    public function testTheFingerprintFollowsTheSchemaAndTheContentNotTheirTimes(): void
    {
        $dir = sys_get_temp_dir() . '/site7-fp-' . bin2hex(random_bytes(4));
        mkdir("$dir/content/tables", 0777, true);
        $row = fn (string $title, string $date) => json_encode([['id' => 1, 'elementId' => 7, 'siteId' => 1, 'title' => $title, 'slug' => 'a', 'content' => null, 'dateUpdated' => $date]]);
        file_put_contents("$dir/schema.json", json_encode(['items' => [['path' => 'sections.x', 'handle' => 'x', 'config' => []]], 'needs' => []]));
        file_put_contents("$dir/content/tables/elements_sites.json", $row('Hello', '2026-01-01'));
        $first = FeatureBuilder::fingerprint($dir);

        file_put_contents("$dir/content/tables/elements_sites.json", $row('Hello', '2026-12-22'));
        $this->assertSame($first, FeatureBuilder::fingerprint($dir), 'a new timestamp is no change');

        file_put_contents("$dir/content/tables/elements_sites.json", $row('Hello there', '2026-12-22'));
        $this->assertNotSame($first, FeatureBuilder::fingerprint($dir), 'new words are a change');

        FeatureBuilder::removeDir($dir);
        $this->assertDirectoryDoesNotExist($dir);
    }
}
