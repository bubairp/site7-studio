<?php

namespace site7\studio\services\features;

use Craft;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\PackageVersion;
use site7\studio\services\theme\ThemeSchemaService;

/**
 * Updates an installed feature to the library's version (docs/65 §5). Adds only: new sections, entry types and
 * fields; fields the package added to an entry type's layout (the site's own layout and order stay); dropdown
 * options the package added; entry types it added to a section; Entry templates not installed yet. It never changes
 * or removes what the site has: settings the package changed are listed as kept. No entries come with an update.
 */
final class FeatureUpdater
{
    private const KINDS = [
        'sections' => 'Section',
        'entryTypes' => 'Entry type',
        'fields' => 'Field',
        'categoryGroups' => 'Category group',
        'tagGroups' => 'Tag group',
        'volumes' => 'Volume',
        'fs' => 'Filesystem',
        'globalSets' => 'Global set',
    ];

    /** What was installed (FeatureInstaller's record), or null (a site that had the feature before step 3) */
    public static function record(string $handle): ?array
    {
        $record = Craft::$app->getProjectConfig()->get(FeatureInstaller::RECORD . '.' . $handle);

        return is_array($record) ? $record : null;
    }

    /** The library has a newer version than the one installed */
    public static function available(array $manifest, ?array $record): bool
    {
        if (!$record) {
            return false;
        }
        $new = (string) ($manifest['version'] ?? '');
        $old = (string) ($record['version'] ?? '');
        if ($new !== '' && $old !== '' && PackageVersion::valid($new) && PackageVersion::valid($old)) {
            return PackageVersion::newer($new, $old);
        }

        return ($manifest['fingerprint'] ?? '') !== '' && ($record['fingerprint'] ?? '') !== ($manifest['fingerprint'] ?? '');
    }

    /**
     * What an update would do, and what stops it. Nothing changes.
     *
     * @return array{errors: string[], notes: string[], from: ?string, to: string, add: string[], layouts: string[],
     *   options: string[], sectionTypes: string[], kept: string[], templates: string[], changes: int}
     */
    public function check(array $feature): array
    {
        $m = $feature['manifest'];
        $errors = $feature['errors'];
        $notes = [];
        $report = [
            'from' => self::record($feature['handle'])['version'] ?? null, 'to' => (string) ($m['version'] ?? ''),
            'add' => [], 'layouts' => [], 'options' => [], 'sectionTypes' => [], 'kept' => [], 'templates' => [], 'changes' => 0,
        ];

        if (!is_file($feature['dir'] . '/' . FeatureBuilder::SCHEMA_FILE)) {
            $errors[] = 'The package has no schema yet: the library team builds it first.';

            return ['errors' => $errors, 'notes' => $notes] + $report;
        }
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $errors[] = 'Admin changes are off on this site: update it on dev or staging, then deploy.';
        }
        if (FeatureStatus::of($feature)['state'] !== FeatureStatus::INSTALLED) {
            $errors[] = 'It isn’t installed on this site: install it instead.';
        }

        $schema = FeatureInstaller::schema($feature['dir']);
        if ($needs = FeatureInstaller::missingNeeds($schema)) {
            $errors[] = $needs;
        }
        $service = new ThemeSchemaService();
        $schema = $service->forThisSite($schema);
        $plan = $service->plan($schema);
        $errors = array_merge($errors, $plan['conflicts'], $plan['missingTypes']);
        $created = array_flip(array_column($plan['create'], 'path'));
        foreach ($plan['create'] as $item) {
            $report['add'][] = self::label((string) $item['path'], $item['config']);
            if (str_starts_with((string) $item['path'], 'sections.')) {
                $notes[] = self::label((string) $item['path'], $item['config']) . ' is new: it starts empty (an update brings no entries).';
            }
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $here = fn (string $path) => isset($created[$path]) || $projectConfig->get($path) !== null;
        $merges = $this->merges($schema, $here);
        foreach ($merges['merges'] as $merge) {
            $report[$merge['kind']][] = $merge['label'] . ': ' . implode(', ', $merge['added']);
        }
        $report['kept'] = $merges['kept'];

        foreach (FeatureCatalog::list($m['entryTemplates'] ?? []) as $handle) {
            if (is_string($handle) && !LibraryFolder::installed('template', $handle)) {
                if (LibraryFolder::find('template', $handle)) {
                    $report['templates'][] = $handle;
                } else {
                    $notes[] = "Entry template “{$handle}” isn’t in the library: its entries use the theme’s page.";
                }
            }
        }
        $report['changes'] = count($report['add']) + count($report['layouts']) + count($report['options'])
            + count($report['sectionTypes']) + count($report['templates']);

        return ['errors' => array_values(array_unique($errors)), 'notes' => $notes] + $report;
    }

