<?php

namespace site7\studio\services\theme;

use Craft;
use craft\db\Query;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureInstaller;
use site7\studio\services\features\FeatureUpdater;
use site7\studio\Site7Studio;

/**
 * Retired Theme parts (docs/65 §7): fields and entry types the Theme once had and dropped. A Theme update never
 * removes what a site has, so a site updated from an older Theme keeps them, unused. The library makers list them in
 * the base theme's retired.json (SOURCE); ThemeBuilder puts it in the package (FILE). Updates lists the ones this
 * site still has and removes them on request: backup first; a field still in a layout only with "take them out of
 * those layouts"; never a part the Theme or an installed feature still has, or an entry type something else uses.
 */
final class RetiredParts
{
    /** In the Theme package */
    public const FILE = 'retired.json';
    /** On the library's own site (the engine), relative to @root */
    public const SOURCE = 'themes/site7/retired.json';

    /** Project config keys whose items carry field layouts, with a label */
    private const LAYOUT_KINDS = [
        'entryTypes' => 'Entry type',
        'categoryGroups' => 'Category group',
        'tagGroups' => 'Tag group',
        'globalSets' => 'Global set',
        'volumes' => 'Volume',
    ];
    /** Project config keys that only name UIDs (not a use) */
    private const NOT_USES = ['users', 'elementSources', 'graphql', 'meta', FeatureInstaller::RECORD, 'dateModified'];

    /** The parts the installed Theme lists as retired (empty: a Theme from before 2.0.4, or none) */
    public static function listed(): array
    {
        $dir = self::themeDir();
        $data = $dir ? json_decode((string) @file_get_contents("$dir/" . self::FILE), true) : null;

        return self::parts(is_array($data) ? $data : []);
    }

    /** The parts of a retired.json, each with a path (fields.<uid> or entryTypes.<uid>) and a label */
    public static function parts(array $data): array
    {
        $parts = [];
        foreach ((array) ($data['parts'] ?? []) as $part) {
            $path = (string) ($part['path'] ?? '');
            if (preg_match('/^(fields|entryTypes)\.[0-9a-f-]{36}$/', $path)) {
                $parts[] = [
                    'path' => $path,
                    'label' => (string) ($part['label'] ?? $path),
                    'retiredIn' => (string) ($part['retiredIn'] ?? ''),
                    'note' => (string) ($part['note'] ?? ''),
                ];
            }
        }

        return $parts;
    }

    /**
     * What a removal would do, and what stops it. Nothing changes.
     *
     * @return array{errors: string[], parts: list<array{path: string, label: string, note: string, layouts: string[],
     *   entries: int, blocked: ?string}>}
     */
    public function check(): array
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $config = (array) $projectConfig->get();
        $here = array_values(array_filter(self::listed(), fn ($part) => $projectConfig->get($part['path']) !== null));
        $retiredPaths = array_column($here, 'path');
        $kept = self::stillShipped();

        $parts = [];
        foreach ($here as $part) {
            [$kind, $uid] = explode('.', $part['path'], 2);
            $blocked = null;
            if (isset($kept[$part['path']])) {
                $blocked = "{$kept[$part['path']]} still has it, so it stays.";
            }
            $layouts = [];
            $entries = 0;
            if ($kind === 'fields') {
                $layouts = array_values(self::layoutsWith($config, $uid, $retiredPaths));
                $field = Craft::$app->getFields()->getFieldByUid($uid);
                $entries = $field ? (int) (new Query())->from('{{%entries}}')->where(['fieldId' => $field->id])->count() : 0;
            } elseif ($blocked === null && ($uses = self::usedElsewhere($config, $retiredPaths, $uid))) {
                $blocked = 'Still used by ' . implode(', ', $uses) . ', so it stays.';
            }
            $parts[] = $part + ['layouts' => $layouts, 'entries' => $entries, 'blocked' => $blocked];
        }

        $errors = [];
        if ($parts && !Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $errors[] = 'Admin changes are off on this site: remove them on dev or staging, then deploy.';
        }

