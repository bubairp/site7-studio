<?php

namespace site7\studio\services\features;

use Craft;
use craft\elements\Entry;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\PackageZip;
use site7\studio\services\sitekit\SiteKitContent;
use site7\studio\services\theme\ThemeSchemaService;
use site7\studio\Site7Studio;

/**
 * Builds a feature package from this site (docs/65 §2), for the library makers:
 *
 *   features/<handle>/manifest.json   what it is, with its fingerprint
 *   features/<handle>/schema.json     its own sections, entry types and fields (FeatureSchema), and what it needs
 *   features/<handle>/content/        every live entry of its sections and its list page, with their pictures
 *                                     (SiteKitContent: rows keep their IDs, as the Theme's content does)
 *   features/<handle>/preview.webp    its card's picture (made on the feature's library page)
 *
 * Into the library folder when it is the repo (built next to it, then swapped in, so a failed build leaves the old
 * package), else as a zip.
 */
final class FeatureBuilder
{
    public const SCHEMA_FILE = 'schema.json';
    public const CONTENT_DIR = 'content';
    /** Sample pictures are made at most this wide, and smaller when over PICTURE_BYTES */
    public const PICTURE_WIDTH = 1600;
    public const PICTURE_BYTES = 400 * 1024;

    /**
     * Builds the package into $dir (made empty first).
     *
     * @param bool $assetFiles false: rows only (Check: what would go, without copying pictures)
     * @return array{manifest: array, report: array}
     */
    public function build(array $manifest, string $dir, bool $assetFiles = true): array
    {
        $sections = FeatureCatalog::sectionHandles($manifest);
        $pageBuilder = Site7Studio::getInstance()->getSettings()->matrixFieldUid;
        $schema = (new ThemeSchemaService())->capture($pageBuilder);
        $split = FeatureSchema::split($schema, $sections);
        if ($split['missing']) {
            throw new \Exception('These sections are not on this site: ' . implode(', ', $split['missing']) . '.');
        }

        self::emptyDir($dir);
        $featureSchema = [
            'formatVersion' => $schema['formatVersion'],
            'sourceSites' => $schema['sourceSites'],
            'sourceSiteGroups' => $schema['sourceSiteGroups'],
            'pageBuilderField' => null,
            'pageBuilderEntryTypes' => [],
            'items' => $split['own'],
            'needs' => $split['needs'],
        ];
        file_put_contents("$dir/" . self::SCHEMA_FILE, self::json($featureSchema));

        $sectionUids = [];
        foreach ($split['own'] as $item) {
            if (str_starts_with($item['path'], 'sections.')) {
                $sectionUids[] = substr($item['path'], strlen('sections.'));
            }
        }
        $page = $this->listPage($manifest);
        $content = (new SiteKitContent())->exportToDir($dir, $sectionUids, false, $page ? [(int) $page->id] : [], $assetFiles);

        // Before pictures are made smaller (their rows change with them): a Check, which copies none, gets the same
        $manifest['fingerprint'] = self::fingerprint($dir);
        file_put_contents("$dir/manifest.json", self::json($manifest));
        $shrunk = $assetFiles ? $this->shrinkPictures("$dir/" . self::CONTENT_DIR) : 0;

        [$files, $bytes] = self::size($dir);
        $kinds = [];
        foreach ($split['own'] as $item) {
            $kinds[strstr($item['path'], '.', true)][] = (string) $item['handle'];
        }

        return ['manifest' => $manifest, 'report' => [
            'own' => $kinds,
            'needs' => array_column($split['needs'], 'handle', 'path'),
            'entries' => (int) ($content['counts']['entries'] ?? 0),
            'assets' => (int) ($content['counts']['assets'] ?? 0),
            'assetFiles' => (int) $content['assetFiles'],
            'shrunk' => $shrunk,
            'skipped' => $content['skipped'],
            'listPage' => $page?->title,
            'files' => $files,
            'bytes' => $bytes,
            'tooBig' => $files > PackageZip::MAX_FILES || $bytes > PackageZip::MAX_BYTES,
        ]];
    }

    /**
     * Check: what would go, and whether it differs from the library's version (by fingerprint). Nothing is written.
     */
    public function check(array $manifest): array
    {
        $dir = $this->tempDir();
        try {
            $built = $this->build($manifest, $dir, false);
        } finally {
            self::removeDir($dir);
        }
        $library = FeatureCatalog::find((string) $manifest['handle']);
        $built['report']['changed'] = $library === null || ($library['manifest']['fingerprint'] ?? null) !== $built['manifest']['fingerprint'];

        return $built['report'];
    }