    /**
     * Updates it. $log gets a line per step.
     *
     * @return array{check: array, backup: string, notes: string[]}
     * @throws \Exception when the check fails, or a step fails (the backup is put back first)
     */
    public function update(array $feature, ?callable $log = null): array
    {
        $log ??= static fn (string $line) => null;
        $check = $this->check($feature);
        if ($check['errors']) {
            throw new \Exception(implode(' ', $check['errors']));
        }
        $m = $feature['manifest'];
        $handle = $feature['handle'];
        $installer = new FeatureInstaller();
        $backup = $installer->backup($handle);
        $log('Backup: ' . $backup);
        $notes = $check['notes'];
        $projectConfig = Craft::$app->getProjectConfig();

        try {
            $schema = FeatureInstaller::schema($feature['dir']);
            $service = new ThemeSchemaService();
            $newSections = array_map(
                fn ($item) => substr((string) $item['path'], 9),
                array_filter($service->plan($service->forThisSite($schema))['create'], fn ($item) => str_starts_with((string) $item['path'], 'sections.'))
            );
            $result = $service->install($schema);
            $log("Sections, entry types and fields: {$result['created']} added");
            if ($newSections) {
                FeatureInstaller::placeInSidebar($m, $schema, array_values($newSections));
                $log('Entries sidebar: new sections placed under their headings');
            }

            $merges = $this->merges($service->forThisSite($schema), fn (string $path) => $projectConfig->get($path) !== null)['merges'];
            $order = ['options' => 0, 'layouts' => 1, 'sectionTypes' => 2];
            usort($merges, fn ($a, $b) => $order[$a['kind']] <=> $order[$b['kind']]);
            foreach ($merges as $merge) {
                $projectConfig->set($merge['path'], $merge['config'], "Site7 Studio: feature {$handle} update");
                $log($merge['label'] . ': added ' . implode(', ', $merge['added']));
            }

            foreach ($check['templates'] as $templateHandle) {
                try {
                    $installer->installTemplate($templateHandle);
                    $log("Entry template “{$templateHandle}”: on");
                } catch (\Throwable $e) {
                    $notes[] = "Entry template “{$templateHandle}”: " . $e->getMessage();
                    $log("Entry template “{$templateHandle}”: not installed - " . $e->getMessage());
                }
            }

            $record = self::record($handle) ?? ['samples' => null, 'menuItem' => null, 'installed' => null];
            $projectConfig->set(FeatureInstaller::RECORD . '.' . $handle, array_merge($record, [
                'version' => (string) ($m['version'] ?? ''),
                'fingerprint' => (string) ($m['fingerprint'] ?? ''),
                'updated' => date(DATE_ATOM),
            ]), "Site7 Studio: feature {$handle} updated to " . ($m['version'] ?? ''));
            $log('Record: version ' . ($m['version'] ?? ''));
            Craft::$app->getElements()->invalidateAllCaches();
        } catch (\Throwable $e) {
            $log('Failed: ' . $e->getMessage() . ' - putting the backup back');
            $installer->restore($backup);
            throw $e;
        }

        return ['check' => $check, 'backup' => $backup, 'notes' => $notes];
    }

    /**
     * For each item the site has already: what the package adds to it (the new config), and the settings it
     * changed that stay as they are here.
     *
     * @param callable(string): bool $here whether a project config path is (or will be) on this site
     * @return array{merges: list<array{path: string, config: array, kind: string, label: string, added: string[]}>, kept: string[]}
     */
    private function merges(array $schema, callable $here): array
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $names = [];
        foreach ($schema['items'] ?? [] as $item) {
            $names[(string) $item['path']] = (string) ($item['config']['name'] ?? $item['config']['handle'] ?? '');
        }
        $name = function (string $path) use ($names, $projectConfig): string {
            $config = $projectConfig->get($path);

            return (string) ($names[$path] ?? (is_array($config) ? ($config['name'] ?? $config['handle'] ?? '') : ''));
        };

