<?php

namespace site7\studio\tests\unit\services\features;

use Codeception\Test\Unit;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureStatus;

class FeatureCatalogTest extends Unit
{
    protected \UnitTester $tester;

    private string $root;

    protected function _before(): void
    {
        $this->root = sys_get_temp_dir() . '/site7-features-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/' . FeatureCatalog::FOLDER, 0777, true);
    }

    protected function _after(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    private function manifest(string $handle, array $over = []): array
    {
        return array_merge([
            'format' => 1,
            'type' => 'feature',
            'handle' => $handle,
            'version' => '1.0.0',
            'title' => ucfirst($handle),
            'description' => 'Test',
            'sections' => [['handle' => $handle . 'Posts', 'heading' => 'Content']],
            'uses' => [],
            'listPage' => ['slug' => $handle, 'title' => ucfirst($handle)],
            'menu' => null,
            'entryTemplates' => [],
            'elements' => [],
        ], $over);
    }

    private function put(string $folder, array|string $manifest): void
    {
        $dir = $this->root . '/' . FeatureCatalog::FOLDER . '/' . $folder;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/manifest.json', is_string($manifest) ? $manifest : json_encode($manifest));
    }

    public function testAGoodManifestHasNoErrors(): void
    {
        $this->assertSame([], FeatureCatalog::check($this->manifest('blog', [
            'uses' => ['people'],
            'entryTemplates' => ['blog-post'],
            'elements' => ['elAuthorBox'],
            'menu' => ['label' => 'Blog', 'url' => 'blogs'],
        ]), 'blog'));
    }

    public function testABadManifestSaysWhatIsWrong(): void
    {
        $errors = FeatureCatalog::check([
            'format' => 2,
            'type' => 'section',
            'handle' => 'other',
            'version' => '1.0',
            'sections' => [['handle' => 'Bad Handle'], ['handle' => 'posts', 'heading' => 'Somewhere'], ['handle' => 'posts', 'heading' => 'Content']],
            'uses' => ['blog'],
            'elements' => ['heading'],
            'listPage' => ['slug' => 'Not A Slug'],
        ], 'blog');

        $text = implode("\n", $errors);
        foreach (['format must be 1', 'type must be "feature"', 'handle must be the folder name', 'version must look like',
            'title is missing', 'sections[0] needs a section handle', 'Section "posts" needs a heading', 'Section "posts" is listed twice',
            'A feature cannot use itself', '"heading" is not an element handle', 'listPage must be null'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
    }

    public function testAllListsFeaturesByTitleWithTheirErrors(): void
    {
        $this->put('shop', $this->manifest('shop', ['title' => 'Shop']));
        $this->put('blog', $this->manifest('blog', ['title' => 'Blog', 'uses' => ['people']]));
        $this->put('broken', '{not json');
        mkdir($this->root . '/' . FeatureCatalog::FOLDER . '/empty');

        $all = FeatureCatalog::all($this->root);
        $this->assertSame(['Blog', 'broken', 'empty', 'Shop'], array_map(fn ($f) => $f['manifest']['title'] ?? $f['handle'], $all));

        $by = array_column($all, null, 'handle');
        $this->assertSame(['Uses "people", which is not a feature in the library.'], $by['blog']['errors']);
        $this->assertSame([], $by['shop']['errors']);
        $this->assertSame(['manifest.json is not valid JSON.'], $by['broken']['errors']);
        $this->assertSame(['manifest.json is missing.'], $by['empty']['errors']);
    }

    public function testASectionBelongsToOneFeature(): void
    {
        $this->put('people', $this->manifest('people', ['sections' => [['handle' => 'people', 'heading' => 'Content']]]));
        $this->put('team', $this->manifest('team', ['sections' => [['handle' => 'people', 'heading' => 'Content']]]));

        $by = array_column(FeatureCatalog::all($this->root), null, 'handle');
        $this->assertSame([], $by['people']['errors']);
        $this->assertSame(['Section "people" is in "people" too.'], $by['team']['errors']);
    }

    public function testFindAndSectionHandles(): void
    {
        $this->put('blog', $this->manifest('blog', ['sections' => [
            ['handle' => 'blogs', 'heading' => 'Content'],
            ['handle' => 'blogCategories', 'heading' => 'Categories'],
        ]]));

        $blog = FeatureCatalog::find('blog', $this->root);
        $this->assertSame(['blogs', 'blogCategories'], FeatureCatalog::sectionHandles($blog['manifest']));
        $this->assertNull(FeatureCatalog::find('shop', $this->root));
        $this->assertSame([], FeatureCatalog::all($this->root . '/nowhere'));
    }

    public function testStateFromTheSectionsThatAreHere(): void
    {
        $this->assertSame(FeatureStatus::INSTALLED, FeatureStatus::state(3, 3));
        $this->assertSame(FeatureStatus::PARTLY, FeatureStatus::state(1, 3));
        $this->assertSame(FeatureStatus::NONE, FeatureStatus::state(0, 3));
        $this->assertSame(FeatureStatus::NONE, FeatureStatus::state(0, 0));
    }
}
