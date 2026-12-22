<?php

namespace site7\studio\migrations;

use craft\db\Migration;
use craft\db\Table;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryInstalls;

/**
 * Library installs (docs/64 §7): which library package, at which version, each Saved Section / Custom Card /
 * Entry template was installed from, and its fingerprint then (to tell whether the site changed it since).
 *
 * Entries installed before this get a row with the library's version now (the best guess) and no fingerprint.
 */
class m261222_140000_create_library_installs_table extends Migration
{
    public function safeUp(): bool
    {
        if ($this->db->tableExists(LibraryInstalls::TABLE)) {
            return true;
        }
        $this->createTable(LibraryInstalls::TABLE, [
            'id' => $this->primaryKey(),
            'entryId' => $this->integer()->notNull(),
            'type' => $this->string(16)->notNull(),
            'handle' => $this->string(100)->notNull(),
            'version' => $this->string(32)->notNull(),
            'fingerprint' => $this->string(32),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, LibraryInstalls::TABLE, ['entryId'], true);
        $this->createIndex(null, LibraryInstalls::TABLE, ['type', 'handle']);
        $this->addForeignKey(null, LibraryInstalls::TABLE, ['entryId'], Table::ELEMENTS, ['id'], 'CASCADE');

        // Installed before this: the library's version now
        try {
            foreach (array_keys(LibraryFolder::TYPES) as $type) {
                foreach (LibraryFolder::installedAll($type) as $handle => $entry) {
                    $package = LibraryFolder::find($type, (string) $handle);
                    $version = (string) ($package['manifest']['version'] ?? '');
                    if ($package && $version !== '') {
                        LibraryInstalls::record($entry, $type, (string) $handle, $version, null);
                    }
                }
            }
        } catch (\Throwable $e) {
            echo '    > installed packages not recorded: ' . $e->getMessage() . "\n";
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(LibraryInstalls::TABLE);

        return true;
    }
}
