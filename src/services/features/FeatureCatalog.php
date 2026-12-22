<?php

namespace site7\studio\services\features;

use site7\studio\services\sections\LibraryFolder;

/**
 * Site features (docs/65): optional parts of a site (Blog, Shop, People…) as library packages in
 * features/<handle>/ of the library folder. Each has a manifest.json (what it is: its sections and the Entries
 * sidebar heading each goes under, the features it uses, its list page, menu link, Entry templates and elements),
 * and from step 2 a schema.json and sample content.
 *
 * This reads and checks the manifests. A feature with a bad manifest is still listed, with its errors, so a broken
 * package is seen, not silently missing.
 */
final class FeatureCatalog
{
    public const FOLDER = 'features';
    public const FORMAT = 1;
    /** The Entries sidebar headings a feature's section can go under (docs/65 §0b) */
    public const HEADINGS = ['Content', 'Categories', 'Reviews', 'Pricing'];

    /**
     * Every feature in the library, sorted by title.
     *
     * @return array<int, array{handle: string, dir: string, manifest: array, errors: string[]}>
     */
    public static function all(?string $root = null): array
    {
        $root = rtrim($root ?? LibraryFolder::path(), '/') . '/' . self::FOLDER;
        $features = [];
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $handle = basename($dir);
            $file = $dir . '/manifest.json';
            $manifest = [];
            $errors = [];
            if (!is_file($file)) {
                $errors[] = 'manifest.json is missing.';
            } else {
                $manifest = json_decode((string) file_get_contents($file), true);
                if (!is_array($manifest)) {
                    $manifest = [];
                    $errors[] = 'manifest.json is not valid JSON.';
                } else {
                    $errors = self::check($manifest, $handle);
                }
            }
            $features[] = ['handle' => $handle, 'dir' => $dir, 'manifest' => $manifest, 'errors' => $errors];
        }

        // Across features: what a feature uses must be a feature; a section belongs to one feature
        $handles = array_column($features, 'handle');
        $owner = [];
        foreach ($features as &$feature) {
            foreach (self::list($feature['manifest']['uses'] ?? []) as $used) {
                if (is_string($used) && $used !== $feature['handle'] && !in_array($used, $handles, true)) {
                    $feature['errors'][] = "Uses \"$used\", which is not a feature in the library.";
                }
            }
            foreach (self::sectionHandles($feature['manifest']) as $section) {
                if (isset($owner[$section])) {
                    $feature['errors'][] = "Section \"$section\" is in \"{$owner[$section]}\" too.";
                } else {
                    $owner[$section] = $feature['handle'];
                }
            }
        }
        unset($feature);

        usort($features, fn ($a, $b) => strnatcasecmp((string) ($a['manifest']['title'] ?? $a['handle']), (string) ($b['manifest']['title'] ?? $b['handle'])));

        return $features;
    }

    public static function find(string $handle, ?string $root = null): ?array
    {
        foreach (self::all($root) as $feature) {
            if ($feature['handle'] === $handle) {
                return $feature;
            }
        }

        return null;
    }

    /** The handles of a manifest's sections */
    public static function sectionHandles(array $manifest): array
    {
        return array_values(array_filter(array_map(
            fn ($s) => is_array($s) && is_string($s['handle'] ?? null) ? $s['handle'] : null,
            self::list($manifest['sections'] ?? []),
        )));
    }

    /**
     * What is wrong with a manifest in the folder $folder (none: an empty list)
     *
     * @return string[]
     */
    public static function check(array $m, string $folder): array
    {
        $errors = [];
        if (!LibraryFolder::validHandle($folder)) {
            $errors[] = "The folder name \"$folder\" is not a handle (lower case letters, numbers and hyphens).";
        }
        if (($m['format'] ?? null) !== self::FORMAT) {
            $errors[] = 'format must be ' . self::FORMAT . '.';
        }
        if (($m['type'] ?? null) !== 'feature') {
            $errors[] = 'type must be "feature".';
        }
        if (($m['handle'] ?? null) !== $folder) {
            $errors[] = "handle must be the folder name, \"$folder\".";
        }
        if (!is_string($m['version'] ?? null) || !preg_match('/^\d+\.\d+\.\d+$/', $m['version'])) {
            $errors[] = 'version must look like 1.0.0.';
        }
        if (!is_string($m['title'] ?? null) || trim($m['title']) === '') {
            $errors[] = 'title is missing.';
        }
        if (isset($m['description']) && !is_string($m['description'])) {
            $errors[] = 'description must be text.';
        }

        $sections = $m['sections'] ?? null;
        if (!is_array($sections) || !array_is_list($sections) || $sections === []) {
            $errors[] = 'sections must list at least one section.';
        } else {
            $seen = [];
            foreach ($sections as $i => $s) {
                $h = is_array($s) ? ($s['handle'] ?? null) : null;
                if (!is_string($h) || !preg_match('/^[a-z][A-Za-z0-9]*$/', $h)) {
                    $errors[] = 'sections[' . $i . '] needs a section handle.';
                    continue;
                }
                if (isset($seen[$h])) {
                    $errors[] = "Section \"$h\" is listed twice.";
                }
                $seen[$h] = true;
                if (!in_array($s['heading'] ?? null, self::HEADINGS, true)) {
                    $errors[] = "Section \"$h\" needs a heading: " . implode(', ', self::HEADINGS) . '.';
                }
            }
        }

        foreach (['uses' => 'feature', 'entryTemplates' => 'template'] as $key => $what) {
            $value = $m[$key] ?? [];
            if (!is_array($value) || !array_is_list($value)) {
                $errors[] = "$key must be a list.";
                continue;
            }
            foreach ($value as $h) {
                if (!is_string($h) || !LibraryFolder::validHandle($h)) {
                    $errors[] = "$key: \"" . (is_scalar($h) ? $h : gettype($h)) . "\" is not a $what handle.";
                } elseif ($key === 'uses' && $h === $folder) {
                    $errors[] = 'A feature cannot use itself.';
                }
            }
        }
        $elements = $m['elements'] ?? [];
        if (!is_array($elements) || !array_is_list($elements)) {
            $errors[] = 'elements must be a list.';
        } else {
            foreach ($elements as $h) {
                if (!is_string($h) || !preg_match('/^el[A-Z][A-Za-z0-9]*$/', $h)) {
                    $errors[] = 'elements: "' . (is_scalar($h) ? $h : gettype($h)) . '" is not an element handle.';
                }
            }
        }

        $page = $m['listPage'] ?? null;
        if ($page !== null && (!is_array($page) || !is_string($page['slug'] ?? null) || !LibraryFolder::validHandle($page['slug'])
            || !is_string($page['title'] ?? null) || trim($page['title']) === '')) {
            $errors[] = 'listPage must be null or have a slug and a title.';
        }
        $menu = $m['menu'] ?? null;
        if ($menu !== null && (!is_array($menu) || !is_string($menu['label'] ?? null) || trim($menu['label']) === ''
            || !is_string($menu['url'] ?? null))) {
            $errors[] = 'menu must be null or have a label and a url.';
        }

        return $errors;
    }

    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }
}
