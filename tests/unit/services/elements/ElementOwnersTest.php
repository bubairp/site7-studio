<?php

namespace site7\studio\tests\unit\services\elements;

use Codeception\Test\Unit;
use site7\studio\services\elements\ElementOwners;
use site7\studio\services\sections\PackageUsage;

class ElementOwnersTest extends Unit
{
    protected \UnitTester $tester;

    public function testNestedEntriesWalkUpToTheirPage(): void
    {
        // element 5 in column 4 in container 3 on page 1; inner-section element 9 → 8 → 7 → 6 → 4
        $parentOf = [5 => 4, 4 => 3, 3 => 1, 9 => 8, 8 => 7, 7 => 6, 6 => 4, 20 => 2];

        $this->assertSame([5 => 1, 9 => 1, 20 => 2, 1 => 1], ElementOwners::resolveRoots([5, 9, 20, 1], $parentOf));
    }

    public function testALoopStops(): void
    {
        $roots = ElementOwners::resolveRoots([1], [1 => 2, 2 => 1]);

        $this->assertSame([1 => 2], $roots);
    }

    public function testCountByPage(): void
    {
        $this->assertSame([1 => 3, 2 => 1], ElementOwners::countByRoot([5, 9, 10, 20], [5 => 1, 9 => 1, 10 => 1, 20 => 2]));
    }

    public function testLivePagesFirstThenMostUses(): void
    {
        $rows = ElementOwners::sortRows([
            ['title' => 'Old', 'count' => 9, 'revision' => true],
            ['title' => 'Draft', 'count' => 8, 'draft' => true],
            ['title' => 'about', 'count' => 2],
            ['title' => 'Home', 'count' => 5],
            ['title' => 'Blog', 'count' => 2],
        ]);

        $this->assertSame(['Home', 'about', 'Blog', 'Draft', 'Old'], array_column($rows, 'title'));
    }

    public function testLabels(): void
    {
        $this->assertSame('Home', ElementOwners::label(['title' => 'Home']));
        $this->assertSame('Home (draft)', ElementOwners::label(['title' => 'Home', 'draft' => true]));
        $this->assertSame('Home (revision)', ElementOwners::label(['title' => 'Home', 'revision' => true]));
        $this->assertSame('Untitled', ElementOwners::label(['title' => '  ']));
    }

    public function testSummaryNamesEachOnceAndCaps(): void
    {
        $this->assertSame('A, B', ElementOwners::summary(['A', 'B', 'A']));
        $this->assertSame('A, B and 2 more', ElementOwners::summary(['A', 'B', 'C', 'D'], 2));
        $this->assertSame('', ElementOwners::summary([]));
    }

    public function testUsedOnLeavesRevisionsOut(): void
    {
        $labels = PackageUsage::labels([
            ['title' => 'Old', 'revision' => true],
            ['title' => 'Contact', 'draft' => true],
            ['title' => 'Home'],
            ['title' => 'Home'],
        ]);

        $this->assertSame(['Home', 'Contact (draft)'], $labels);
        $this->assertSame('Not removed. Used on: Home, Contact (draft)', PackageUsage::refusal($labels));
    }
}
