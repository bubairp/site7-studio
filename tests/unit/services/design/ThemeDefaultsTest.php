<?php

namespace site7\studio\tests\unit\services\design;

use Codeception\Test\Unit;
use site7\studio\services\design\ThemeDefaults;

class ThemeDefaultsTest extends Unit
{
    protected \UnitTester $tester;

    private const HARBOR = ['colours.primary' => '#2142e7', 'fonts.body' => '"Inter Variable", "Inter", system-ui, sans-serif', 'fonts.heading' => '"Inter Variable", "Inter", system-ui, sans-serif'];
    private const MEADOW = ['colours.primary' => '#22c55e', 'fonts.body' => '"Inter Variable", "Inter", system-ui, sans-serif', 'fonts.heading' => '"Josefin Sans Variable", "Josefin Sans", system-ui, sans-serif'];

    public function testEmptyThemeSettingsTakeTheNewDefaults(): void
    {
        $plan = ThemeDefaults::plan([], [], self::HARBOR);

        $this->assertSame(self::HARBOR, $plan['set']);
        $this->assertSame([], $plan['clear']);
        $this->assertSame([], $plan['kept']);
    }

    public function testValuesThatAreStillTheOldDefaultsMove(): void
    {
        $plan = ThemeDefaults::plan(self::HARBOR, self::HARBOR, self::MEADOW);

        // body is the same font in both: nothing to do for it
        $this->assertSame(['colours.primary' => '#22c55e', 'fonts.heading' => self::MEADOW['fonts.heading']], $plan['set']);
        $this->assertSame([], $plan['kept']);
    }

    public function testValuesChosenOnTheSiteAreKept(): void
    {
        $current = ['colours.primary' => '#ff0000'] + self::HARBOR;
        $plan = ThemeDefaults::plan($current, self::HARBOR, self::MEADOW);

        $this->assertSame(['colours.primary' => '#ff0000'], $plan['kept']);
        $this->assertArrayNotHasKey('colours.primary', $plan['set']);
        $this->assertArrayHasKey('fonts.heading', $plan['set']);
    }

    public function testOldDefaultsTheNewDesignDoesntNameAreEmptied(): void
    {
        // Back to the default design (no defaults): its own CSS shows again
        $plan = ThemeDefaults::plan(self::HARBOR, self::HARBOR, []);

        $this->assertSame([], $plan['set']);
        $this->assertSame(array_keys(self::HARBOR), $plan['clear']);
        $this->assertSame([], $plan['kept']);
    }

    public function testRolesNeitherDesignNamesAreLeftAlone(): void
    {
        $plan = ThemeDefaults::plan(['colours.danger' => '#ba1a1a'] + self::HARBOR, self::HARBOR, self::HARBOR);

        $this->assertSame(['set' => [], 'clear' => [], 'kept' => []], $plan);
    }

    public function testASecondRunChangesNothing(): void
    {
        // activate() applies the defaults, then the project-config listener runs the same switch again
        $first = ThemeDefaults::plan(['colours.primary' => '#ff0000'], self::HARBOR, self::MEADOW);
        $after = ['colours.primary' => '#ff0000'] + $first['set'];
        $second = ThemeDefaults::plan($after, self::HARBOR, self::MEADOW);

        $this->assertSame([], $second['set']);
        $this->assertSame([], $second['clear']);
        $this->assertSame(['colours.primary' => '#ff0000'], $second['kept']);
    }

    public function testDefaultsAreReadAndNormalised(): void
    {
        $errors = [];
        $roles = ThemeDefaults::read([
            'colours' => ['primary' => '#2142E7', 'linkHover' => '#182fa5'],
            'fonts' => ['heading' => "  \"Fraunces Variable\",\n Georgia, serif "],
        ], $errors);

        $this->assertSame([], $errors);
        $this->assertSame([
            'colours.primary' => '#2142e7',
            'colours.linkHover' => '#182fa5',
            'fonts.heading' => 'Fraunces Variable, Georgia, serif',
        ], $roles);
        $this->assertSame([], ThemeDefaults::read(null));
    }

    public function testBadDefaultsAreNamedAndLeftOut(): void
    {
        $errors = [];
        $roles = ThemeDefaults::read([
            'colours' => ['primary' => 'blue', 'accent' => '#ffffff', 'dark' => '#111827'],
            'fonts' => ['body' => 'Inter; } body { color: red'],
            'radius' => ['button' => '2px'],
        ], $errors);

        $this->assertSame(['colours.dark' => '#111827'], $roles);
        $this->assertCount(4, $errors);
        $this->assertStringContainsString('defaults.colours.primary', $errors[0]);
        $this->assertStringContainsString('unknown role "accent"', $errors[1]);
        $this->assertStringContainsString('defaults.fonts.body', $errors[2]);
        $this->assertStringContainsString('unknown group "radius"', $errors[3]);

        $errors = [];
        ThemeDefaults::read(['#2142e7'], $errors);
        $this->assertCount(1, $errors);
    }

    public function testFontListsLoseTheirQuotes(): void
    {
        // The host's dynamic CSS HTML-escapes the value: quotes would become &quot;
        $this->assertSame('Inter Variable, Inter, system-ui, sans-serif', ThemeDefaults::font('"Inter Variable", "Inter", system-ui, sans-serif'));
        $this->assertSame("Josefin Sans, sans-serif", ThemeDefaults::font("'Josefin Sans',sans-serif"));
        $this->assertSame('"M PLUS 1p", sans-serif', ThemeDefaults::font('"M PLUS 1p", sans-serif'));
        $this->assertNull(ThemeDefaults::font('Inter, , serif'));
        $this->assertNull(ThemeDefaults::font('Inter\\; x'));
    }

    public function testFontNames(): void
    {
        $this->assertSame('Inter', ThemeDefaults::fontName('"Inter Variable", "Inter", system-ui, sans-serif'));
        $this->assertSame('Josefin Sans', ThemeDefaults::fontName("'Josefin Sans Variable', system-ui"));
        $this->assertSame('Georgia', ThemeDefaults::fontName('Georgia, serif'));
    }

    public function testSummary(): void
    {
        $this->assertSame('', ThemeDefaults::summary(null, 'Harbor'));
        $this->assertSame('', ThemeDefaults::summary(['set' => [], 'clear' => [], 'kept' => []], 'Harbor'));
        $this->assertSame(
            "Theme Settings now use Meadow's primary colour, heading font; kept your body font.",
            ThemeDefaults::summary(['set' => ['colours.primary' => '#22c55e', 'fonts.heading' => 'x'], 'clear' => [], 'kept' => ['fonts.body' => 'y']], 'Meadow'),
        );
        $this->assertSame(
            "Emptied primary colour, body and heading fonts (the default design's own CSS applies).",
            ThemeDefaults::summary(['set' => [], 'clear' => ['colours.primary', 'fonts.body', 'fonts.heading'], 'kept' => []], 'The default design'),
        );
    }

    public function testDesignJsonDefaultsAreFound(): void
    {
        $root = sys_get_temp_dir() . '/theme-defaults-test-' . uniqid();
        mkdir("{$root}/themes/harbor", 0777, true);
        file_put_contents("{$root}/themes/harbor/design.json", json_encode(['handle' => 'harbor', 'parent' => 'site7', 'defaults' => ['colours' => ['primary' => '#2142e7']]]));
        try {
            $this->assertSame(['colours.primary' => '#2142e7'], ThemeDefaults::forDesign('harbor', $root));
            $this->assertSame([], ThemeDefaults::forDesign(null, $root));
            $this->assertSame([], ThemeDefaults::forDesign('missing', $root));
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }
}