        $merges = [];
        $kept = [];
        foreach ($schema['items'] ?? [] as $item) {
            $path = (string) $item['path'];
            $site = $projectConfig->get($path);
            if (!is_array($site)) {
                continue;
            }
            $package = (array) $item['config'];
            $label = self::label($path, $site);
            $kind = strstr($path, '.', true);
            $ignore = [];
            $merge = null;

            if ($kind === 'fields' && isset($package['settings']['options']) && is_array($site['settings']['options'] ?? null)) {
                $ignore[] = 'settings.options';
                $r = self::mergeOptions($site['settings']['options'], (array) $package['settings']['options']);
                if ($r['added']) {
                    $site['settings']['options'] = $r['options'];
                    $merge = ['kind' => 'options', 'added' => $r['added']];
                }
            } elseif ($kind === 'entryTypes') {
                $ignore[] = 'fieldLayouts';
                $r = self::mergeLayouts((array) ($site['fieldLayouts'] ?? []), (array) ($package['fieldLayouts'] ?? []), fn (string $uid) => $here("fields.$uid"));
                if ($r['added']) {
                    $site['fieldLayouts'] = $r['layouts'];
                    $merge = ['kind' => 'layouts', 'added' => array_map(fn ($el) => self::elementLabel($el, $name), $r['added'])];
                }
            } elseif ($kind === 'sections') {
                $ignore[] = 'entryTypes';
                $r = self::mergeTypes((array) ($site['entryTypes'] ?? []), (array) ($package['entryTypes'] ?? []), fn (string $uid) => $here("entryTypes.$uid"));
                if ($r['added']) {
                    $site['entryTypes'] = $r['list'];
                    $merge = ['kind' => 'sectionTypes', 'added' => array_map(fn ($uid) => $name("entryTypes.$uid") ?: $uid, $r['added'])];
                }
            }

            if ($merge) {
                $merges[] = $merge + ['path' => $path, 'config' => $site, 'label' => $label];
            }
            if ($changed = self::changedKeys((array) $projectConfig->get($path), $package, $ignore)) {
                $kept[] = $label . ': ' . implode(', ', $changed);
            }
        }

