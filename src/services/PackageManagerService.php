<?php

namespace site7\studio\services;

use craft\base\Component;
use site7\studio\repositories\PackageRepository;
use site7\studio\services\engine\PackageDiscovery;
use site7\studio\registries\MemoryPackageRegistry;
use site7\studio\records\PackageRecord;
use site7\studio\services\support\PackageArchiveHelper;
use site7\studio\Site7Studio;
use Craft;

/**
 * PackageManagerService manages the Library's packages: the Theme
 * (installed through ThemeInstaller, the theme/* commands) and designs
 * (DesignInstaller). It discovers them from the Library folder, keeps their
 * records, and installs/removes a design.
 */
class PackageManagerService extends Component
{
    /**
     * @var PackageRepository
     */
    public PackageRepository $repository;

    /**
     * @var PackageDiscovery
     */
    public PackageDiscovery $discovery;

    /**
     * Non-blocking warnings from the most recent installPackage() call -
     * surfaced by the console as notes alongside the install result.
     * @var string[]
     */
    private array $_lastInstallWarnings = [];

    /**
     * @return string[]
     */
    public function getLastInstallWarnings(): array
    {
        return $this->_lastInstallWarnings;
    }

    /**
     * Why the last installPackage() call returned false, for the CP and
     * console to show (null when it succeeded).
     */
    private ?string $_lastInstallError = null;

    public function getLastInstallError(): ?string
    {
        return $this->_lastInstallError;
    }

    /**
     * What the most recent uninstallPackage() call deliberately kept (a
     * design's files edited on this site), so "removed" doesn't silently
     * mean "some of it wasn't."
     * @var string[]
     */
    private array $_lastDeleteWarnings = [];

