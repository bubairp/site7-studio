<?php

namespace site7\studio\migrations;

use craft\db\Migration;

/**
 * Drops the tables of the removed old package system: templates and
 * components, starter kits and site kits (install/sync sessions, sync
 * history), block/page/website import sources, shared resources, and the
 * Marketplace leftovers no migration of this plugin ever created
 * (installed_packages, marketplace_install_log, package_update_history,
 * site7studio_packages - found orphaned and empty, QA report 2026-08-18).
 *
 * No code reads or writes any of them any more. Kept: site7_packages,
 * site7_package_versions, site7_package_dependencies,
 * site7_package_publications, site7_installed_files - none of them has a
 * foreign key to a dropped table.
 *
 * Install::safeUp() replays this after the old create migrations, so a
 * fresh install ends with the same schema as an upgraded site.
 */
class m261222_120000_drop_old_package_system_tables extends Migration
{
    /** Children before their parents. */
    public const TABLES = [
        'site7_shared_resource_dependencies',
        'site7_shared_resources',
        'site7_section_import_sources',
        'site7_page_import_sources',
        'site7_website_import_sources',
        'site7_components',
        'site7_templates',
        'site7_install_sessions',
        'site7_sync_sessions',
        'site7_sync_history',
        'site7_installed_starter_kits',
        'site7_installed_packages',
        'site7_marketplace_install_log',
        'site7_package_update_history',
        'site7studio_packages',
    ];

    public function safeUp(): bool
    {
        foreach (self::TABLES as $name) {
            $table = "{{%{$name}}}";
            if (!$this->db->tableExists($table)) {
                continue;
            }
            // Any foreign key into it (only the ones between dropped tables
            // exist), then the table with its own keys and indexes.
            $this->dropAllForeignKeysToTable($table);
            $this->dropTable($table);
        }

        return true;
    }

    public function safeDown(): bool
    {
        // The tables went with the old package system; their data (if any)
        // is in the database backups taken before this migration.
        echo "m261222_120000_drop_old_package_system_tables cannot be reverted.\n";

        return false;
    }
}
