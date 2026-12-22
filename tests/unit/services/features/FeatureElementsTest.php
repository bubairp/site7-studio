<?php

namespace site7\studio\tests\unit\services\features;

use Codeception\Test\Unit;
use site7\studio\services\features\FeatureElements;

class FeatureElementsTest extends Unit
{
    protected \UnitTester $tester;

    private function options(): array
    {
        return [
            ['label' => 'Blog Posts', 'value' => 'blogs', 'default' => true],
            ['label' => 'Services', 'value' => 'services', 'default' => false],
            ['label' => 'People: Team', 'value' => 'teamMembers', 'default' => false],
            ['label' => 'Pricing Plans', 'value' => 'pricingPlans', 'default' => false],
            ['optgroup' => 'More'],
        ];
    }

    public function testTheDropdownOffersTheSectionsHere(): void
    {
        $here = fn (string $section) => in_array($section, ['services', 'people'], true);
        $values = array_column(FeatureElements::listOptions($this->options(), null, $here), 'value');
        $this->assertSame(['services', 'teamMembers'], array_values(array_filter($values)));
    }

    public function testTheValueAListHasStays(): void
    {
        $here = fn (string $section) => $section === 'services';
        $values = array_column(FeatureElements::listOptions($this->options(), 'pricingPlans', $here), 'value');
        $this->assertSame(['services', 'pricingPlans'], $values);
        // As Craft passes it: a single option value object
        $value = new \craft\fields\data\SingleOptionFieldData('Blog Posts', 'blogs', true, true);
        $this->assertContains('blogs', array_column(FeatureElements::listOptions($this->options(), $value, $here), 'value'));
    }

    public function testPeoplesTwoListsAreThePeopleSection(): void
    {
        $this->assertSame('people', FeatureElements::listSection('teamMembers'));
        $this->assertSame('people', FeatureElements::listSection('authors'));
        $this->assertSame('blogs', FeatureElements::listSection('blogs'));
    }

    /** The site's own map and the library manifests name the same elements (when the library is mounted) */
    public function testTheMapMatchesTheManifests(): void
    {
        $root = getenv('SITE7_SECTION_LIBRARY') ?: '/var/www/site7-library';
        $files = glob($root . '/features/*/manifest.json') ?: [];
        if (!$files) {
            $this->markTestSkipped('No library features here.');
        }
        $fromManifests = [];
        foreach ($files as $file) {
            $m = json_decode((string) file_get_contents($file), true);
            foreach ($m['elements'] ?? [] as $element) {
                $fromManifests[$element] = $m['handle'];
            }
        }
        $fromMap = array_map(fn ($need) => $need[0], FeatureElements::NEEDS);
        ksort($fromManifests);
        ksort($fromMap);
        $this->assertSame($fromMap, $fromManifests);
    }
}
