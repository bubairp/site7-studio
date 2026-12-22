<?php

namespace site7\studio\services\features;

use site7\studio\services\theme\ThemeSchemaService;

/**
 * Which parts of a site's structure belong to a feature (docs/65 §2). From a ThemeSchemaService::capture() schema:
 *
 * - own: the feature's sections, and the entry types, fields (Matrix ones with their nested entry types) and
 *   structures only they reach. These go into the feature's schema.json; uninstalling removes them.
 * - needs: what they reach that something else on the site uses too (Image, Plain Text, SEO, the page builder…).
 *   That is the base theme's; a site must have it before the feature installs.
 *
 * Walking stops at sections: a field that may link to another section (Post Author → People) does not take that
 * section in. A feature links to other features (manifest "uses") but works without them.
 */
final class FeatureSchema
{
    /** What is outside the feature and keeps things shared: every other section, and these */
    private const OUTSIDE_KINDS = ['sections', 'globalSets', 'categoryGroups', 'tagGroups', 'volumes'];

    /**
     * @param array $schema a capture() schema (items in dependency order)
     * @param string[] $sectionHandles the feature's sections
     * @return array{own: array, needs: array<int, array{path: string, handle: string}>, missing: string[]}
     */
    public static function split(array $schema, array $sectionHandles): array
    {
        $items = [];
        $index = [];
        foreach ($schema['items'] ?? [] as $item) {
            $path = (string) $item['path'];
            $items[$path] = $item;
            [$kind, $key] = explode('.', $path, 2) + [1 => ''];
            $index[$kind === 'fs' ? "fs:$key" : $key] = $path;
        }
        $refs = [];
        foreach ($items as $path => $item) {
            $refs[$path] = array_values(array_filter(
                ThemeSchemaService::references($path, (array) ($item['config'] ?? []), $index),
                fn ($p) => isset($items[$p]) && !str_starts_with($p, 'sections.'),
            ));
        }
        $walk = function (array $roots) use ($refs): array {
            $seen = [];
            $stack = $roots;
            while ($stack) {
                $path = array_pop($stack);
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                foreach ($refs[$path] ?? [] as $next) {
                    $stack[] = $next;
                }
            }

            return $seen;
        };

        $featureRoots = [];
        $outsideRoots = [];
        $found = [];
        foreach ($items as $path => $item) {
            $kind = strstr($path, '.', true);
            if ($kind === 'sections' && in_array($item['handle'] ?? null, $sectionHandles, true)) {
                $featureRoots[] = $path;
                $found[] = $item['handle'];
            } elseif (in_array($kind, self::OUTSIDE_KINDS, true)) {
                $outsideRoots[] = $path;
            }
        }
        // The page builder's field (and through it every element) is the base theme's
        if (!empty($schema['pageBuilderField']) && isset($items['fields.' . $schema['pageBuilderField']])) {
            $outsideRoots[] = 'fields.' . $schema['pageBuilderField'];
        }

        $feature = $walk($featureRoots);
        $outside = $walk($outsideRoots);
        $own = [];
        $needs = [];
        foreach ($items as $path => $item) { // dependency order kept
            if (!isset($feature[$path])) {
                continue;
            }
            if (isset($outside[$path])) {
                $needs[] = ['path' => $path, 'handle' => (string) ($item['handle'] ?? '')];
            } else {
                $own[] = $item;
            }
        }

        return [
            'own' => $own,
            'needs' => $needs,
            'missing' => array_values(array_diff($sectionHandles, $found)),
        ];
    }
}
