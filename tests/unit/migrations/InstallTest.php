<?php

namespace site7\studio\tests\unit\migrations;

use PHPUnit\Framework\TestCase;
use craft\db\Migration;
use site7\studio\migrations\Install;
use site7\studio\migrations\m261222_120000_drop_old_package_system_tables;

/**
 * Regression coverage for S7V-001: a fresh plugin install recorded all 16
 * migrations as "applied" (craft\base\Plugin::install() marks every
 * pending migration as applied without running it, once the Install
 * migration itself has run) while creating zero site7_* tables, because
 * Install::safeUp() was a no-op stub instead of describing the full schema.
 *
 * The fix makes Install::safeUp()/safeDown() replay every numbered
 * migration's safeUp()/safeDown() via the list in Install::migrations().
 * This suite has no live Craft app/DB (see tests/unit.suite.yml), so it
 * can't execute those migrations against a real database - that's
 * verified by hand against a real Craft install for this change (see
 * VALIDATION_REPORT.md in the site7-validation project). What it *can*
 * verify, without a DB, is that the replay list itself can't silently
 * drift from the actual migration files on disk - which is exactly the
 * failure mode (a migration existing but never being replayed) that
 * caused this bug in the first place.
 */
class InstallTest extends TestCase
{
    /**
     * Every m*.php migration file actually present in src/migrations,
     * derived from the filesystem rather than hardcoded, so this test
     * fails the moment a new migration file is added without also being
     * added to Install::migrations().
     *
     * @return string[] class names, unsorted
     */
    private function migrationFilesOnDisk(): array
    {
        $dir = dirname((new \ReflectionClass(Install::class))->getFileName());
        $classes = [];

        foreach (glob($dir . '/m*.php') as $file) {
            $classes[] = 'site7\\studio\\migrations\\' . basename($file, '.php');
        }

        return $classes;
    }

    public function testMigrationsListIsNotEmpty(): void
    {
        $this->assertNotEmpty(Install::migrations());
    }

    public function testMigrationsListHasNoDuplicates(): void
    {
        $migrations = Install::migrations();

        $this->assertCount(
            count($migrations),
            array_unique($migrations),
            'Install::migrations() lists the same migration more than once.'
        );
    }

    public function testMigrationsListMatchesEveryMigrationFileOnDisk(): void
    {
        $onDisk = $this->migrationFilesOnDisk();
        $listed = Install::migrations();

        sort($onDisk);
        sort($listed);

        $this->assertSame(
            $onDisk,
            $listed,
            "Install::migrations() is out of sync with src/migrations/m*.php.\n" .
            "This is exactly how S7V-001 happened: a migration file exists but a fresh " .
            "install never replays its safeUp(), so its tables/columns are never created " .
            "even though craft\\base\\Plugin::install() marks it as applied. Add every new " .
            "numbered migration to Install::migrations(), in the order it must actually run."
        );
    }

    public function testEveryListedMigrationClassExistsAndExtendsCraftMigration(): void
    {
        foreach (Install::migrations() as $class) {
            $this->assertTrue(class_exists($class), "Migration class $class does not exist.");
            $this->assertTrue(
                is_subclass_of($class, Migration::class),
                "$class must extend craft\\db\\Migration."
            );
        }
    }

    /**
     * The old package system's migrations are skipped on a fresh install and
     * an uninstall, but they must stay listed (history for upgrading sites).
     */
    public function testSkippedMigrationsAreAllListed(): void
    {
        $this->assertNotEmpty(Install::skippedMigrations());
        foreach (Install::skippedMigrations() as $class) {
            $this->assertContains($class, Install::migrations(), "$class is skipped but not listed.");
        }
    }

    /**
     * A skipped migration must only change tables the drop migration removes,
     * or a fresh install would miss a table or column that is still live.
     * (A foreign key from a dropped table to site7_packages is fine.)
     */
    public function testSkippedMigrationsOnlyTouchDroppedTables(): void
    {
        $pattern = "/(?:createTable|alterColumn|addColumn|dropColumn|insert|update|delete)\\(\\s*'\\{\\{%(site7[a-z_]*)\\}\\}'"
            . "|(?:addForeignKey|createIndex|dropIndex)\\(\\s*null,\\s*'\\{\\{%(site7[a-z_]*)\\}\\}'/";
        foreach (Install::skippedMigrations() as $class) {
            $source = (string)file_get_contents((new \ReflectionClass($class))->getFileName());
            preg_match_all($pattern, $source, $matches);
            $tables = array_filter(array_merge($matches[1], $matches[2]));
            $this->assertNotEmpty($tables, "$class changes no table this test can see.");
            foreach (array_unique($tables) as $table) {
                $this->assertContains(
                    $table,
                    m261222_120000_drop_old_package_system_tables::TABLES,
                    "$class touches $table, which is not dropped - it must not be skipped."
                );
            }
        }
    }

    /** The drop migration runs after every older migration (those that created the tables); newer ones follow it. */
    public function testDropMigrationIsReplayedLast(): void
    {
        $migrations = Install::migrations();
        $drop = array_search(m261222_120000_drop_old_package_system_tables::class, $migrations, true);

        $this->assertNotFalse($drop);
        foreach ($migrations as $i => $class) {
            $older = strcmp($class, m261222_120000_drop_old_package_system_tables::class) < 0;
            $this->assertSame($older, $i < $drop, "$class must run " . ($older ? 'before' : 'after') . ' the drop migration.');
        }
        $this->assertNotContains(m261222_120000_drop_old_package_system_tables::class, Install::skippedMigrations());
    }

    /** The live tables are never in the drop list. */
    public function testKeptTablesAreNotDropped(): void
    {
        foreach (['site7_packages', 'site7_package_versions', 'site7_package_dependencies', 'site7_package_publications', 'site7_installed_files'] as $table) {
            $this->assertNotContains($table, m261222_120000_drop_old_package_system_tables::TABLES);
        }
    }
}
