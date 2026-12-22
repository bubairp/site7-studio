<?php

namespace site7\studio\services\features;

use Craft;
use craft\elements\Entry;
use site7\studio\services\sections\LibraryFolder;

/**
 * A feature on this site (docs/65): installed (all its sections are here), partly (some) or not installed, with
 * each section's entries, its list page and its Entry templates.
 */
final class FeatureStatus
{
    public const INSTALLED = 'installed';
    public const PARTLY = 'partly';
    public const NONE = 'none';
    /** The section the list pages are in */
    public const PAGES_SECTION = 'standardPages';
    /** What a feature package holds besides its manifest (written by step 2) */
    public const SCHEMA_FILE = 'schema.json';
    public const CONTENT_FILE = 'content/meta.json';

    /** The state from how many of a feature's sections are here */
    public static function state(int $present, int $total): string
    {
        return match (true) {
            $total > 0 && $present >= $total => self::INSTALLED,
            $present > 0 => self::PARTLY,
            default => self::NONE,
        };
    }

    /**
     * @return array{state: string, record: ?array, update: bool, sections: array, entries: int, listPage: ?Entry, templates: array, schema: bool, content: bool}
     */
    public static function of(array $feature): array
    {
        $entries = Craft::$app->getEntries();
        $sections = [];
        $present = 0;
        $total = 0;
        foreach ($feature['manifest']['sections'] ?? [] as $s) {
            $handle = is_array($s) ? (string) ($s['handle'] ?? '') : '';
            if ($handle === '') {
                continue;
            }
            $section = $entries->getSectionByHandle($handle);
            $count = $section ? (int) Entry::find()->sectionId($section->id)->status(null)->count() : 0;
            $sections[] = [
                'handle' => $handle,
                'heading' => (string) ($s['heading'] ?? ''),
                'section' => $section,
                'entries' => $count,
            ];
            $total++;
            $present += $section ? 1 : 0;
        }

        $slug = $feature['manifest']['listPage']['slug'] ?? null;
        $templates = [];
        foreach ($feature['manifest']['entryTemplates'] ?? [] as $handle) {
            if (is_string($handle)) {
                $templates[$handle] = [
                    'package' => LibraryFolder::find('template', $handle),
                    'entry' => LibraryFolder::installed('template', $handle),
                ];
            }
        }

        $record = FeatureUpdater::record((string) ($feature['handle'] ?? ''));

        return [
            'state' => self::state($present, $total),
            'record' => $record,
            'update' => FeatureUpdater::available($feature['manifest'] ?? [], $record),
            'sections' => $sections,
            'entries' => array_sum(array_column($sections, 'entries')),
            'listPage' => is_string($slug) && $entries->getSectionByHandle(self::PAGES_SECTION)
                ? Entry::find()->section(self::PAGES_SECTION)->slug($slug)->status(null)->one()
                : null,
            'templates' => $templates,
            'schema' => is_file($feature['dir'] . '/' . self::SCHEMA_FILE),
            'content' => is_file($feature['dir'] . '/' . self::CONTENT_FILE),
        ];
    }
}
