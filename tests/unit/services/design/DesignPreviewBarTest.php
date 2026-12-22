<?php

namespace site7\studio\tests\unit\services\design;

use Codeception\Test\Unit;
use site7\studio\services\design\DesignPreviewBar;

class DesignPreviewBarTest extends Unit
{
    protected \UnitTester $tester;

    public function testTheBarForAGuestHasOnlyExit(): void
    {
        $html = DesignPreviewBar::html('Harbor <x>', null, '/about?site7Design=exit');

        $this->assertStringContainsString('role="region"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('<strong>Harbor &lt;x&gt;</strong>', $html, 'the name is escaped');
        $this->assertStringContainsString('href="/about?site7Design=exit"', $html);
        $this->assertStringNotContainsString('Activate', $html);
    }

    public function testActivateForSomeoneWhoMayActivate(): void
    {
        $html = DesignPreviewBar::html('Harbor', '/admin/site7-studio/appearance', '/?site7Design=exit');

        $this->assertMatchesRegularExpression('#<a [^>]*href="/admin/site7-studio/appearance">Activate</a>.*Exit</a>#', $html);
    }

    public function testInjectedRightAfterBody(): void
    {
        $page = '<html><head></head><body class="home">$1 <p>Hi</p></body></html>';
        $out = DesignPreviewBar::inject($page, '<div class="site7-design-preview">$0 \\1</div>');

        $this->assertSame('<html><head></head><body class="home"><div class="site7-design-preview">$0 \\1</div>$1 <p>Hi</p></body></html>', $out, 'dollar signs and backslashes stay as they are');
        $this->assertSame($out, DesignPreviewBar::inject($out, '<div class="site7-design-preview">again</div>'), 'once');
        $this->assertSame('{"a":1}', DesignPreviewBar::inject('{"a":1}', '<div class="site7-design-preview"></div>'), 'no <body>: unchanged');
    }
}
