<?php

namespace site7\studio\tests\unit\services\theme;

use Codeception\Test\Unit;
use site7\studio\services\theme\ThemeFeatures;

class ThemeFeaturesTest extends Unit
{
    protected \UnitTester $tester;

    private const BLOGS = '11111111-1111-1111-1111-111111111111';
    private const PAGES = '22222222-2222-2222-2222-222222222222';
    private const SHOP = '33333333-3333-3333-3333-333333333333';
    private const POST = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    private const PAGE = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
    private const PRODUCT = 'cccccccc-cccc-cccc-cccc-cccccccccccc';
    private const IMAGE = 'dddddddd-dddd-dddd-dddd-dddddddddddd';
    private const REVIEWS = 'eeeeeeee-eeee-eeee-eeee-eeeeeeeeeeee';
    private const CATS = 'ffffffff-ffff-ffff-ffff-ffffffffffff';

    /** Pages (page: image), Blogs (post: image, reviews, categories), Shop (product: image, reviews) */
    private function schema(): array
    {
        $item = fn (string $path, string $handle, array $config = []) => ['path' => $path, 'handle' => $handle, 'config' => ['handle' => $handle] + $config];

        return [
            'items' => [
                $item('fields.' . self::IMAGE, 'image'),
                $item('fields.' . self::REVIEWS, 'reviews'),
                $item('fields.' . self::CATS, 'blogCategories'),
                $item('entryTypes.' . self::POST, 'blogPost', ['fieldLayouts' => ['x' => ['a' => self::IMAGE, 'b' => self::REVIEWS, 'c' => self::CATS]]]),
                $item('entryTypes.' . self::PAGE, 'page', ['fieldLayouts' => ['x' => ['a' => self::IMAGE]]]),
                $item('entryTypes.' . self::PRODUCT, 'product', ['fieldLayouts' => ['x' => ['a' => self::IMAGE, 'b' => self::REVIEWS]]]),
                $item('sections.' . self::BLOGS, 'blogs', ['entryTypes' => [self::POST]]),
                $item('sections.' . self::PAGES, 'standardPages', ['entryTypes' => [self::PAGE]]),
                $item('sections.' . self::SHOP, 'products', ['entryTypes' => [self::PRODUCT]]),
            ],
        ];
    }

    public function testEachFeaturesOwnPartsLeaveAndSharedOnesStay(): void
    {
        $r = ThemeFeatures::withoutFeatureItems($this->schema(), ['blog' => ['blogs'], 'shop' => ['products']]);

        // The Reviews field is in Blog and Shop: neither owns it, so it stays for both to "need"
        $this->assertSame(['image', 'reviews', 'page', 'standardPages'], array_column($r['schema']['items'], 'handle'));
        $this->assertEqualsCanonicalizing(
            ['fields.' . self::CATS, 'entryTypes.' . self::POST, 'sections.' . self::BLOGS, 'entryTypes.' . self::PRODUCT, 'sections.' . self::SHOP],
            $r['dropped']
        );
    }

    public function testWithoutFeaturesTheSchemaStaysWhole(): void
    {
        $r = ThemeFeatures::withoutFeatureItems($this->schema(), []);

        $this->assertCount(9, $r['schema']['items']);
        $this->assertSame([], $r['dropped']);
    }

    public function testFeatureContentIsItsEntriesWithWhatTheyHoldAndUse(): void
    {
        $dir = sys_get_temp_dir() . '/site7-tf-' . bin2hex(random_bytes(4));
        mkdir("$dir/content/tables", 0777, true);
        $put = fn (string $table, array $rows) => file_put_contents("$dir/content/tables/$table.json", json_encode($rows));
        // Header 1 (a settings single), testimonial 10 with nested 11 showing picture 50; picture 51 is the header's
        $put('entries', [
            ['id' => 1, 'sectionId' => '@uid:' . self::PAGES, 'primaryOwnerId' => null],
            ['id' => 10, 'sectionId' => '@uid:' . self::BLOGS, 'primaryOwnerId' => null],
            ['id' => 11, 'sectionId' => null, 'primaryOwnerId' => 10],
        ]);
        $put('elements', array_map(fn ($id) => ['id' => $id], [1, 10, 11, 50, 51]));
        $put('elements_owners', [['elementId' => 11, 'ownerId' => 10]]);
        $put('relations', [['sourceId' => 11, 'targetId' => 50], ['sourceId' => 1, 'targetId' => 51]]);

        $this->assertSame([10, 11, 50], ThemeFeatures::contentIds($dir, [self::BLOGS]));
        $this->assertSame([], ThemeFeatures::contentIds($dir, []));
    }
}
