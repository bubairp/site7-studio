<?php

namespace site7\studio\services\library;

use Craft;
use craft\base\Component;
use site7\studio\records\PackageInstalledFileRecord;
use site7\studio\records\PackageRecord;
use site7\studio\services\PackageManagerService;
use site7\studio\services\support\PackageArchiveHelper;
use site7\studio\services\theme\ThemeSchemaService;
use site7\studio\Site7Studio;

/**
 * Matches what a site already has to its Library packages, when there is
 * no tracking for it - the plugin was reinstalled without an uninstall
 * snapshot (docs/58_PLUGIN_UNINSTALL_AND_REINSTALL.md).
 *
 * Only ever adds tracking, never removes or changes Craft resources:
 * - Installed-file baselines (InstalledFileBaselineService) for an
 *   installed package's owned files, only where no package has one and the
 *   file on the site is identical to the Library's.
 * - With $siteContent (opt-in, `reconcile --site-content`): a Theme whose
 *   page builder field (schema.json pageBuilderField UID) is on the site
 *   becomes 'enabled', as ThemeInstaller leaves it. Never automatic: on the
 *   author site that UID exists because the Theme was built from it, and
 *   marking it installed there would expose the author's site to Library
 *   updates.
 *
 * Designs track their own files (DesignInstaller) and are installed or not
 * by the activeDesign setting: nothing to match here.
 */
class LibraryReconciler extends Component
{
    /**
     * @param bool $siteContent also match the Theme (customer sites only)
     * @return array{dryRun: bool, changes: int, matrixField: ?string, packages: array<string, array{from: string, to: string, blocks: string[]}>, baselines: array<string, string>, notes: string[]}
     */
    public function reconcile(bool $dryRun = true, bool $siteContent = false): array
    {
        $plugin = Site7Studio::getInstance();
        $packageManager = $plugin->packageManager;
        $report = ['dryRun' => $dryRun, 'changes' => 0, 'matrixField' => null, 'packages' => [], 'baselines' => [], 'notes' => []];

        $statuses = [];
        if ($siteContent) {
            foreach ($this->themesOnSite($packageManager) as $handle => $evidence) {
                $statuses[$handle] = 'enabled';
                $report['packages'][$handle] = ['from' => 'available', 'to' => 'enabled', 'blocks' => [$evidence]];
            }
        } else {
            $others = PackageRecord::find()->where(['status' => 'available', 'type' => 'theme'])->count();
            if ($others > 0) {
                $report['notes'][] = "{$others} Theme packages are 'available' and were not checked. On a site that installed one from the Library (not the author site), run reconcile --site-content to match it.";
            }
        }

        $baselines = $this->missingBaselines($packageManager, $statuses);
        foreach ($baselines as $baseline) {
            $report['baselines'][$baseline['targetPath']] = "{$baseline['handle']}: {$baseline['note']}";
        }

        $report['changes'] = count($statuses) + count($baselines);
        if ($dryRun || $report['changes'] === 0) {
            return $report;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            foreach ($statuses as $handle => $status) {
                PackageRecord::updateAll(['status' => $status], ['handle' => $handle, 'status' => 'available']);
            }
            foreach ($baselines as $baseline) {
                $plugin->installedFileBaseline->record($baseline['packageId'], $baseline['resourceHandle'], $baseline['targetPath'], $baseline['version'], $baseline['checksum']);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $report;
    }

    /**
     * 'available' Themes whose page builder field is on this site.
     *
     * @return array<string, string> handle => what matched
     */
    private function themesOnSite(PackageManagerService $packageManager): array
    {
        $onSite = [];
        foreach ($packageManager->getAllPackages() as $record) {
            if ($record->type !== 'theme' || $record->status !== 'available') {
                continue;
            }
            $schema = json_decode((string)@file_get_contents($packageManager->getPackagePath($record->handle) . '/' . ThemeSchemaService::FILE), true) ?: [];
            $uid = (string)($schema['pageBuilderField'] ?? '');
            if ($uid !== '' && Craft::$app->getFields()->getFieldByUid($uid) !== null) {
                $onSite[$record->handle] = "page builder field {$uid}";
            }
        }

        return $onSite;
    }

    /**
     * Baselines to add: for every package on the site (already, or by
     * $statuses) its owned files identical to the Library's.
     *
     * @param array<string, string> $statuses handle => status this run gives
     * @return array<int, array{handle: string, packageId: int, resourceHandle: string, targetPath: string, version: string, checksum: string, note: string}>
     */
    private function missingBaselines(PackageManagerService $packageManager, array $statuses): array
    {
        $root = dirname(rtrim(Craft::$app->getPath()->getSiteTemplatesPath(), '/'));
        $owned = array_flip(PackageInstalledFileRecord::find()->select('targetPath')->column());
        $baselines = [];

        foreach ($packageManager->getAllPackages() as $record) {
            $status = $statuses[$record->handle] ?? $record->status;
            $path = $packageManager->getPackagePath($record->handle);
            if (!in_array($status, ['installed', 'enabled', 'disabled'], true) || $path === null) {
                continue;
            }

            foreach ((array)($record->getManifest()?->ownedFiles ?? []) as $file) {
                $target = (string)($file['targetPath'] ?? '');
                $source = (string)($file['sourcePath'] ?? '');
                if (!PackageManagerService::isAllowedOwnedFileTarget($target) || !PackageManagerService::isRelativeSafePath($source)) {
                    continue;
                }
                $live = "{$root}/{$target}";
                if (isset($owned[$target]) || !is_file($live) || !is_file("{$path}/{$source}")) {
                    continue;
                }
                $checksum = PackageArchiveHelper::computeFileChecksum("{$path}/{$source}");
                if ($checksum === null || $checksum !== PackageArchiveHelper::computeFileChecksum($live)) {
                    continue;
                }
                $owned[$target] = true;
                $baselines[] = [
                    'handle' => $record->handle,
                    'packageId' => (int)$record->id,
                    'resourceHandle' => $record->handle,
                    'targetPath' => $target,
                    'version' => (string)$record->version,
                    'checksum' => $checksum,
                    'note' => 'same as the Library',
                ];
            }
        }

        return $baselines;
    }
}
