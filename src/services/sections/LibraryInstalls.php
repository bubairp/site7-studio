<?php

namespace site7\studio\services\sections;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;

/**
 * Which library package and version an installed Saved Section / Custom Card / Entry template came from
 * (docs/64 §7), with its fingerprint (PackageWriter::fingerprint) right after the install or update: when the
 * entry's fingerprint differs now, the site changed it, and an Update would replace those changes.
 */
final class LibraryInstalls
{
    public const TABLE = '{{%site7_library_installs}}';

    /** Records (or re-records) an install. */
    public static function record(Entry $entry, string $type, string $handle, string $version, ?string $fingerprint): void
    {
        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new \DateTime());
        $id = (new Query())->select('id')->from(self::TABLE)->where(['entryId' => $entry->id])->scalar();
        $values = ['type' => $type, 'handle' => $handle, 'version' => $version, 'fingerprint' => $fingerprint, 'dateUpdated' => $now];
        if ($id) {
            $db->createCommand()->update(self::TABLE, $values, ['id' => $id])->execute();
        } else {
            $db->createCommand()->insert(self::TABLE, $values + ['entryId' => $entry->id, 'dateCreated' => $now, 'uid' => StringHelper::UUID()])->execute();
        }
    }

    /** The install row of an entry, or null (installed before installs were recorded, or made on this site). */
    public static function of(int $entryId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $row = (new Query())->from(self::TABLE)->where(['entryId' => $entryId])->one();

        return $row ?: null;
    }

    /** Install rows by entry id, for a list of entries. */
    public static function forEntries(array $entryIds): array
    {
        if (!$entryIds || !self::ready()) {
            return [];
        }
        $out = [];
        foreach ((new Query())->from(self::TABLE)->where(['entryId' => $entryIds])->all() as $row) {
            $out[(int) $row['entryId']] = $row;
        }

        return $out;
    }

    /** Whether the library has a newer version than the one installed. */
    public static function updateFor(?array $row, ?array $package): ?string
    {
        $version = (string) ($package['manifest']['version'] ?? '');
        if (!$row || $version === '' || !PackageVersion::newer($version, (string) $row['version'])) {
            return null;
        }

        return $version;
    }

    /** Whether the site changed the entry since it was installed; null when not known (no fingerprint then). */
    public static function changed(Entry $entry, ?array $row): ?bool
    {
        if (!$row || empty($row['fingerprint'])) {
            return null;
        }

        return (new PackageWriter())->fingerprint($entry) !== $row['fingerprint'];
    }

    private static function ready(): bool
    {
        return Craft::$app->getDb()->tableExists(self::TABLE);
    }
}