        return ['merges' => $merges, 'kept' => $kept];
    }

    // ------------------------------------------------------------------ merging (static: tested)

    /**
     * The site's dropdown options with the package's new ones (by value) at the end. New options are never the
     * default: the site's default stays. Options come packed as in the project config.
     *
     * @return array{options: array, added: string[]}
     */
    public static function mergeOptions(array $site, array $package): array
    {
        $unpack = fn (array $o) => ProjectConfigHelper::unpackAssociativeArrays(['x' => $o])['x'];
        $options = $unpack($site);
        $have = [];
        foreach ($options as $o) {
            if (is_array($o) && array_key_exists('value', $o)) {
                $have[(string) $o['value']] = true;
            }
        }
        $added = [];
        foreach ($unpack($package) as $o) {
            if (!is_array($o) || !array_key_exists('value', $o) || isset($have[(string) $o['value']])) {
                continue;
            }
            if (array_key_exists('default', $o)) {
                $o['default'] = '';
            }
            $options[] = $o;
            $have[(string) $o['value']] = true;
            $added[] = trim((string) ($o['label'] ?? '')) ?: (string) $o['value'];
        }

        return ['options' => $added ? ProjectConfigHelper::packAssociativeArrays(['x' => $options])['x'] : $site, 'added' => $added];
    }

    /**
     * The site's field layout with the package's new elements (matched by element UID, and fields also by field
     * UID): each goes after the element before it in the package, in the tab with the same UID or name; a tab the
     * site lacks comes at the end with only the new elements. Elements whose field isn't here are left out.
     *
     * @param callable(string): bool $fieldHere
     * @return array{layouts: array, added: array[]}
     */
    public static function mergeLayouts(array $site, array $package, callable $fieldHere): array
    {
        if (!$package) {
            return ['layouts' => $site, 'added' => []];
        }
        $packageLayout = reset($package);
        $key = array_key_exists(array_key_first($package), $site) ? array_key_first($package) : array_key_first($site);
        $layout = $key !== null ? $site[$key] : ['tabs' => []];
        $layout['tabs'] = array_values($layout['tabs'] ?? []);

        $uids = [];
        $byField = [];
        foreach ($layout['tabs'] as $tab) {
            foreach ($tab['elements'] ?? [] as $el) {
                if (isset($el['uid'])) {
                    $uids[(string) $el['uid']] = true;
                }
                if (!empty($el['fieldUid'])) {
                    $byField[(string) $el['fieldUid']] = (string) ($el['uid'] ?? '');
                }
            }
        }

        $added = [];
        foreach ($packageLayout['tabs'] ?? [] as $packageTab) {
            $t = null;
            foreach ($layout['tabs'] as $i => $tab) {
                if (($tab['uid'] ?? null) !== null && ($tab['uid'] ?? null) === ($packageTab['uid'] ?? null)) {
                    $t = $i;
                    break;
                }
            }
            if ($t === null) {
                foreach ($layout['tabs'] as $i => $tab) {
                    if (($tab['name'] ?? null) === ($packageTab['name'] ?? null)) {
                        $t = $i;
                        break;
                    }
                }
            }
            $prev = null;
            $newTab = [];
            foreach ($packageTab['elements'] ?? [] as $el) {
                $uid = (string) ($el['uid'] ?? '');
                $field = (string) ($el['fieldUid'] ?? '');
                if ($uid !== '' && isset($uids[$uid])) {
                    $prev = $uid;
                    continue;
                }
                if ($field !== '' && isset($byField[$field])) {
                    $prev = $byField[$field];
                    continue;
                }
                if ($field !== '' && !$fieldHere($field)) {
                    continue;
                }
                if ($t === null) {
                    $newTab[] = $el;
                } else {
                    $elements = array_values($layout['tabs'][$t]['elements'] ?? []);
                    $at = $prev === null ? 0 : count($elements);
                    foreach ($elements as $i => $other) {
                        if ($prev !== null && ($other['uid'] ?? null) === $prev) {
                            $at = $i + 1;
                        }
                    }
                    array_splice($elements, $at, 0, [$el]);
                    $layout['tabs'][$t]['elements'] = $elements;
                }
                $added[] = $el;
                if ($uid !== '') {
                    $uids[$uid] = true;
                    $prev = $uid;
                }
                if ($field !== '') {
                    $byField[$field] = $uid;
                }
            }
            if ($newTab) {
                $layout['tabs'][] = array_merge($packageTab, ['elements' => $newTab]);
            }
        }
        if (!$added) {
            return ['layouts' => $site, 'added' => []];
        }
        $site[$key ?? array_key_first($package)] = $layout;

        return ['layouts' => $site, 'added' => $added];
    }

    /**
     * A section's entry types with the package's new ones at the end (strings or arrays with a uid).
     *
     * @param callable(string): bool $typeHere
     * @return array{list: array, added: string[]}
     */
    public static function mergeTypes(array $site, array $package, callable $typeHere): array
    {
        $uid = fn ($t) => is_array($t) ? (string) ($t['uid'] ?? '') : (string) $t;
        $have = array_flip(array_map($uid, $site));
        $added = [];
        foreach ($package as $t) {
            $u = $uid($t);
            if ($u === '' || isset($have[$u]) || !$typeHere($u)) {
                continue;
            }
            $site[] = $t;
            $have[$u] = true;
            $added[] = $u;
        }

        return ['list' => array_values($site), 'added' => $added];
    }

    /**
     * The settings the package has otherwise than the site (top-level keys, and settings.<key> for fields).
     *
     * @param string[] $ignore keys (or settings.<key>) the update merges itself
     * @return string[]
     */
    public static function changedKeys(array $site, array $package, array $ignore = []): array
    {
        $changed = [];
        foreach (array_unique(array_merge(array_keys($site), array_keys($package))) as $k) {
            if (in_array($k, $ignore, true)) {
                continue;
            }
            if ($k === 'settings' && is_array($site[$k] ?? null) && is_array($package[$k] ?? null)) {
                foreach (array_unique(array_merge(array_keys($site[$k]), array_keys($package[$k]))) as $s) {
                    if (!in_array("settings.$s", $ignore, true) && ($site[$k][$s] ?? null) != ($package[$k][$s] ?? null)) {
                        $changed[] = "settings.$s";
                    }
                }
                continue;
            }
            if (($site[$k] ?? null) != ($package[$k] ?? null)) {
                $changed[] = (string) $k;
            }
        }

        return $changed;
    }

    public static function label(string $path, array $config): string
    {
        $kind = strstr($path, '.', true) ?: $path;
        $name = (string) ($config['name'] ?? $config['handle'] ?? substr($path, strlen($kind) + 1));

        return (self::KINDS[$kind] ?? $kind) . ' “' . $name . '”';
    }

    /** @param callable(string): string $name a project config path's name */
    private static function elementLabel(array $el, callable $name): string
    {
        $label = trim((string) ($el['label'] ?? ''));
        if ($label !== '') {
            return $label;
        }
        if (!empty($el['fieldUid'])) {
            return $name('fields.' . $el['fieldUid']) ?: (string) $el['fieldUid'];
        }
        $type = (string) ($el['type'] ?? 'element');

        return substr($type, (int) strrpos($type, '\\') + (str_contains($type, '\\') ? 1 : 0));
    }
}
