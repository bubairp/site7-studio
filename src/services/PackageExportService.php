<?php

namespace site7\studio\services;

use Craft;
use craft\base\Component;
use craft\helpers\FileHelper;
use site7\studio\events\PackageExportedEvent;
use site7\studio\models\marketplace\PackageBundleManifest;
use site7\studio\records\PackageRecord;
use site7\studio\services\support\PackageArchiveHelper;
use site7\studio\Site7Studio;

/**
 * Exports an installed/available package as a distributable .s7pkg archive.
 *
 * A .s7pkg is a plain zip containing:
 *   - bundle-manifest.json          (PackageBundleManifest - describes what's inside)
 *   - packages/<handle>/...         (one full copy of each bundled package's own
 *                                     directory, exactly as PackageReader reads it -
 *                                     manifest.json plus its type's files: theme.json,
 *                                     schema.json, files/ for a Theme; design.json and
 *                                     its folders for a design; README.md)
 *
 * Library publishing exports each package alone (includeDependencies false).
 */
class PackageExportService extends Component
{
    /**
     * Exports $handle to a new .s7pkg file under
     * storage/site7-studio/exports/, and returns its path.
     *
     * @param bool $includeDependencies kept for callers; a Theme or design is
     *   always exported alone (a design's Theme is its own listing)
     * @throws \Exception if the package can't be found on disk.
     */
    public function exportPackage(string $handle, bool $includeDependencies = false): string
    {
        $packageManager = Site7Studio::getInstance()->packageManager;
        $root = $packageManager->getPackageByHandle($handle);
        if (!$root) {
            throw new \Exception("Package '{$handle}' was not found.");
        }

        $closure = [$handle => $root];

        $exportDir = Craft::getAlias('@storage') . '/site7-studio/exports';
        FileHelper::createDirectory($exportDir);

        $bundleEntries = [];
        $packagePaths = [];
        foreach ($closure as $entryHandle => $record) {
            $path = $packageManager->getPackagePath($entryHandle);
            if (!$path) {
                throw new \Exception("Package directory for '{$entryHandle}' could not be located on disk.");
            }
            $packagePaths[$entryHandle] = $path;
            $bundleEntries[] = [
                'handle' => $entryHandle,
                'type' => $record->type,
                'version' => $record->version,
                'checksum' => PackageArchiveHelper::computeDirectoryChecksum($path),
            ];
        }

        $bundle = new PackageBundleManifest([
            'schemaVersion' => PackageBundleManifest::SUPPORTED_SCHEMA_VERSION,
            'generatedAt' => (new \DateTime())->format(DATE_ATOM),
            'rootHandle' => $handle,
            'rootType' => $root->type,
            'craftVersion' => Craft::$app->getVersion(),
            'site7Version' => $this->getPluginVersion(),
            'packages' => $bundleEntries,
        ]);

        $filename = $handle . '-' . $root->version . '-' . date('YmdHis') . '.s7pkg';
        $zipPath = $exportDir . '/' . $filename;

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \Exception("Could not create archive at {$zipPath}.");
        }

        $zip->addFromString(
            'bundle-manifest.json',
            json_encode($bundle->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        foreach ($packagePaths as $entryHandle => $path) {
            PackageArchiveHelper::addDirectoryToZip($zip, $path, 'packages/' . $entryHandle);
        }

        $zip->close();

        $this->recordExportedVersions($closure, $bundleEntries, $zipPath);

        Site7Studio::getInstance()->getService('eventDispatcher')->dispatch(new PackageExportedEvent([
            'handle' => $handle,
            'path' => $zipPath,
            'bundledHandles' => array_keys($closure),
        ]));

        return $zipPath;
    }

    /**
     * @param PackageRecord[] $closure keyed by handle
     * @param array $bundleEntries [{handle, type, version, checksum}]
     */
    private function recordExportedVersions(array $closure, array $bundleEntries, string $zipPath): void
    {
        $marketplace = Site7Studio::getInstance()->marketplace;
        $checksumsByHandle = [];
        foreach ($bundleEntries as $entry) {
            $checksumsByHandle[$entry['handle']] = $entry['checksum'];
        }

        foreach ($closure as $handle => $record) {
            $marketplace->recordVersion($record, $checksumsByHandle[$handle] ?? null, $zipPath);
            $marketplace->syncDependencyRecords($record);
        }
    }

    private function getPluginVersion(): string
    {
        $plugin = Site7Studio::getInstance();
        $info = Craft::$app->getPlugins()->getPluginInfo($plugin->id);
        return $info['version'] ?? '1.0.0';
    }
}
