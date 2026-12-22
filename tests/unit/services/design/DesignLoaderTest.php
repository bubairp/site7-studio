<?php

namespace site7\studio\tests\unit\services\design;

use Codeception\Test\Unit;
use site7\studio\services\design\DesignLoader;

class DesignLoaderTest extends Unit
{
    protected \UnitTester $tester;

    protected function _before(): void
    {
        // Craft's Security service signs with the app's key; Yii's base class with a fixed one.
        \Craft::$app = new class {
            public function getSecurity(): object
            {
                return new class {
                    private \yii\base\Security $security;
                    public function __construct() { $this->security = new \yii\base\Security(); }
                    public function hashData(string $data): string { return $this->security->hashData($data, 'test-key'); }
                    public function validateData(string $data): string|false { return $this->security->validateData($data, 'test-key'); }
                };
            }
        };
    }

    protected function _after(): void
    {
        \Craft::$app = null;
    }

    public function testTheSettingPicksTheDesign(): void
    {
        $this->assertSame(['canopy', false], DesignLoader::resolve(null, null, false, 'canopy'));
        $this->assertSame([null, false], DesignLoader::resolve(null, null, false, null), 'no setting: the default design');
        $this->assertSame([null, false], DesignLoader::resolve(null, null, false, 'default'), '"default" is the site\'s own templates');
    }

    public function testQueryPreviewOnlyInDevMode(): void
    {
        $this->assertSame(['canopy', true], DesignLoader::resolve(null, 'canopy', true, null));
        $this->assertSame([null, false], DesignLoader::resolve(null, 'canopy', false, null), 'ignored outside Dev Mode');
        $this->assertSame(['canopy', true], DesignLoader::resolve(null, 'canopy', true, 'other'), 'preview wins over the setting');
        $this->assertSame([null, true], DesignLoader::resolve(null, 'default', true, 'harbor'), '?design=default previews the default over an active design');
        $this->assertSame(['harbor', false], DesignLoader::resolve(null, 'default', false, 'harbor'), '...only in Dev Mode');
    }

    /** Harbor showed the payment plugin's bare pages instead of the site's own templates/payment-gateway/ */
    public function testTheSitesOwnTemplatesWinOverAPluginRootWhileADesignIsActive(): void
    {
        $base = sys_get_temp_dir() . '/s7-roots-' . uniqid();
        mkdir("{$base}/payment-gateway", 0777, true);

        $roots = DesignLoader::siteRootsFirst(['payment-gateway' => '/plugins/pay/templates', 'other-plugin' => ['/plugins/other']], $base);

        $this->assertSame(["{$base}/payment-gateway", '/plugins/pay/templates'], $roots['payment-gateway'], 'the site folder goes first');
        $this->assertSame(['/plugins/other'], $roots['other-plugin'], 'no site folder: the plugin root is untouched');
        $this->assertSame([$base], $roots[''], 'the site templates are the catch-all root');
        rmdir("{$base}/payment-gateway");
        rmdir($base);
    }

    /** The theme package is the last root: the site's templates/ and then the theme, both ahead of a plugin root */
    public function testTheThemePackageComesAfterTheSitesTemplates(): void
    {
        $tmp = sys_get_temp_dir() . '/s7-roots-' . uniqid();
        $site = "{$tmp}/templates";
        $theme = "{$tmp}/vendor/site7/theme/templates";
        mkdir("{$site}/payment-gateway", 0777, true);
        mkdir("{$theme}/payment-gateway", 0777, true);
        mkdir("{$theme}/search", 0777, true);

        $roots = DesignLoader::siteRootsFirst(['payment-gateway' => '/plugins/pay/templates', 'search' => '/plugins/search', '' => ['/plugins/any']], [$site, $theme]);

        $this->assertSame(["{$site}/payment-gateway", "{$theme}/payment-gateway", '/plugins/pay/templates'], $roots['payment-gateway']);
        $this->assertSame(["{$theme}/search", '/plugins/search'], $roots['search'], 'only the theme has the folder');
        $this->assertSame(['/plugins/any', $site, $theme], $roots[''], 'catch-all: the site, then the theme');

        $noDesign = DesignLoader::siteRootsFirst(['payment-gateway' => '/plugins/pay/templates'], [$theme]);
        $this->assertSame(["{$theme}/payment-gateway", '/plugins/pay/templates'], $noDesign['payment-gateway'], 'without a design Craft checks templates/ itself; the theme still beats the plugin');
        $this->assertSame([$theme], $noDesign['']);

        foreach (["{$site}/payment-gateway", "{$theme}/payment-gateway", "{$theme}/search", $theme, "{$tmp}/vendor/site7/theme", "{$tmp}/vendor/site7", "{$tmp}/vendor", $site, $tmp] as $dir) {
            rmdir($dir);
        }
    }

    public function testASignedPreviewWinsEverywhere(): void
    {
        $this->assertSame(['canopy', true], DesignLoader::resolve('canopy', 'other', true, 'third'));
        $this->assertSame(['canopy', true], DesignLoader::resolve('canopy', null, false, null), 'works without Dev Mode');
    }

