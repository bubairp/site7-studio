<?php

namespace site7\studio\tests\unit\services\library;

use Codeception\Test\Unit;
use site7\studio\migrations\Install;
use site7\studio\migrations\m261222_120000_drop_old_package_system_tables;
use site7\studio\services\library\TrackingSnapshot;

class TrackingSnapshotTest extends Unit
{
    protected \UnitTester $tester;

    public function testCommerceSettingsNeverGoIntoTheSnapshot(): void
    {
        $kept = TrackingSnapshot::filterSettings([
            'matrixFieldUid' => 'abc',
            'libraryPath' => '@root/library',
            'packageCategories' => ['Header'],
            'commerceApiKey' => 'secret',
            'commerceApiEndpoint' => 'https://c24.test',
            'commerceStoreIdentifier' => 'store',
            'commerceOfflineFeatures' => ['x'],
            'defaultPackage' => 'pro',
        ]);

        $this->assertSame(['matrixFieldUid', 'libraryPath', 'packageCategories'], array_keys($kept));
    }

    public function testLicenceColumnsAndSessionsAreExcluded(): void
    {
        $this->assertContains('entitlementRemovableOn', TrackingSnapshot::EXCLUDED_PACKAGE_COLUMNS);
        $this->assertContains('verifiedPricingType', TrackingSnapshot::EXCLUDED_PACKAGE_COLUMNS);
        foreach (TrackingSnapshot::EXCLUDED_TABLES as $table) {
            $this->assertArrayNotHasKey($table, TrackingSnapshot::TABLES);
        }
    }

    public function testParentsAreRestoredBeforeTheRowsThatPointAtThem(): void
    {
        $order = array_keys(TrackingSnapshot::TABLES);
        foreach (TrackingSnapshot::TABLES as $table => $definition) {
            foreach ($definition['fks'] as $parent) {
                $this->assertLessThan(array_search($table, $order, true), array_search($parent, $order, true), "{$parent} before {$table}");
            }
        }
    }

    /** A new tracking table must be snapshotted or explicitly excluded. */
    public function testEveryTableTheInstallMigrationCreatesIsCovered(): void
    {
        $created = [];
        foreach (Install::migrations() as $class) {
            $file = (new \ReflectionClass($class))->getFileName();
            preg_match_all("/createTable\\('\\{\\{%(site7_[a-z_]+)\\}\\}'/", (string)file_get_contents($file), $matches);
            $created = array_merge($created, $matches[1]);
        }

        // The old package system's tables are created by old migrations, then dropped.
        $live = array_diff(array_unique($created), m261222_120000_drop_old_package_system_tables::TABLES);

        $this->assertNotEmpty($live);
        foreach ($live as $table) {
            $this->assertTrue(isset(TrackingSnapshot::TABLES[$table]) || in_array($table, TrackingSnapshot::EXCLUDED_TABLES, true), "{$table} is neither snapshotted nor excluded");
        }
    }

    public function testDroppedTablesAreNotSnapshotted(): void
    {
        foreach (m261222_120000_drop_old_package_system_tables::TABLES as $table) {
            $this->assertArrayNotHasKey($table, TrackingSnapshot::TABLES);
            $this->assertNotContains($table, TrackingSnapshot::EXCLUDED_TABLES);
        }
    }

    /** An older snapshot still has the old package system's tables: they are skipped, the rest restores. */
    public function testOldSnapshotTablesAreSkipped(): void
    {
        $tables = [
            'site7_packages' => [['id' => 1, 'handle' => 'hero']],
            'site7_installed_files' => [['id' => 1, 'packageId' => 1, 'targetPath' => 'templates/_blocks/hero.twig']],
            'site7_sync_history' => [['id' => 1, 'handle' => 'kit']],
            'site7_shared_resources' => [],
        ];

        $this->assertSame(['site7_sync_history', 'site7_shared_resources'], TrackingSnapshot::unknownTables($tables));
        $this->assertSame([], TrackingSnapshot::unknownTables(array_intersect_key($tables, TrackingSnapshot::TABLES)));
    }
}
