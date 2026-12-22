<?php

namespace site7\studio\services;

use craft\base\Component;
use site7\studio\records\PackageDependencyRecord;
use site7\studio\records\PackageRecord;
use site7\studio\records\PackageVersionRecord;

/**
 * The package dependency and version history (site7_package_dependencies,
 * site7_package_versions), written by PackageExportService and
 * PackageImportService. Packages are fetched from Commerce24 by
 * LibraryDistribution and LibraryUpdater (Commerce24MarketplaceRepository).
 *
 * Installing, enabling and disabling happen in PackageManagerService.
 */
class MarketplaceService extends Component
{
    /**
     * Persists a package's `requires` graph (a design -> its Theme) into
     * site7_package_dependencies. Called after import/export; replaces any
     * rows already recorded for this package.
     */
    public function syncDependencyRecords(PackageRecord $record): void
    {
        PackageDependencyRecord::deleteAll(['packageId' => $record->id]);

        $manifest = $record->getManifest();
        if (!$manifest) {
            return;
        }

        foreach ($manifest->requires as $dependencyType => $handles) {
            foreach ((array)$handles as $dependencyHandle) {
                if (!is_string($dependencyHandle) || $dependencyHandle === '') {
                    continue;
                }
                $dependency = new PackageDependencyRecord();
                $dependency->packageId = $record->id;
                $dependency->dependencyType = $dependencyType;
                $dependency->dependencyHandle = $dependencyHandle;
                $dependency->optional = false;
                $dependency->save();
            }
        }
    }

    /**
     * Records a version/checksum history entry into site7_package_versions
     * (previously written by nothing). One row per distinct version actually
     * exported or imported for a package; safe to call repeatedly for the
     * same version.
     */
    public function recordVersion(PackageRecord $record, ?string $checksum, ?string $archivePath = null): void
    {
        $existing = PackageVersionRecord::find()
            ->where(['packageId' => $record->id, 'version' => $record->version])
            ->one();
        if ($existing) {
            return;
        }

        $version = new PackageVersionRecord();
        $version->packageId = $record->id;
        $version->version = $record->version;
        $version->releaseDate = (new \DateTime())->format('Y-m-d H:i:s');
        $version->checksum = $checksum;
        $version->archivePath = $archivePath;
        $version->save();
    }
}
