<?php

namespace site7\studio\tests\unit\services\design;

use Codeception\Test\Unit;
use site7\studio\services\design\DesignLoader;
use site7\studio\services\design\DesignPaths;

/**
 * Designs move from designs/<handle> to themes/<handle> (Site7 Engine
 * docs/25_THEMES_PLAN.md); until every site has, both paths are read.
 */
class DesignPathsTest extends Unit
{
    protected \UnitTester $tester;

    private string $root;

    protected function _before(): void
    {
        $this->root = sys_get_temp_dir() . '/design-paths-' . uniqid();
        mkdir($this->root);
    }

    protected function _after(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function design(string $dir, string $handle): void
    {
        mkdir("{$this->root}/{$dir}/{$handle}", 0777, true);
        file_put_contents("{$this->root}/{$dir}/{$handle}/design.json", json_encode(['handle' => $handle]));
    }

    public function testADesignNotYetMovedIsReadFromDesigns(): void
    {
        $this->design('designs', 'harbor');

        $this->assertSame('designs/harbor', DesignPaths::relativeDir('harbor', $this->root));
        $this->assertSame("{$this->root}/designs/harbor/templates", DesignPaths::templatesDir('harbor', $this->root));
        $this->assertTrue(DesignPaths::exists('harbor', $this->root));
    }

    public function testAMovedDesignIsReadFromThemesFirst(): void
    {
        $this->design('designs', 'harbor');
        $this->design('themes', 'harbor');

        $this->assertSame('themes/harbor', DesignPaths::relativeDir('harbor', $this->root));
        $this->assertSame("{$this->root}/themes/harbor", DesignPaths::dir('harbor', $this->root));
    }

    public function testAFolderWithoutDesignJsonIsNotADesign(): void
    {
        mkdir("{$this->root}/themes/harbor/templates", 0777, true);

        $this->assertFalse(DesignPaths::exists('harbor', $this->root));
        $this->assertSame(DesignPaths::NEW_DIR . '/harbor', DesignPaths::relativeDir('harbor', $this->root), 'an install goes to the new-design folder');
    }

    public function testTheBaseThemeIsNeverADesign(): void
    {
        $this->design('themes', 'site7');

        $this->assertSame(DesignPaths::LEGACY_DIR . '/site7', DesignPaths::relativeDir('site7', $this->root));
        $this->assertFalse(DesignPaths::exists('site7', $this->root));
        $this->assertNull(DesignLoader::validHandle('site7'), 'site7 is reserved for the base theme');
        $this->assertSame('harbor', DesignLoader::validHandle('harbor'));
    }

    public function testABaselinePathIsReadOnEitherFolder(): void
    {
        $this->assertSame('templates/_blocks/hero.twig', DesignPaths::relativeInside('designs/harbor/templates/_blocks/hero.twig', 'harbor'));
        $this->assertSame('design.json', DesignPaths::relativeInside('themes/harbor/design.json', 'harbor'));
        $this->assertNull(DesignPaths::relativeInside('themes/folio/design.json', 'harbor'));
    }

    public function testBackslashRootsAreNormalised(): void
    {
        $this->assertSame('C:/site', DesignPaths::root('C:\\site\\'));
    }

    private function meta(string $handle, array $meta): void
    {
        mkdir("{$this->root}/themes/{$handle}", 0777, true);
        file_put_contents("{$this->root}/themes/{$handle}/design.json", json_encode(['handle' => $handle] + $meta));
    }

    public function testADesignOnSite7ActivatesWhenTheBaseIsThere(): void
    {
        $this->meta('harbor', ['parent' => 'site7']);
        $this->meta('meadow', []);

        $this->assertNull(DesignPaths::parentProblem('harbor', '/base/templates', $this->root));
        $this->assertNull(DesignPaths::parentProblem('meadow', '/base/templates', $this->root), 'no parent named: site7, as before the move');
    }

    public function testAnotherParentOrAMissingBaseIsRefused(): void
    {
        $this->meta('harbor', ['parent' => 'site7']);
        $this->meta('coastal', ['parent' => 'harbor']);

        $this->assertStringContainsString("builds on 'harbor'", (string)DesignPaths::parentProblem('coastal', '/base/templates', $this->root));
        $missing = (string)DesignPaths::parentProblem('harbor', null, $this->root);
        $this->assertStringContainsString("isn't installed", $missing);
        $this->assertStringContainsString('git submodule update --init --recursive themes', $missing);
    }

    public function testTheBaseMissingAlertIsOnlyForSitesThatRequireIt(): void
    {
        file_put_contents("{$this->root}/composer.json", json_encode(['require' => ['craftcms/cms' => '5.12.5', 'site7/theme' => 'dev-main']]));
        $this->assertTrue(DesignPaths::siteRequiresBase($this->root));
        $this->assertNotNull(DesignPaths::baseMissingAlert(true, null));
        $this->assertNull(DesignPaths::baseMissingAlert(true, '/base/templates'), 'installed: no alert');

        file_put_contents("{$this->root}/composer.json", json_encode(['require' => ['craftcms/cms' => '5.12.5']]));
        $this->assertFalse(DesignPaths::siteRequiresBase($this->root));
        $this->assertNull(DesignPaths::baseMissingAlert(false, null), 'a site with every template in templates/');
    }
}