    /**
     * @return string[]
     */
    public function getLastDeleteWarnings(): array
    {
        return $this->_lastDeleteWarnings;
    }

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        if (!isset($this->repository)) {
            $this->repository = new PackageRepository();
        }
        if (!isset($this->discovery)) {
            $this->discovery = new PackageDiscovery();
            $this->discovery->registry = new MemoryPackageRegistry();
            $this->discovery->init();
        }
    }

    /**
     * Discovers all packages from configured sources and persists them to the repository.
     * This fulfills the requirement: PackageDiscovery -> PackageReader -> PackageValidator -> PackageRepository
     *
     * @return int Number of packages discovered and saved.
     */
    public function discoverPackages(): int
    {
        $packagesPath = Craft::getAlias('@packages'); // the Library (Site7Studio::getLibraryPath())

        $totalDiscovered = 0;

        if (is_dir($packagesPath)) {
            $totalDiscovered += $this->discovery->discoverFromPath($packagesPath);
        }

        // Save everything discovered in the registry into the DB repository
        $packages = $this->discovery->registry->getAllPackages();
        foreach ($packages as $package) {
            $this->repository->save($package);
        }

        // Clear registry to free memory
        $this->discovery->registry->clear();

        return $totalDiscovered;
    }

    /**
     * Returns all packages from the repository, after syncing it with the
     * Library folder.
     *
     * @return PackageRecord[]
     */
    public function getAllPackages(): array
    {
        $this->discoverPackages();
        return $this->repository->findAll();
    }

    /**
     * Gets a package by its handle from the repository.
     *
     * @param string $handle
     * @return PackageRecord|null
     */
    public function getPackageByHandle(string $handle): ?PackageRecord
    {
        return $this->repository->findByHandle($handle);
    }

    /**
     * Gets the absolute path to a package directory.
     *
     * @param string $handle
     * @return string|null
     */
    public function getPackagePath(string $handle): ?string
    {
        // Handles reach here from request params: never let one leave packages/.
        if ($handle === '' || preg_match('#[/\\\\]|\.\.#', $handle)) {
            return null;
        }
        $packagePath = Craft::getAlias('@packages') . '/' . $handle;
        return is_dir($packagePath) ? $packagePath : null;
    }

    /**
     * Installs a package. A design writes its own files (DesignInstaller); a
     * Theme sets up the whole site through ThemeInstaller instead, so here
     * it only gets its owned files and its status.
     */
    public function installPackage(string $handle): bool
    {
        $this->_lastInstallWarnings = [];
        $this->_lastInstallError = null;

        $record = $this->getPackageByHandle($handle);
        if (!$record) {
            $this->_lastInstallError = "'{$handle}' is not in this site's Library.";
            return false;
        }

        if (!$this->isLicensed($handle)) {
            $this->_lastInstallError = "'{$handle}' is not included in your current plan or purchases.";
            return false;
        }

        // A design writes designs/<handle> and web/designs/<handle> only (docs/60).
        if ($record->type === 'design') {
            try {
                $report = (new \site7\studio\services\design\DesignInstaller())->install($record);
                foreach ($report['kept'] as $kept) {
                    $this->_lastInstallWarnings[] = "Kept this site's {$kept}: a file of that name was already here.";
                }
                return true;
            } catch (\Throwable $e) {
                $this->_lastInstallError = $e->getMessage();
                return false;
            }
        }

        $packagePath = $this->getPackagePath($handle);
        try {
            // Every explicitly package-owned file the manifest declares (ownedFiles).
            if ($packagePath !== null) {
                $this->installOwnedFiles($record, $packagePath);
            }

            // Re-installing an enabled or disabled package keeps that status.
            if (!in_array($record->status, ['enabled', 'disabled'], true)) {
                $record->status = 'installed';
            }
            if (!$record->save()) {
                throw new \Exception("Could not save package status.");
            }

            $this->invalidateCraftCaches();

            return true;
        } catch (\Throwable $e) {
            Craft::error("Installation failed for {$handle}: " . $e->getMessage() . "\n" . $e->getTraceAsString(), __METHOD__);
            $this->_lastInstallError = $e->getMessage();
            return false;
        }
    }

    /**
     * Copies each of $record's explicitly package-owned files (the
     * manifest's ownedFiles, never auto-discovered) from the package's own
     * directory to its real Craft-root-relative target path, and registers a
     * baseline for each one actually copied. A no-op for the common case
     * (ownedFiles empty).
     *
     * Only copies if the target is missing or already byte-identical to the
     * source - a pre-existing, unrelated file sitting at the same target
     * path is left alone and reported, not clobbered.
     */
    private function installOwnedFiles(PackageRecord $record, string $packagePath): void
    {
        $manifest = $record->getManifest();
        if (!$manifest || empty($manifest->ownedFiles)) {
            return;
        }

        $root = dirname(rtrim(Craft::$app->getPath()->getSiteTemplatesPath(), '/'));
        $baselineService = Site7Studio::getInstance()->installedFileBaseline;

        foreach ($manifest->ownedFiles as $owned) {
            $sourcePath = (string)($owned['sourcePath'] ?? '');
            $targetPath = (string)($owned['targetPath'] ?? '');
            if ($sourcePath === '' || $targetPath === '') {
                continue;
            }

            // The manifest decides where the file lands, and a package can
            // come from an imported archive: only frontend sources, never
            // outside them, never PHP.
            if (!self::isAllowedOwnedFileTarget($targetPath) || !self::isRelativeSafePath($sourcePath)) {
                $this->_lastInstallWarnings[] = "Owned file '{$targetPath}' of package '{$record->handle}' is outside the frontend source folders - skipped.";
                Craft::warning("Refused owned file target '{$targetPath}' (source '{$sourcePath}') of package '{$record->handle}'.", __METHOD__);
                continue;
            }

            // One owner per file: another package's baseline means it's theirs.
            $otherOwner = \site7\studio\records\PackageInstalledFileRecord::find()
                ->where(['targetPath' => $targetPath])
                ->andWhere(['not', ['packageId' => $record->id]])
                ->one();
            if ($otherOwner) {
                $ownerHandle = PackageRecord::findOne($otherOwner->packageId)?->handle ?? "#{$otherOwner->packageId}";
                $this->_lastInstallWarnings[] = "Owned file '{$targetPath}' already belongs to package '{$ownerHandle}' - skipped.";
                continue;
            }

            $absoluteSource = $packagePath . '/' . $sourcePath;
            if (!is_file($absoluteSource)) {
                Craft::warning("Owned file '{$sourcePath}' declared by package '{$record->handle}' was not found in its package directory - skipped.", __METHOD__);
                continue;
            }

            $absoluteTarget = $root . '/' . $targetPath;
            if (is_file($absoluteTarget) && file_get_contents($absoluteTarget) !== file_get_contents($absoluteSource)) {
                $this->_lastInstallWarnings[] = "Owned file '{$targetPath}' already exists with different content - skipped to avoid overwriting it.";
                continue;
            }

            \craft\helpers\FileHelper::createDirectory(dirname($absoluteTarget));
            copy($absoluteSource, $absoluteTarget);

            $checksum = PackageArchiveHelper::computeFileChecksum($absoluteTarget);
            if ($checksum !== null) {
                $baselineService->record($record->id, $record->handle, $targetPath, $record->version, $checksum);
            }
        }
    }

    /**
     * Where a package-owned file may be written (docs/21): a frontend source
     * file (src/ under the project root or under frontend/, assets/, theme/)
     * - and never a PHP file.
     */
    public static function isAllowedOwnedFileTarget(string $targetPath): bool
    {
        if (!self::isRelativeSafePath($targetPath)) {
            return false;
        }
        if (preg_match('/\.(php\d?|phtml|phar)$/i', $targetPath)) {
            return false;
        }

        return (bool)preg_match('#^(?:(?:frontend|assets|theme)/)?src/.+#', $targetPath);
    }

    /** Relative, forward-slash path with no "..", "." or empty segments. */
    public static function isRelativeSafePath(string $path): bool
    {
        if ($path === '' || str_contains($path, '\\') || str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:/', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Enables a package (updates status to 'enabled').
     */
    public function enablePackage(string $handle): bool
    {
        if (!$this->isLicensed($handle)) {
            return false;
        }

        $record = $this->getPackageByHandle($handle);
        // Designs are installed or not; which one is live is the activeDesign setting (docs/60).
        if ($record && $record->type === 'design') {
            $this->_lastInstallError = 'Designs aren\'t enabled: activate one in Site7 Studio → Design.';
            return false;
        }
        $result = $this->updatePackageStatus($handle, 'enabled');
        $this->invalidateCraftCaches();
        return $result;
    }

    /**
     * Licence gate shared by installPackage() and enablePackage(), so every
     * caller (CP, archive import, console) is checked. The reason is
     * surfaced via getLastInstallWarnings().
     */
    private function isLicensed(string $handle): bool
    {
        if (Site7Studio::getInstance()->commercePackages->canInstallOrEnable($handle)) {
            return true;
        }

        $message = "'{$handle}' is not included in your current plan or purchases.";
        $this->_lastInstallWarnings[] = $message;
        Craft::warning($message, __METHOD__);
        return false;
    }

    /**
     * Disables a package (updates status to 'disabled').
     */
    public function disablePackage(string $handle): bool
    {
        $result = $this->updatePackageStatus($handle, 'disabled');
        $this->invalidateCraftCaches();
        return $result;
    }

    /**
     * Back to 'available' (in the Library, not installed). A design's files
     * are removed (uninstallPackage()).
     */
    public function removePackage(string $handle): bool
    {
        $record = $this->getPackageByHandle($handle);
        if ($record && $record->type === 'design') {
            return $this->uninstallPackage($handle);
        }

        $result = $this->updatePackageStatus($handle, 'available');
        $this->invalidateCraftCaches();
        return $result;
    }

    /**
     * Uninstalls a package but keeps it in the Library. A design's files are
     * removed (anything edited here is kept and reported via
     * getLastDeleteWarnings()); other packages only change status.
     */
    public function uninstallPackage(string $handle): bool
    {
        $this->_lastDeleteWarnings = [];

        $record = $this->getPackageByHandle($handle);
        if (!$record) {
            return false;
        }

        if ($record->type === 'design') {
            try {
                $report = (new \site7\studio\services\design\DesignInstaller())->remove($record);
            } catch (\Throwable $e) {
                $this->_lastDeleteWarnings[] = $e->getMessage();
                return false;
            }
            foreach ($report['kept'] as $kept) {
                $this->_lastDeleteWarnings[] = "Kept {$kept}.";
            }
            $this->invalidateCraftCaches();
            return true;
        }

        $result = $this->updatePackageStatus($handle, 'available');
        $this->invalidateCraftCaches();
        return $result;
    }

    /**
     * A Theme (docs/49): it sets up a whole site, so it installs only through
     * ThemeInstaller (theme/install), never the generic installPackage(), and
     * once it has set up the site it can't be disabled or removed.
     */
    public function setsUpTheSite(string $handle): bool
    {
        return $this->getPackageByHandle($handle)?->type === 'theme';
    }

    /** Whether a Theme has set up this site: enabled, or disabled before that was refused. */
    public static function hasSetUpTheSite(?\site7\studio\records\PackageRecord $record): bool
    {
        return $record !== null && in_array($record->status, ['enabled', 'disabled'], true);
    }

    /**
     * Permanently deletes a package from the Library: its DB record and its
     * entire folder. What it installed on the site stays. Irreversible -
     * the caller is responsible for confirming with the user.
     */
    public function deletePackage(string $handle): bool
    {
        $this->_lastDeleteWarnings = [];

        $record = $this->getPackageByHandle($handle);
        if (!$record) {
            return false;
        }

        $packagePath = $this->getPackagePath($handle);

        $record->delete();

        if ($packagePath && is_dir($packagePath)) {
            \craft\helpers\FileHelper::removeDirectory($packagePath);
        }

        $this->invalidateCraftCaches();
        return true;
    }

    /**
     * Invalidates Craft's internal caches after a package changed structure
     * (a Theme adds fields and entry types), so the same process sees them.
     */
    private function invalidateCraftCaches(): void
    {
        // Refresh the DB schema cache (new columns from new fields)
        Craft::$app->getDb()->getSchema()->refresh();

        // Bump the field version counter
        Craft::$app->getFields()->updateFieldVersion();

        // Refresh the entry types registry
        Craft::$app->getEntries()->refreshEntryTypes();

        // Clear the private _fields/_layouts caches on the Fields service so
        // getFieldById() returns a completely fresh instance next time.
        // There is no public API for this in Craft 5.
        try {
            $fieldsRef = new \ReflectionProperty(\craft\services\Fields::class, '_fields');
            $fieldsRef->setAccessible(true);
            $fieldsRef->setValue(Craft::$app->getFields(), null);

            $layoutsRef = new \ReflectionProperty(\craft\services\Fields::class, '_layouts');
            $layoutsRef->setAccessible(true);
            $layoutsRef->setValue(Craft::$app->getFields(), null);
        } catch (\ReflectionException $e) {
            Craft::warning('Could not clear Fields caches: ' . $e->getMessage(), __METHOD__);
        }

        // Invalidate element query caches
        Craft::$app->getElements()->invalidateCachesForElementType(\craft\elements\Entry::class);
    }

    /**
     * Helper to update the status of a package in the repository.
     */
    private function updatePackageStatus(string $handle, string $status): bool
    {
        $record = $this->getPackageByHandle($handle);
        if ($record) {
            $record->status = $status;
            return $record->save();
        }
        return false;
    }
}
