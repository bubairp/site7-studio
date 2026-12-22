<?php

namespace site7\studio\services\sections;

use Craft;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use craft\helpers\Image;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * A library package as a .zip (docs/64 §6). On a site whose library folder is not the library repo (a live site)
 * Add to library gives the package as a zip; a library maker imports it on a team machine (Library → Import package).
 *
 * In the zip: <sections|cards|templates>/<handle>/manifest.json, content.json, preview.webp, images/*.
 */
final class PackageZip
{
    /** At most this many files and bytes (unpacked) in a zip that is imported. */
    public const MAX_FILES = 400;
    public const MAX_BYTES = 80 * 1024 * 1024;
    /** What a package's images/ may hold. */
    private const IMAGE_EXT = ['webp', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'mp4', 'webm'];

    /**
     * Builds the package of an entry into a zip in runtime storage; the caller sends it and deletes it.
     *
     * @param string|null $preview a preview picture to put in it
     * @return string the zip file
     */
    public function build(Entry $root, string $handle, array $meta, ?string $preview): string
    {
        $type = PackageWriter::typeOf($root);
        $work = Craft::$app->getPath()->getRuntimePath() . '/site7-library-zip/' . StringHelper::randomString(12);
        $folder = LibraryFolder::TYPES[$type];
        try {
            FileHelper::createDirectory($work . '/' . $folder);
            (new PackageWriter())->write($root, $work . '/' . $folder, $handle, $meta);
            if ($preview !== null && is_file($preview)) {
                copy($preview, "$work/$folder/$handle/" . LibraryFolder::PREVIEW);
            }
            $zipFile = $work . '.zip';
            $zip = new \ZipArchive();
            if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('The zip could not be made.');
            }
            foreach (FileHelper::findFiles("$work/$folder/$handle") as $file) {
                $zip->addFile($file, "$folder/$handle/" . substr(str_replace('\\', '/', $file), strlen("$work/$folder/$handle/")));
            }
            $zip->close();

            return $zipFile;
        } finally {
            FileHelper::removeDirectory($work);
        }
    }

    /**
     * Where a file in an imported zip goes: [type, handle, path in the package], or null when it may not be in one.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    public static function place(string $name): ?array
    {
        $folders = implode('|', LibraryFolder::TYPES);
        $ext = implode('|', self::IMAGE_EXT);
        if (!preg_match("#^($folders)/([a-z0-9]+(?:-[a-z0-9]+)*)/(manifest\\.json|content\\.json|preview\\.webp|images/[A-Za-z0-9][A-Za-z0-9._-]*\\.($ext))$#", $name, $m)
            || str_contains($m[3], '..')) {
            return null;
        }

        return [(string) array_search($m[1], LibraryFolder::TYPES, true), $m[2], $m[3]];
    }

    /**
     * Puts a package zip into the library folder. A package that is there already is replaced only by a newer
     * version.
     *
     * @return array{type: string, handle: string, version: string, title: string, replaced: bool}
     * @throws \RuntimeException with a message for the page
     */
    public function import(string $zipFile, string $library): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException(Craft::t('site7-studio', 'That is not a zip file.'));
        }
        try {
            $files = $this->files($zip);
            [$type, $handle] = $files['package'];
            $manifest = $this->json($zip, $files['index']['manifest.json'] ?? null, 'manifest.json');
            $this->json($zip, $files['index']['content.json'] ?? null, 'content.json');

            $version = (string) ($manifest['version'] ?? '');
            if (($manifest['handle'] ?? null) !== $handle || ($manifest['type'] ?? $type) !== $type || !PackageVersion::valid($version)) {
                throw new \RuntimeException(Craft::t('site7-studio', 'Its manifest.json does not match the package (handle, type or version).'));
            }
            foreach ($manifest['images'] ?? [] as $image) {
                if (!isset($files['index'][(string) ($image['file'] ?? '')])) {
                    throw new \RuntimeException(Craft::t('site7-studio', 'A picture it lists is not in the zip: {file}', ['file' => (string) ($image['file'] ?? '')]));
                }
            }
            $old = $this->manifestAt("$library/" . LibraryFolder::TYPES[$type] . "/$handle");
            if ($old !== null && !PackageVersion::newer($version, (string) ($old['version'] ?? '0.0.0'))) {
                throw new \RuntimeException(Craft::t('site7-studio', 'The library has “{handle}” {old} already. The zip has {version}: only a newer version can replace it.', [
                    'handle' => $handle, 'old' => (string) ($old['version'] ?? ''), 'version' => $version,
                ]));
            }

            // Unpacked next to the library (same disk), then put in place
            $stage = "$library/.import-" . StringHelper::randomString(10);
            $target = "$library/" . LibraryFolder::TYPES[$type] . "/$handle";
            try {
                foreach ($files['index'] as $path => $i) {
                    self::mkdir(dirname("$stage/$path"));
                    $data = $zip->getFromIndex($i);
                    if ($data === false || file_put_contents("$stage/$path", $data) === false) {
                        throw new \RuntimeException(Craft::t('site7-studio', 'It could not be unpacked: {file}', ['file' => $path]));
                    }
                    if (str_ends_with(strtolower($path), '.svg')) {
                        Image::cleanImageByPath("$stage/$path");
                    }
                }
                self::mkdir(dirname($target));
                // The old one is moved aside first, and back if the new one can't go in
                $aside = is_dir($target) ? "$library/.import-old-" . StringHelper::randomString(10) : null;
                if ($aside !== null && !@rename($target, $aside)) {
                    throw new \RuntimeException(Craft::t('site7-studio', 'It could not be put in the library folder.'));
                }
                if (!@rename($stage, $target)) {
                    if ($aside !== null) {
                        @rename($aside, $target);
                    }
                    throw new \RuntimeException(Craft::t('site7-studio', 'It could not be put in the library folder.'));
                }
                if ($aside !== null) {
                    self::rmdir($aside);
                }
            } finally {
                self::rmdir($stage);
            }

            return ['type' => $type, 'handle' => $handle, 'version' => $version, 'title' => (string) ($manifest['title'] ?? $handle), 'replaced' => $old !== null];
        } finally {
            $zip->close();
        }
    }

    /**
     * The zip's files by path in the package, all of one package, within the limits.
     *
     * @return array{package: array{0: string, 1: string}, index: array<string, int>}
     */
    private function files(\ZipArchive $zip): array
    {
        if ($zip->numFiles > self::MAX_FILES) {
            throw new \RuntimeException(Craft::t('site7-studio', 'The zip has too many files.'));
        }
        $package = null;
        $index = [];
        $bytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) ($stat['name'] ?? '');
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            $place = self::place($name);
            if ($place === null) {
                throw new \RuntimeException(Craft::t('site7-studio', 'The zip has a file that is not part of a package: {file}', ['file' => $name]));
            }
            if ($package !== null && ($package[0] !== $place[0] || $package[1] !== $place[1])) {
                throw new \RuntimeException(Craft::t('site7-studio', 'The zip holds more than one package.'));
            }
            $package = [$place[0], $place[1]];
            $bytes += (int) ($stat['size'] ?? 0);
            if ($bytes > self::MAX_BYTES) {
                throw new \RuntimeException(Craft::t('site7-studio', 'The zip is too big.'));
            }
            $index[$place[2]] = $i;
        }
        if ($package === null) {
            throw new \RuntimeException(Craft::t('site7-studio', 'The zip has no package in it.'));
        }

        return ['package' => $package, 'index' => $index];
    }

    private function json(\ZipArchive $zip, ?int $i, string $name): array
    {
        try {
            $data = $i === null ? null : Json::decode((string) $zip->getFromIndex($i));
        } catch (\Throwable) {
            $data = null;
        }
        if (!is_array($data)) {
            throw new \RuntimeException(Craft::t('site7-studio', 'Its {file} is missing or not valid.', ['file' => $name]));
        }

        return $data;
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException(Craft::t('site7-studio', 'It could not be put in the library folder.'));
        }
    }

    /** Removes a folder and what is in it (links are removed, not followed). */
    private static function rmdir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                self::rmdir("$dir/$item");
            }
        }
        @rmdir($dir);
    }

    private function manifestAt(string $dir): ?array
    {
        if (!is_file("$dir/manifest.json")) {
            return null;
        }
        try {
            $manifest = Json::decode((string) file_get_contents("$dir/manifest.json"));
        } catch (\Throwable) {
            return null;
        }

        return is_array($manifest) ? $manifest : ['version' => '0.0.0'];
    }
}