    public function testOnlyPlainHandlesAreDesigns(): void
    {
        foreach (['../etc', 'Canopy', '-x', 'a/b', 'a b', '', str_repeat('a', 65), ['canopy'], 7] as $bad) {
            $this->assertNull(DesignLoader::validHandle($bad), json_encode($bad));
        }
        $this->assertSame('design-2', DesignLoader::validHandle('design-2'));
    }

    public function testPreviewTokenRoundTripAndExpiry(): void
    {
        $url = DesignLoader::previewUrl('canopy', 60, 'https://example.test/about');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $token = $query[DesignLoader::PREVIEW_PARAM];

        $this->assertSame('canopy', DesignLoader::previewHandle($token));
        $this->assertNull(DesignLoader::previewHandle($token, time() + 61), 'expired');
        $this->assertNull(DesignLoader::previewHandle(substr($token, 0, -2) . 'xx'), 'tampered');
        $this->assertNull(DesignLoader::previewHandle(null));
    }

    public function testPreviewPayloadCarriesTheExpiry(): void
    {
        $url = DesignLoader::previewUrl('canopy', 60, 'https://example.test/');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $payload = DesignLoader::previewPayload($query[DesignLoader::PREVIEW_PARAM]);

        $this->assertSame('canopy', $payload['handle']);
        $this->assertEqualsWithDelta(time() + 60, $payload['exp'], 2);
        $this->assertNull(DesignLoader::previewPayload(DesignLoader::PREVIEW_EXIT), '"exit" is not a token');
    }

    public function testALinkSetsTheCookie(): void
    {
        $p = ['handle' => 'canopy', 'exp' => 2000];
        $this->assertSame(
            ['handle' => 'canopy', 'token' => 'T1', 'exp' => 2000, 'cookie' => 'set', 'exit' => false],
            DesignLoader::previewChoice('T1', $p, null, null),
        );
        $this->assertSame('set', DesignLoader::previewChoice('T1', $p, 'T0', ['handle' => 'other', 'exp' => 9])['cookie'], 'a new link replaces an older preview');
        $this->assertSame('canopy', DesignLoader::previewChoice('T1', $p, 'T0', ['handle' => 'other', 'exp' => 9])['handle'], 'the link wins over the cookie');
        $this->assertNull(DesignLoader::previewChoice('T1', $p, 'T1', $p)['cookie'], 'the same token: the cookie is left alone');
    }

    public function testTheCookieKeepsThePreviewOnOtherPages(): void
    {
        $c = ['handle' => 'canopy', 'exp' => 2000];
        $this->assertSame(
            ['handle' => 'canopy', 'token' => 'T1', 'exp' => 2000, 'cookie' => null, 'exit' => false],
            DesignLoader::previewChoice(null, null, 'T1', $c),
        );
        $this->assertSame('canopy', DesignLoader::previewChoice('expired-or-forged', null, 'T1', $c)['handle'], 'a bad link falls back to the cookie');
    }

    public function testAnInvalidCookieIsCleared(): void
    {
        $this->assertSame(
            ['handle' => null, 'token' => null, 'exp' => null, 'cookie' => 'clear', 'exit' => false],
            DesignLoader::previewChoice(null, null, 'old-token', null),
        );
        $this->assertSame(
            ['handle' => null, 'token' => null, 'exp' => null, 'cookie' => null, 'exit' => false],
            DesignLoader::previewChoice(null, null, null, null),
            'no link, no cookie: nothing',
        );
        $this->assertNull(DesignLoader::previewChoice(null, null, '', null)['cookie']);
    }

    public function testExitClearsTheCookieAndRedirects(): void
    {
        $c = ['handle' => 'canopy', 'exp' => 2000];
        $this->assertSame(
            ['handle' => null, 'token' => null, 'exp' => null, 'cookie' => 'clear', 'exit' => true],
            DesignLoader::previewChoice('exit', null, 'T1', $c),
        );
        $this->assertSame(['cookie' => null, 'exit' => true], array_intersect_key(DesignLoader::previewChoice('exit', null, null, null), ['cookie' => 0, 'exit' => 0]), 'no cookie: only the redirect');
    }

    public function testUrlWithoutTheParameter(): void
    {
        $this->assertSame('/about', DesignLoader::urlWithout('/about?site7Design=abc', 'site7Design'));
        $this->assertSame('/about?a=1&b=2', DesignLoader::urlWithout('/about?a=1&site7Design=exit&b=2', 'site7Design'));
        $this->assertSame('/about?a=1#top', DesignLoader::urlWithout('/about?a=1&site7Design=x#top', 'site7Design'));
        $this->assertSame('/about', DesignLoader::urlWithout('/about', 'site7Design'));
        $this->assertSame('/?site7DesignX=1', DesignLoader::urlWithout('/?site7DesignX=1', 'site7Design'), 'only that name');
    }

    public function testExitUrl(): void
    {
        $this->assertSame('/about?site7Design=exit', DesignLoader::exitUrl('/about?site7Design=abc'));
        $this->assertSame('/about?a=1&site7Design=exit#x', DesignLoader::exitUrl('/about?a=1#x'));
    }
}
