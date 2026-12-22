<?php

namespace site7\studio\services\library;

use Craft;
use craft\base\Component;
use site7\studio\models\commerce\CommerceApiException;
use site7\studio\models\marketplace\PackageBundleManifest;
use site7\studio\repositories\marketplace\Commerce24MarketplaceRepository;
use site7\studio\repositories\marketplace\Commerce24PublishTarget;
use site7\studio\services\design\DesignBuilder;
use site7\studio\services\PackageExportService;
use site7\studio\services\PackageImportService;
use site7\studio\services\theme\ThemeBuilder;
use site7\studio\Site7Studio;

/**
 * Library packages through Commerce24 (docs/52_LIBRARY_DISTRIBUTION.md).
 *
 * Author site: publish() sends each Library package - the Theme and the
 * designs - to Commerce24 as its own archive, with catalog metadata (name,
 * pricingType, requires...), so a site downloads only what it needs.
 *
 * Customer site: download() fetches a package and what it requires (a
 * design -> its Theme) - every archive must be signed by Commerce24 - into
 * this site's Library, without installing it.
 */
class LibraryDistribution extends Component
{
    /** Library kinds that are distributed, with the file marking their current format. */
    private const KINDS = [
        'theme' => ThemeBuilder::META_FILE,
        'design' => DesignBuilder::META_FILE,
    ];

    /** requires keys that point at other Library packages */
    private const REQUIRES_KEYS = ['themes'];

    // ------------------------------------------------------------- author side

    /**
     * Handles of the Library packages that are distributed: every package of
     * a KINDS type carrying that kind's current-format file.
     *
     * @return string[]
     */
    public function libraryHandles(): array
    {
        $packageManager = Site7Studio::getInstance()->packageManager;
        $packageManager->discoverPackages();
        $handles = [];
        foreach ($packageManager->getAllPackages() as $record) {
            $path = $packageManager->getPackagePath($record->handle);
            if ($path && isset(self::KINDS[$record->type]) && self::isCurrentFormat($record->type, $path)) {
                $handles[] = $record->handle;
            }
        }
        sort($handles);

        return $handles;
    }

    /**
     * Publishes what changed, through the plugin's one versioning path
     * (CLAUDE.md invariant 3): a package whose directory differs from its
     * newest recorded version gets a new version from
     * VersionManagerService::createVersion() (bumped from the highest version
     * ever recorded, so it never goes backwards; archived and recorded in
     * site7_package_versions); an unchanged one is published only if that
     * version hasn't reached Commerce24 yet. A package with no version
     * history goes out at its current version (exported and recorded the
     * same way).
     *
     * @param string[] $handles packages to consider (default: libraryHandles())
     * @param string $bump patch|minor|major
     * @param bool $force publish the newest version again even if Commerce24 has it
     * @return array{published: string[], unchanged: string[], errors: string[]}
     */
    public function publish(array $handles = [], ?callable $log = null, string $bump = 'patch', bool $force = false, ?string $releaseNotes = null): array
    {
        $log ??= fn(string $line) => null;
        $plugin = Site7Studio::getInstance();
        $target = new Commerce24PublishTarget();
        if (!$target->supportsPublish()) {
            return ['published' => [], 'unchanged' => [], 'errors' => ['Commerce24 is not configured (Settings > Commerce).']];
        }

        $result = ['published' => [], 'unchanged' => [], 'errors' => []];
        foreach ($handles ?: $this->libraryHandles() as $handle) {
            try {
                $record = $plugin->packageManager->getPackageByHandle($handle) ?? throw new \Exception('not in the Library');
                $dir = (string)$plugin->packageManager->getPackagePath($handle);
                $checksum = \site7\studio\services\support\PackageArchiveHelper::computeDirectoryChecksum($dir);
                $latest = self::latestVersion($record->id);

                if ($latest !== null && $latest->checksum === $checksum && is_file((string)$latest->archivePath)) {
                    if (!$force && self::isPublished($record->id, $latest->version)) {
                        $result['unchanged'][] = $handle;
                        continue;
                    }
                    [$version, $path] = [$latest->version, $latest->archivePath];
                } elseif ($latest !== null && $latest->checksum !== $checksum) {
                    $versionRecord = $plugin->versionManager->createVersion($handle, $bump, $releaseNotes);
                    [$version, $path] = [$versionRecord->version, $versionRecord->archivePath];
                } else {
                    // Each package alone: its requirements are separate listings,
                    // so a site downloads each package once, only if it needs it.
                    $path = (new PackageExportService())->exportPackage($handle, false);
                    $version = $plugin->packageManager->getPackageByHandle($handle)->version;
                }

                $bundle = $this->bundleManifest($path);
                $target->publishPackage($path, $bundle, $this->metadata($handle) + array_filter(['releaseNotes' => $releaseNotes]));
                $plugin->publishHistory->recordPublish($handle, 'commerce24', $version, 'published', $releaseNotes);
                $result['published'][] = $handle;
                $log(sprintf('Published %s %s (%s)', $handle, $version, Craft::$app->getFormatter()->asShortSize(filesize($path))));
            } catch (\Throwable $e) {
                $result['errors'][] = "{$handle}: {$e->getMessage()}";
                $log("FAILED {$handle}: {$e->getMessage()}");
                // A refused key (401/403) refuses every package: stop here.
                if (self::isKeyRefused($e)) {
                    $log("Stopped: Commerce24 refused this site's API key, so no package can be published with it.");
                    break;
                }
            }
        }

        return $result;
    }

