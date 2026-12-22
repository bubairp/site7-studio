<?php

namespace site7\studio\services\sections;

use Craft;
use craft\elements\Entry;
use craft\helpers\App;
use craft\helpers\Json;

/**
 * The section library on this site (Site7 Engine docs/28 §4–5): a folder laid out like the site7-library repo,
 * sections/<handle>/, cards/<handle>/ and templates/<handle>/ (Entry templates), each with manifest.json,
 * content.json and images/.
 *
 * Where it is: the SITE7_SECTION_LIBRARY env var, else storage/site7-library. On a client site deploy fills it
 * (from Commerce24); on a developer's machine it is a copy of the repo.
 */
final class LibraryFolder
{
    public const TYPES = ['section' => 'sections', 'card' => 'cards', 'template' => 'templates'];
    /** Where an installed package lives: section handle by package type. */
    public const INSTALL_SECTIONS = ['section' => 'builderSaved', 'card' => 'customCards', 'template' => 'entryTemplates'];
    /** The Matrix field that holds an installed package's rows (Containers), by package type. */
    public const ROW_FIELDS = ['section' => 'builderSavedRow', 'card' => 'builderSavedRow', 'template' => 'templateRows'];

    /** A package type from a request value; anything else is a section. */
    public static function type(mixed $value): string
    {
        return is_string($value) && isset(self::TYPES[$value]) ? $value : 'section';
    }

    /**
     * Whether the folder is the library repo (a git checkout we can write to): Add to library writes there. Else
     * (a live site, whose copy comes with deploy) Add to library gives a zip instead (docs/64 §6).
     */
    public static function isRepo(): bool
    {
        return file_exists(self::path() . '/.git') && is_writable(self::path());
    }

    /** @var array<string, array>|null */
    private static ?array $cache = null;

    public static function path(): string
    {
        $configured = App::env('SITE7_SECTION_LIBRARY');

        return rtrim(str_replace('\\', '/', (string) Craft::getAlias(is_string($configured) && $configured !== '' ? $configured : '@storage/site7-library')), '/');
    }

    /**
     * Every package of a type, sorted by title.
     *
     * @return array<int, array{handle: string, type: string, dir: string, manifest: array}>
     */
    public static function packages(string $type): array
    {
        if (!isset(self::TYPES[$type])) {
            return [];
        }
        if (self::$cache === null) {
            self::$cache = [];
            foreach (self::TYPES as $t => $folder) {
                self::$cache[$t] = [];
                foreach (glob(self::path() . "/$folder/*/manifest.json") ?: [] as $file) {
                    try {
                        $manifest = Json::decode((string) file_get_contents($file));
                    } catch (\Throwable) {
                        continue;
                    }
                    $handle = basename(dirname($file));
                    if (!is_array($manifest) || !self::validHandle($handle)) {
                        continue;
                    }
                    self::$cache[$t][] = ['handle' => $handle, 'type' => $t, 'dir' => dirname($file), 'manifest' => $manifest];
                }
                usort(self::$cache[$t], fn ($a, $b) => strnatcasecmp((string) ($a['manifest']['title'] ?? $a['handle']), (string) ($b['manifest']['title'] ?? $b['handle'])));
            }
        }

        return self::$cache[$type] ?? [];
    }

    /** A screenshot of the package as a page shows it (made by the library's preview script), shown first when there is one. */
    public const PREVIEW = 'preview.webp';

    /**
     * The picture a package's card shows, relative to its folder: the preview screenshot when there is one,
     * else the first of its own pictures; null when it has neither.
     */
    public static function picture(array $package): ?string
    {
        if (is_file(rtrim((string) $package['dir'], '/') . '/' . self::PREVIEW)) {
            return self::PREVIEW;
        }
        $file = (string) ($package['manifest']['images'][0]['file'] ?? '');

        return $file !== '' ? $file : null;
    }

    public static function find(string $type, string $handle): ?array
    {
        foreach (self::packages($type) as $package) {
            if ($package['handle'] === $handle) {
                return $package;
            }
        }

        return null;
    }

    /** The Saved Section / Custom Card a package was installed as (its slug is the package handle). */
    public static function installed(string $type, string $handle): ?Entry
    {
        $section = self::INSTALL_SECTIONS[$type] ?? null;

        return $section ? Entry::find()->section($section)->slug($handle)->status(null)->one() : null;
    }

    /** Installed entries of a type, by package handle (one query for a whole list). */
    public static function installedAll(string $type): array
    {
        $section = self::INSTALL_SECTIONS[$type] ?? null;
        $out = [];
        foreach ($section ? Entry::find()->section($section)->status(null)->all() : [] as $entry) {
            if ($entry->slug) {
                $out[$entry->slug] = $entry;
            }
        }

        return $out;
    }

    public static function validHandle(string $handle): bool
    {
        return (bool) preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $handle);
    }
}