    /**
     * Writes the package into the library folder (the repo), keeping its preview picture unless a new one is given.
     */
    public function write(array $manifest, ?string $preview = null): array
    {
        if (!LibraryFolder::isRepo()) {
            throw new \Exception('The library folder is not the library repo: download the package instead.');
        }
        $root = LibraryFolder::path() . '/' . FeatureCatalog::FOLDER;
        $handle = (string) $manifest['handle'];
        if (!LibraryFolder::validHandle($handle)) {
            throw new \Exception("\"$handle\" is not a handle.");
        }
        $final = "$root/$handle";
        $staging = "$root/.$handle.new";
        $built = $this->build($manifest, $staging);
        if ($built['report']['tooBig']) {
            self::removeDir($staging);
            throw new \Exception('The package is too big: ' . $built['report']['files'] . ' files, ' . round($built['report']['bytes'] / 1048576, 1) . ' MB.');
        }
        $picture = $preview ?? (is_file("$final/" . LibraryFolder::PREVIEW) ? "$final/" . LibraryFolder::PREVIEW : null);
        if ($picture) {
            copy($picture, "$staging/" . LibraryFolder::PREVIEW);
        }
        $old = "$root/.$handle.old";
        self::removeDir($old);
        if (is_dir($final) && !rename($final, $old)) {
            self::removeDir($staging);
            throw new \Exception("Could not move the old package aside.");
        }
        if (!rename($staging, $final)) {
            if (is_dir($old)) {
                rename($old, $final);
            }
            throw new \Exception('Could not put the new package in place.');
        }
        self::removeDir($old);

        return $built;
    }

    /** The package as a zip (features/<handle>/…), for a library folder that is not the repo. Returns its path. */
    public function zip(array $manifest, ?string $preview = null): string
    {
        $handle = (string) $manifest['handle'];
        $dir = $this->tempDir();
        try {
            $built = $this->build($manifest, "$dir/" . FeatureCatalog::FOLDER . "/$handle");
            if ($built['report']['tooBig']) {
                throw new \Exception('The package is too big for a zip.');
            }
            if ($preview && is_file($preview)) {
                copy($preview, "$dir/" . FeatureCatalog::FOLDER . "/$handle/" . LibraryFolder::PREVIEW);
            }
            $zipPath = Craft::$app->getPath()->getTempPath() . "/feature-$handle-" . ($manifest['version'] ?? '') . '.zip';
            @unlink($zipPath);
            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE) !== true) {
                throw new \Exception('Could not make the zip.');
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $zip->addFile($file->getPathname(), ltrim(substr($file->getPathname(), strlen($dir)), '/'));
                }
            }
            $zip->close();
        } finally {
            self::removeDir($dir);
        }

        return $zipPath;
    }

    /**
     * Sample pictures at most PICTURE_WIDTH wide (originals are often camera-sized): each JPEG, PNG or WebP wider
     * than that, or bigger than PICTURE_BYTES, is made smaller in its own format, and its asset row gets the new
     * width, height and size. Videos and other files stay as they are. Returns how many were made smaller.
     */
    public function shrinkPictures(string $contentDir): int
    {
        $rowsFile = "$contentDir/tables/assets.json";
        $rows = is_file($rowsFile) ? (json_decode((string) file_get_contents($rowsFile), true) ?: []) : [];
        $count = 0;
        foreach ($rows as &$row) {
            $file = "$contentDir/assets/" . (int) $row['id'];
            if (($row['kind'] ?? '') !== 'image' || !in_array($row['mimeType'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true) || !is_file($file)) {
                continue;
            }
            if ((int) ($row['width'] ?? 0) <= self::PICTURE_WIDTH && filesize($file) <= self::PICTURE_BYTES) {
                continue;
            }
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$row['mimeType']];
            $out = "$file.small.$ext";
            try {
                $image = Craft::$app->getImages()->loadImage($file);
                if ($image->getWidth() > self::PICTURE_WIDTH) {
                    $image->scaleToFit(self::PICTURE_WIDTH, null, false);
                }
                $image->setQuality(80);
                $image->saveAs($out);
            } catch (\Throwable $e) {
                Craft::warning("Feature picture {$row['id']}: {$e->getMessage()}", __METHOD__);
                @unlink($out);
                continue;
            }
            if (!is_file($out) || filesize($out) >= filesize($file)) {
                @unlink($out); // no smaller: the original stays
                continue;
            }
            rename($out, $file);
            [$width, $height] = @getimagesize($file) ?: [$row['width'], $row['height']];
            $row['width'] = $width;
            $row['height'] = $height;
            $row['size'] = filesize($file);
            $count++;
        }
        unset($row);
        if ($count) {
            file_put_contents($rowsFile, json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return $count;
    }

    /** The feature's list page on this site, or null */
    public function listPage(array $manifest): ?Entry
    {
        $slug = $manifest['listPage']['slug'] ?? null;

        return is_string($slug) ? Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($slug)->status(null)->one() : null;
    }

    /**
     * What a package holds, as one hash: its schema items and its content rows (SiteKitContent::signatures, so
     * timestamps and IDs of rows, which change on every export, don't count)
     */
    public static function fingerprint(string $dir): string
    {
        $schema = json_decode((string) @file_get_contents("$dir/" . self::SCHEMA_FILE), true) ?: [];
        $signatures = is_dir("$dir/" . self::CONTENT_DIR) ? SiteKitContent::signatures("$dir/" . self::CONTENT_DIR) : [];
        ksort($signatures);

        return md5(json_encode([$schema['items'] ?? [], $schema['needs'] ?? [], $signatures], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function tempDir(): string
    {
        return Craft::$app->getPath()->getTempPath() . '/site7-feature-' . bin2hex(random_bytes(6));
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** @return array{0: int, 1: int} files, bytes */
    private static function size(string $dir): array
    {
        $files = 0;
        $bytes = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files++;
                $bytes += $file->getSize();
            }
        }

        return [$files, $bytes];
    }

    private static function emptyDir(string $dir): void
    {
        self::removeDir($dir);
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \Exception("Could not make $dir.");
        }
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
