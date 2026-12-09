<?php

namespace site7\studio\services\blocks;

use site7\studio\services\design\DesignLoader;
use yii\helpers\FileHelper;

/**
 * A block's folder in the theme (engine docs/25 step 4):
 * templates/_blocks/<block>/ next to templates/_blocks/<block>.twig, holding
 * parts/ (BlockParts), looks.json, fields.yaml and preview/.
 *
 * The package stays what everything reads at run time (Library, Agent 7, Page
 * Studio, installs, exports). The folder is where a block is worked on:
 * - looks.json and the screenshots (preview/looks/, preview/preview.png) are
 *   edited in the folder; sync() copies them into the package.
 * - fields.yaml and preview/preview-data.yaml come from the block's Craft
 *   entry type (Studio import and Sync From Source write them into the
 *   package); sync() copies them into the folder so the block's fields can be
 *   read next to its template. Edit fields in Craft, not in these files.
 */
final class BlockFolder
{
    /** Edited in the folder, copied into the package. preview/looks is a folder. */
    public const TO_PACKAGE = ['looks.json', 'preview/looks', 'preview/preview.png'];

    /** Written into the package from Craft, copied into the folder. */
    public const TO_FOLDER = ['fields.yaml', 'preview/preview-data.yaml'];

    /**
     * The block's folder, if it has one with any of the files above: the
     * site's own templates/_blocks/<block>/, else the base theme's.
     *
     * @param string[]|null $templateDirs default: the site's templates/, then the base theme's
     */
    public static function dir(string $block, ?array $templateDirs = null): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $block)) {
            return null;
        }
        foreach ($templateDirs ?? self::templateDirs() as $templates) {
            $dir = rtrim(str_replace('\\', '/', $templates), '/') . "/_blocks/{$block}";
            foreach ([...self::TO_PACKAGE, ...self::TO_FOLDER] as $name) {
                if (file_exists("{$dir}/{$name}")) {
                    return $dir;
                }
            }
        }

        return null;
    }

    /**
     * The entry type handle a package's block renders with: manifest.json
     * importedFrom.sourceHandle, else the first block in matrix.yaml.
     */
    public static function blockHandle(string $packageDir): ?string
    {
        $manifest = json_decode((string)@file_get_contents("{$packageDir}/manifest.json"), true);
        $handle = is_array($manifest) ? ($manifest['importedFrom']['sourceHandle'] ?? null) : null;
        if (!is_string($handle) || $handle === '') {
            $matrix = is_file("{$packageDir}/matrix.yaml") ? \Symfony\Component\Yaml\Yaml::parseFile("{$packageDir}/matrix.yaml") : null;
            $handle = $matrix['blocks'][0]['handle'] ?? null;
        }

        return is_string($handle) && $handle !== '' ? $handle : null;
    }

    /**
     * Files that differ between the folder and the package, as
     * "looks.json", "preview/looks/dark.png", "fields.yaml" (missing on
     * one side counts as different).
     *
     * @return string[]
     */
    public static function differences(string $folder, string $packageDir): array
    {
        $different = [];
        foreach ([...self::TO_PACKAGE, ...self::TO_FOLDER] as $name) {
            foreach (array_unique([...self::files("{$folder}/{$name}", $name), ...self::files("{$packageDir}/{$name}", $name)]) as $relative) {
                $a = "{$folder}/{$relative}";
                $b = "{$packageDir}/{$relative}";
                if (!is_file($a) || !is_file($b) || hash_file('sha256', $a) !== hash_file('sha256', $b)) {
                    $different[] = $relative;
                }
            }
        }
        sort($different, SORT_STRING);

        return $different;
    }

    /**
     * Brings the folder and the package in step: TO_PACKAGE folder ->
     * package (preview/looks mirrored, so a screenshot removed from the
     * folder goes from the package too), TO_FOLDER package -> folder. A file
     * the source side doesn't have is left alone on the other side.
     *
     * @return string[] what was copied, as "looks.json -> package"
     */
    public static function sync(string $folder, string $packageDir): array
    {
        $copied = [];
        foreach (self::TO_PACKAGE as $name) {
            $copied = [...$copied, ...array_map(fn($f) => "{$f} -> package", self::copy("{$folder}/{$name}", "{$packageDir}/{$name}", $name))];
        }
        foreach (self::TO_FOLDER as $name) {
            $copied = [...$copied, ...array_map(fn($f) => "{$f} -> folder", self::copy("{$packageDir}/{$name}", "{$folder}/{$name}", $name))];
        }

        return $copied;
    }

    /** @return string[] */
    private static function templateDirs(): array
    {
        $own = rtrim(str_replace('\\', '/', \Craft::$app->getPath()->getSiteTemplatesPath()), '/');

        return array_values(array_unique(array_filter([$own, DesignLoader::themeTemplatesPath()])));
    }

    /**
     * Copies $from to $to when they differ; a folder is mirrored (files only
     * in $to are removed). Nothing happens when $from isn't there.
     *
     * @return string[] the relative paths copied or removed
     */
    private static function copy(string $from, string $to, string $relative): array
    {
        if (is_file($from)) {
            if (is_file($to) && hash_file('sha256', $from) === hash_file('sha256', $to)) {
                return [];
            }
            FileHelper::createDirectory(dirname($to));
            copy($from, $to);

            return [$relative];
        }
        if (!is_dir($from)) {
            return [];
        }
        $changed = [];
        $wanted = self::files($from, $relative);
        foreach ($wanted as $file) {
            $sub = substr($file, strlen($relative));
            $changed = [...$changed, ...self::copy($from . $sub, $to . $sub, $file)];
        }
        foreach (self::files($to, $relative) as $file) {
            if (!in_array($file, $wanted, true)) {
                unlink($to . substr($file, strlen($relative)));
                $changed[] = "{$file} (removed)";
            }
        }

        return $changed;
    }

    /**
     * $path's files as paths starting with $relative: [$relative] for a file,
     * every file under it for a folder, [] when it isn't there.
     *
     * @return string[]
     */
    private static function files(string $path, string $relative): array
    {
        if (is_file($path)) {
            return [$relative];
        }
        if (!is_dir($path)) {
            return [];
        }
        $files = [];
        foreach (FileHelper::findFiles($path) as $file) {
            $files[] = $relative . substr(str_replace('\\', '/', $file), strlen(rtrim(str_replace('\\', '/', $path), '/')));
        }
        sort($files, SORT_STRING);

        return $files;
    }
}
