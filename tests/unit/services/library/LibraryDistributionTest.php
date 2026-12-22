<?php

namespace site7\studio\tests\unit\services\library;

use Codeception\Test\Unit;
use site7\studio\services\library\LibraryDistribution;

class LibraryDistributionTest extends Unit
{
    protected \UnitTester $tester;

    private function catalog(): array
    {
        return [
            'design-a' => ['handle' => 'design-a', 'requires' => ['themes' => ['theme']]],
            'design-b' => ['handle' => 'design-b', 'requires' => ['themes' => ['theme']]],
            'theme' => ['handle' => 'theme', 'requires' => []],
            'unrelated' => ['handle' => 'unrelated'],
        ];
    }

    public function testADesignNeedsItsThemeOnce(): void
    {
        $closure = LibraryDistribution::closure('design-a', $this->catalog());

        $this->assertEqualsCanonicalizing(['design-a', 'theme'], $closure['handles']);
        $this->assertSame([], $closure['missing']);
    }

    public function testRequirementsMissingFromTheCatalogAreReported(): void
    {
        $catalog = $this->catalog();
        unset($catalog['theme']);

        $this->assertSame(['theme'], LibraryDistribution::closure('design-a', $catalog)['missing']);
    }

    public function testRequiresKeysThatAreNotPackagesAreIgnored(): void
    {
        $catalog = [
            'design' => ['handle' => 'design', 'requires' => ['craftVersion' => ['5.10.8.1'], 'sections' => ['hero'], 'themes' => ['theme']]],
            'theme' => ['handle' => 'theme'],
            'hero' => ['handle' => 'hero'],
        ];

        $this->assertSame(['design', 'theme'], LibraryDistribution::closure('design', $catalog)['handles']);
    }
}