        return ['errors' => $errors, 'parts' => $parts];
    }

    /**
     * Removes the retired parts that can go: backup first, put back when a step fails.
     *
     * @param bool $outOfLayouts take a retired field out of the layouts that still have it (else it stops)
     * @return array{backup: ?string, removed: string[], kept: string[]}
     */
    public function remove(bool $outOfLayouts, ?callable $log = null): array
    {
        $log ??= static fn (string $line) => null;
        $check = $this->check();
        if ($check['errors']) {
            throw new \Exception(implode(' ', $check['errors']));
        }
        $go = array_values(array_filter($check['parts'], fn ($p) => $p['blocked'] === null));
        $kept = array_map(fn ($p) => "{$p['label']}: {$p['blocked']}", array_filter($check['parts'], fn ($p) => $p['blocked'] !== null));
        if (!$outOfLayouts && ($inLayouts = array_filter($go, fn ($p) => $p['layouts']))) {
            throw new \Exception('Still in a field layout: ' . implode('; ', array_map(fn ($p) => "{$p['label']} (" . implode(', ', $p['layouts']) . ')', $inLayouts))
                . '. Tick “Take them out of those layouts”, or take them out first.');
        }
        if (!$go) {
            return ['backup' => null, 'removed' => [], 'kept' => array_values($kept)];
        }

        $installer = new FeatureInstaller();
        $backup = $installer->backup('retired-parts');
        $log('Backup: ' . $backup);
        $projectConfig = Craft::$app->getProjectConfig();
        $removed = [];
        try {
            // Out of the layouts first, then the fields (a Matrix field's nested entries go with it), then entry types
            $retiredPaths = array_column($go, 'path');
            foreach ($go as $part) {
                [$kind, $uid] = explode('.', $part['path'], 2);
                if ($kind !== 'fields' || !$part['layouts']) {
                    continue;
                }
                foreach (array_keys(self::layoutsWith((array) $projectConfig->get(), $uid, $retiredPaths)) as $path) {
                    $projectConfig->set("$path.fieldLayouts", self::withoutField((array) $projectConfig->get("$path.fieldLayouts"), $uid), "Site7 Studio: retired {$part['label']} out of the layout");
                    $log("{$part['label']}: out of " . $path);
                }
            }
            foreach (['fields', 'entryTypes'] as $kind) {
                foreach ($go as $part) {
                    [$partKind, $uid] = explode('.', $part['path'], 2);
                    if ($partKind !== $kind) {
                        continue;
                    }
                    if ($kind === 'fields') {
                        $field = Craft::$app->getFields()->getFieldByUid($uid);
                        if ($field && !Craft::$app->getFields()->deleteField($field)) {
                            throw new \Exception("{$part['label']} could not be removed.");
                        }
                    } else {
                        $type = Craft::$app->getEntries()->getEntryTypeByUid($uid);
                        if ($type && !Craft::$app->getEntries()->deleteEntryType($type)) {
                            throw new \Exception("{$part['label']} could not be removed.");
                        }
                    }
                    $removed[] = $part['label'];
                    $log("{$part['label']}: removed");
                }
            }
            Craft::$app->getElements()->invalidateAllCaches();
        } catch (\Throwable $e) {
            $log('Failed: ' . $e->getMessage() . ' - putting the backup back');
            $installer->restore($backup);
            throw $e;
        }

        return ['backup' => $backup, 'removed' => $removed, 'kept' => array_values($kept)];
    }

    // ------------------------------------------------------------------ (static: tested)

    /**
     * The project config items whose field layout has this field, path => label; the retired items' own layouts
     * (the old Matrix's entry type) don't count.
     *
     * @param string[] $skipPaths
     * @return array<string, string>
     */
    public static function layoutsWith(array $config, string $fieldUid, array $skipPaths = []): array
    {
        $found = [];
        foreach (self::LAYOUT_KINDS as $kind => $kindLabel) {
            foreach ((array) ($config[$kind] ?? []) as $uid => $item) {
                $path = "$kind.$uid";
                if (in_array($path, $skipPaths, true) || !is_array($item)) {
                    continue;
                }
                foreach ((array) ($item['fieldLayouts'] ?? []) as $layout) {
                    foreach ((array) ($layout['tabs'] ?? []) as $tab) {
                        foreach ((array) ($tab['elements'] ?? []) as $el) {
                            if (($el['fieldUid'] ?? null) === $fieldUid) {
                                $found[$path] = "$kindLabel “" . ($item['name'] ?? $item['handle'] ?? $uid) . '”';
                                continue 4;
                            }
                        }
                    }
                }
            }
        }

        return $found;
    }

    /** Field layouts (uid => layout) without this field's elements */
    public static function withoutField(array $fieldLayouts, string $fieldUid): array
    {
        foreach ($fieldLayouts as $key => $layout) {
            foreach ((array) ($layout['tabs'] ?? []) as $t => $tab) {
                $fieldLayouts[$key]['tabs'][$t]['elements'] = array_values(array_filter(
                    (array) ($tab['elements'] ?? []),
                    fn ($el) => ($el['fieldUid'] ?? null) !== $fieldUid
                ));
            }
        }

        return $fieldLayouts;
    }

    /**
     * What else names this UID (a section, a field's settings…), left out: the retired parts themselves and the keys
     * that only name UIDs. Labels like “sections.<uid>”.
     *
     * @param string[] $retiredPaths
     * @return string[]
     */
    public static function usedElsewhere(array $config, array $retiredPaths, string $uid): array
    {
        foreach (self::NOT_USES as $key) {
            unset($config[$key]);
        }
        foreach ($retiredPaths as $path) {
            [$kind, $own] = explode('.', $path, 2);
            unset($config[$kind][$own]);
        }
        $uses = [];
        foreach ($config as $kind => $items) {
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $itemUid => $item) {
                if (str_contains((string) json_encode($item), $uid)) {
                    $uses[] = is_array($item) && isset($item['name']) ? "$kind “{$item['name']}”" : "$kind.$itemUid";
                }
            }
        }

        return $uses;
    }

    // ------------------------------------------------------------------ this site

    /** The installed Theme package's folder, or null */
    private static function themeDir(): ?string
    {
        $packageManager = Site7Studio::getInstance()->packageManager;
        foreach ($packageManager->getAllPackages() as $record) {
            if ($record->type === 'theme' && ($path = $packageManager->getPackagePath($record->handle)) && is_dir($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Paths the installed Theme or an installed feature still has, path => who */
    private static function stillShipped(): array
    {
        $kept = [];
        $dir = self::themeDir();
        $schema = $dir ? json_decode((string) @file_get_contents("$dir/" . ThemeSchemaService::FILE), true) : null;
        foreach ((array) ($schema['items'] ?? []) as $item) {
            $kept[(string) ($item['path'] ?? '')] = 'The Theme';
        }
        foreach (FeatureCatalog::all() as $feature) {
            if (FeatureUpdater::record($feature['handle']) === null) {
                continue;
            }
            foreach ((array) (FeatureInstaller::schema($feature['dir'])['items'] ?? []) as $item) {
                $kept[(string) ($item['path'] ?? '')] ??= 'The feature “' . ($feature['manifest']['title'] ?? $feature['handle']) . '”';
            }
        }

        return $kept;
    }
}
