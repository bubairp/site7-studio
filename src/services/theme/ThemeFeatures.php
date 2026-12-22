<?php

namespace site7\studio\services\theme;

use Craft;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureInstaller;
use site7\studio\services\features\FeatureSchema;

/**
 * A Theme without the site features (docs/65 §7): Blog, People, Shop… come from Library → Features, never with the
 * Theme, so a new site starts with the default sections only and each feature has one way in and out.
 *
 * - Build: each feature's own parts (FeatureSchema::split, one feature at a time) leave the Theme's schema; parts
 *   two features share, or a feature shares with the base, stay (they are what the features "need"). Feature
 *   sections' settings content stays out too. The Entries sidebar stays whole: Craft skips a section that isn't
 *   there, and an installed feature's sections keep their place when the Theme updates.
 * - Update: the content of feature sections is never compared, so an update from a Theme that still had it
 *   doesn't trash a feature's entries.
 */
final class ThemeFeatures
{
    /**
     * The library's features with sections on this site.
     *
     * @return array<string, array{version: string, sections: string[]}>
     */
    public static function onThisSite(): array
    {
        $entries = Craft::$app->getEntries();
        $out = [];
        foreach (FeatureCatalog::all() as $feature) {
            $here = array_values(array_filter(
                FeatureCatalog::sectionHandles($feature['manifest']),
                fn (string $handle) => $entries->getSectionByHandle($handle) !== null
            ));
            if ($here) {
                $out[$feature['handle']] = ['version' => (string) ($feature['manifest']['version'] ?? ''), 'sections' => $here];
            }
        }

        return $out;
    }

    /**
     * The schema without each feature's own parts.
     *
     * @param array<string, string[]> $sectionLists feature handle => its section handles
     * @return array{schema: array, dropped: string[]} dropped: project config paths
     */
    public static function withoutFeatureItems(array $schema, array $sectionLists): array
    {
        $drop = [];
        foreach ($sectionLists as $sections) {
            foreach (FeatureSchema::split($schema, $sections)['own'] as $item) {
                $drop[(string) $item['path']] = true;
            }
        }
        $schema['items'] = array_values(array_filter($schema['items'] ?? [], fn ($item) => !isset($drop[(string) $item['path']])));

        return ['schema' => $schema, 'dropped' => array_keys($drop)];
    }

    /**
     * IDs in a content folder (a Theme's content/) of the entries in these sections, with what is nested in them
     * and the pictures and categories they use.
     *
     * @param string[] $sectionUids
     * @return int[]
     */
    public static function contentIds(string $dir, array $sectionUids): array
    {
        if (!$sectionUids || !is_dir("$dir/content/tables")) {
            return [];
        }
        $rows = FeatureInstaller::contentRows("$dir");

        return FeatureInstaller::withOwnedAndRelated($rows, FeatureInstaller::topEntryIds($rows, $sectionUids));
    }
}