    /** Whether Commerce24 answered 401/403, anywhere in $e's chain. */
    private static function isKeyRefused(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \GuzzleHttp\Exception\RequestException
                && in_array($cause->getResponse()?->getStatusCode(), [401, 403], true)) {
                return true;
            }
        }

        return false;
    }

    /** The highest recorded version of a package. */
    private static function latestVersion(int $packageId): ?\site7\studio\records\PackageVersionRecord
    {
        $latest = null;
        foreach (\site7\studio\records\PackageVersionRecord::find()->where(['packageId' => $packageId])->all() as $version) {
            if ($latest === null || version_compare($version->version, $latest->version, '>')) {
                $latest = $version;
            }
        }

        return $latest;
    }

    private static function isPublished(int $packageId, string $version): bool
    {
        return \site7\studio\records\PackagePublicationRecord::find()
            ->where(['packageId' => $packageId, 'repositoryHandle' => 'commerce24', 'version' => $version, 'status' => 'published'])
            ->exists();
    }

    /**
     * Catalog metadata of a Library package: what Commerce24 shows and what
     * a site needs to resolve a kit before downloading anything.
     */
    public function metadata(string $handle): array
    {
        $packageManager = Site7Studio::getInstance()->packageManager;
        $record = $packageManager->getPackageByHandle($handle) ?? throw new \Exception("Package '{$handle}' was not found.");
        $path = (string)$packageManager->getPackagePath($handle);
        $manifest = json_decode((string)file_get_contents("{$path}/manifest.json"), true) ?: [];
        $library = null;
        if (isset(self::KINDS[$record->type])) {
            $library = json_decode((string)@file_get_contents("{$path}/" . self::KINDS[$record->type]), true);
            unset($library['envKeys']);
        }

        return array_filter([
            'name' => $manifest['name'] ?? $record->name,
            'description' => $manifest['description'] ?? '',
            'category' => $manifest['category'] ?? null,
            'pricingType' => $manifest['pricingType'] ?? 'free',
            // Commerce24 offers this version only to a Site7 Studio at least this new (docs/52 §5)
            'minimumSite7Version' => ($manifest['minimumSite7Version'] ?? '') ?: null,
            'requires' => self::libraryRequires($manifest['requires'] ?? []),
            'formatVersion' => $library['formatVersion'] ?? 1,
            'library' => $library,
        ], fn($value) => $value !== null);
    }

    /** Sets a Library package's price type in its manifest.json; builders keep it on rebuild. */
    public function setPricing(string $handle, string $pricingType): void
    {
        $path = Site7Studio::getInstance()->packageManager->getPackagePath($handle) ?? throw new \Exception("Package '{$handle}' was not found.");
        $manifest = json_decode((string)file_get_contents("{$path}/manifest.json"), true);
        $manifest['pricingType'] = $pricingType;
        file_put_contents("{$path}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Sets a Library package's name in its manifest.json (what customers see); builders keep it, the handle stays. */
    public function setName(string $handle, string $name): void
    {
        $path = Site7Studio::getInstance()->packageManager->getPackagePath($handle) ?? throw new \Exception("Package '{$handle}' was not found.");
        $manifest = json_decode((string)file_get_contents("{$path}/manifest.json"), true);
        $manifest['name'] = $name;
        file_put_contents("{$path}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if ($record = Site7Studio::getInstance()->packageManager->getPackageByHandle($handle)) {
            $record->name = $name;
            $record->save(false);
        }
    }

    // ----------------------------------------------------------- customer side

    /**
     * Commerce24's catalog keyed by handle; [] when not configured or unreachable.
     * $fresh skips the client's cache (Settings > Commerce cache duration),
     * for Updates and kit checks right after the author publishes.
     *
     * @return array<string, array>
     */
    public function catalog(bool $fresh = false): array
    {
        $client = Site7Studio::getInstance()->commerceClient;
        if (!$client->isConfigured()) {
            return [];
        }
        try {
            $data = $client->request('GET', '/marketplace/catalog', $fresh ? ['fresh' => true] : []);
        } catch (CommerceApiException $e) {
            Craft::warning('Could not read the Commerce24 catalog: ' . $e->getMessage(), 'site7-studio');
            return [];
        }

        $catalog = [];
        foreach ($data['packages'] ?? [] as $entry) {
            if (!empty($entry['handle'])) {
                $catalog[$entry['handle']] = $entry;
            }
        }

        return $catalog;
    }

    /**
     * Every published version of a package, newest first, for choosing one to
     * install or go back to (docs/60): Commerce24's
     * GET /marketplace/versions/{handle} (same entitlement rule as download).
     *
     * @return array<int, array{version: string, releaseNotes?: string, publishedAt?: string, size?: int}>
     */
    public function versions(string $handle): array
    {
        $client = Site7Studio::getInstance()->commerceClient;
        if (!$client->isConfigured()) {
            return [];
        }
        try {
            $data = $client->request('GET', '/marketplace/versions/' . rawurlencode($handle), ['fresh' => true]);
        } catch (CommerceApiException $e) {
            Craft::warning("Could not read the versions of '{$handle}': " . $e->getMessage(), 'site7-studio');
            return [];
        }
        $versions = array_values(array_filter($data['versions'] ?? [], fn($v) => is_array($v) && !empty($v['version'])));
        usort($versions, fn($a, $b) => version_compare((string)$b['version'], (string)$a['version']));

        return $versions;
    }

    /**
     * $handle and everything it requires, transitively, in catalog order
     * of discovery; handles missing from the catalog are reported apart.
     *
     * @return array{handles: string[], missing: string[]}
     */
    public static function closure(string $handle, array $catalog): array
    {
        $seen = [];
        $missing = [];
        $queue = [$handle];
        while ($queue) {
            $current = array_shift($queue);
            if (isset($seen[$current]) || in_array($current, $missing, true)) {
                continue;
            }
            if (!isset($catalog[$current])) {
                $missing[] = $current;
                continue;
            }
            $seen[$current] = true;
            foreach (self::libraryRequires($catalog[$current]['requires'] ?? []) as $required) {
                $queue = array_merge($queue, $required);
            }
        }

        return ['handles' => array_keys($seen), 'missing' => $missing];
    }

    /**
     * Downloads $handle and every Library package it requires that this
     * site doesn't have (each signature-checked, not installed), from a
     * fresh catalog - it may have been published minutes ago.
     *
     * @return string[] errors
     */
    public function downloadWithRequirements(string $handle, ?callable $log = null): array
    {
        $catalog = $this->catalog(true);
        if (!isset($catalog[$handle])) {
            return ["'{$handle}' isn't in this site's Library, and Commerce24 doesn't offer it."];
        }
        $closure = self::closure($handle, $catalog);
        if ($closure['missing']) {
            return ["'{$handle}' needs " . implode(', ', $closure['missing']) . ", which Commerce24 doesn't offer."];
        }

        return $this->download($closure['handles'], $log);
    }

    /**
     * Downloads every Theme and design Commerce24 offers this site into its
     * Library (not installed), skipping paid ones it isn't entitled to and
     * other package types (the old blocks, pages and kits are no longer
     * Library packages).
     *
     * @return string[] errors
     */
    public function downloadAll(?callable $log = null): array
    {
        $log ??= fn(string $line) => null;
        // What a package requires first, as downloadWithRequirements()'s closure does.
        $rank = ['theme' => 0, 'design' => 1];
        $handles = [];
        foreach ($this->catalog(true) as $handle => $entry) {
            if (!isset($rank[$entry['type'] ?? ''])) {
                continue;
            }
            if (array_key_exists('entitled', $entry) && empty($entry['entitled'])) {
                $log("{$handle}: not in your plan or purchases - skipped");
                continue;
            }
            $handles[(string)$handle] = $rank[$entry['type']];
        }
        asort($handles);

        return $this->download(array_keys($handles), $log);
    }

    /**
     * Downloads packages into this site's Library (not installed). Each
     * archive must carry a valid Commerce24 signature.
     *
     * @param string[] $handles
     * @return string[] errors
     */
    public function download(array $handles, ?callable $log = null): array
    {
        $log ??= fn(string $line) => null;
        $repository = new Commerce24MarketplaceRepository();
        $importer = new PackageImportService();
        $packageManager = Site7Studio::getInstance()->packageManager;
        $errors = [];
        $count = count($handles);
        $catalog = null;
        foreach (array_values($handles) as $i => $handle) {
            $replace = false;
            if ($packageManager->getPackagePath($handle)) {
                $catalog ??= $this->catalog();
                if (!self::isOutdatedUninstalled($handle, $catalog[$handle] ?? [])) {
                    continue;
                }
                $replace = true;
            }
            try {
                $path = $repository->fetchPackage($handle);
                $validation = $importer->validatePackage($path, true);
                if (!$validation->valid) {
                    throw new \Exception(implode(' ', $validation->errors));
                }
                $summary = $importer->importPackage($validation, ['install' => false, 'overwriteConflicts' => $replace]);
                if ($summary['errors']) {
                    throw new \Exception(implode(' ', $summary['errors']));
                }
                $log(sprintf('Downloaded %d/%d %s (%s, signature %s)', $i + 1, $count, $handle, Craft::$app->getFormatter()->asShortSize(filesize($path)), $validation->signature?->keyId ?? '?'));
                @unlink($path);
            } catch (\Throwable $e) {
                $errors[] = "{$handle}: {$e->getMessage()}";
                $log("FAILED {$handle}: {$e->getMessage()}");
                break;
            }
        }

        return $errors;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * A Library package this site has but never installed, older than
     * Commerce24's - e.g. one that came with the plugin's repository. A kit
     * install takes the newer version; installed packages update through
     * Updates instead (docs/53), and this site's own packages never change.
     */
    public static function isOutdatedUninstalled(string $handle, array $catalogEntry): bool
    {
        $record = Site7Studio::getInstance()->packageManager->getPackageByHandle($handle);

        return $record !== null && $record->status === 'available' && $record->creatorId === null
            && !empty($catalogEntry['version']) && version_compare((string)$catalogEntry['version'], (string)$record->version, '>');
    }

    public static function isCurrentFormat(string $type, string $path): bool
    {
        return isset(self::KINDS[$type]) && is_file("{$path}/" . self::KINDS[$type]);
    }

    /** @return array<string, string[]> the requires keys that point at Library packages */
    private static function libraryRequires(array $requires): array
    {
        return array_filter(
            array_map(fn($handles) => array_values((array)$handles), array_intersect_key($requires, array_flip(self::REQUIRES_KEYS))),
            fn($handles) => $handles !== []
        );
    }

    private function bundleManifest(string $s7pkgPath): PackageBundleManifest
    {
        $zip = new \ZipArchive();
        if ($zip->open($s7pkgPath) !== true) {
            throw new \Exception("Could not open {$s7pkgPath}.");
        }
        $data = json_decode((string)$zip->getFromName('bundle-manifest.json'), true) ?: [];
        $zip->close();

        return new PackageBundleManifest($data);
    }
}
