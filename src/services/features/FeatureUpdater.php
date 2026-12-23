<?php

namespace site7\studio\services\features;

use Craft;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\PackageVersion;
use site7\studio\services\theme\ThemeSchemaService;

/**
 * Updates an installed feature to the library's version (docs/65 §5). Adds: new sections, entry types and fields;
 * dropdown options the package added; entry types it added to a section; Entry templates not installed yet. An entry
 * type's layout the site never changed (the same as the installed version's, its baseline) becomes the new version's
 * layout, tabs, order, moves and removals too; one the site changed only gets the fields the package added (its own
 * layout and order stay) unless an admin ticks Use the new layout (newLayout(): the package's layout, the site's own
 * fields kept at the end of their tab or left out). Otherwise it never changes or removes what the site has: settings
 * the package changed are listed as kept. No entries come with an update.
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

    /**
     * The installed version's schema (kept at install and update): an entry type layout still the same as in it is
     * one the site never changed. Null on a site that installed the feature before baselines (additive updates then).
     */
    public static function baseline(string $handle): ?array
    {
        $file = self::baselineFile($handle);
        $schema = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($schema) ? $schema : null;
    }

    /** Keeps the version just installed or updated to as the baseline */
    public static function saveBaseline(string $handle, string $dir): void
    {
        $file = self::baselineFile($handle);
        \craft\helpers\FileHelper::createDirectory(dirname($file));
        copy("$dir/" . FeatureBuilder::SCHEMA_FILE, $file);
    }

    public static function baselineFile(string $handle): string
    {
        return Craft::getAlias('@storage') . "/site7-studio/feature-baselines/{$handle}/" . FeatureBuilder::SCHEMA_FILE;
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
     * What an update would do, and what stops it. Nothing changes. `differ`: the entry types whose layout this site
     * changed and so stays unlike the new version's (Use the new layout, $newLayouts, makes them the same).
     *
     * @return array{errors: string[], notes: string[], from: ?string, to: string, add: string[], layouts: string[],
     *   options: string[], sectionTypes: string[], kept: string[], templates: string[], differ: list<array{label: string, own: string[]}>, changes: int}
     */
    public function check(array $feature, bool $newLayouts = false, bool $dropOwn = false): array
    {
        $m = $feature['manifest'];
        $errors = $feature['errors'];
        $notes = [];
        $report = [
            'from' => self::record($feature['handle'])['version'] ?? null, 'to' => (string) ($m['version'] ?? ''),
            'add' => [], 'layouts' => [], 'options' => [], 'sectionTypes' => [], 'kept' => [], 'templates' => [], 'differ' => [], 'changes' => 0,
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
        $baseline = self::baseline($feature['handle']);
        $merges = $this->merges($schema, $here, $baseline ? $service->forThisSite($baseline) : null, $newLayouts, $dropOwn);
        foreach ($merges['merges'] as $merge) {
            $report[$merge['kind']][] = $merge['label'] . ': ' . implode(', ', $merge['added']);
        }
        $report['kept'] = $merges['kept'];
        $report['differ'] = $merges['differ'];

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
    public function update(array $feature, ?callable $log = null, bool $newLayouts = false, bool $dropOwn = false): array
    {
        $log ??= static fn (string $line) => null;
        $check = $this->check($feature, $newLayouts, $dropOwn);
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

            $baseline = self::baseline($handle);
            $merges = $this->merges($service->forThisSite($schema), fn (string $path) => $projectConfig->get($path) !== null,
                $baseline ? $service->forThisSite($baseline) : null, $newLayouts, $dropOwn)['merges'];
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
            self::saveBaseline($handle, $feature['dir']);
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
     * @param array|null $baseline the installed version's schema (baseline()), null when the site has none
     * @param bool $newLayouts Use the new layout: a layout the site changed becomes the package's too (newLayout())
     * @param bool $dropOwn with $newLayouts: leave this site's own fields out of those layouts
     * @return array{merges: list<array{path: string, config: array, kind: string, label: string, added: string[]}>,
     *   kept: string[], differ: list<array{label: string, own: string[]}>}
     */
    private function merges(array $schema, callable $here, ?array $baseline = null, bool $newLayouts = false, bool $dropOwn = false): array
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $differ = [];
        $before = [];
        foreach ($baseline['items'] ?? [] as $item) {
            $before[(string) $item['path']] = (array) $item['config'];
        }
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
                $siteLayouts = (array) ($site['fieldLayouts'] ?? []);
                $packageLayouts = (array) ($package['fieldLayouts'] ?? []);
                $fieldHere = fn (string $uid) => $here("fields.$uid");
                $unchangedHere = isset($before[$path]['fieldLayouts'])
                    && self::sameLayout($siteLayouts, (array) $before[$path]['fieldLayouts']);
                $sameAsPackage = self::sameLayout($siteLayouts, $packageLayouts);
                if ($unchangedHere && !$sameAsPackage) {
                    // The site never changed it: the new version's layout, its tabs and order too
                    $site['fieldLayouts'] = self::replaceLayout($siteLayouts, $packageLayouts, $fieldHere);
                    $merge = ['kind' => 'layouts', 'added' => ['the new layout (its tabs, order and fields)']];
                } elseif (!$sameAsPackage) {
                    $new = self::newLayout($siteLayouts, $packageLayouts, $fieldHere, $dropOwn);
                    $ownLabels = array_map(fn ($el) => self::elementLabel($el, $name), $new['own']);
                    if ($newLayouts) {
                        // Use the new layout (asked for): the package's, with the site's own fields unless left out
                        $site['fieldLayouts'] = $new['layouts'];
                        $merge = ['kind' => 'layouts', 'added' => [$ownLabels
                            ? 'the new layout, ' . ($dropOwn ? 'without' : 'keeping') . ' this site’s own ' . implode(', ', $ownLabels)
                            : 'the new layout (its tabs, order and fields)']];
                    } else {
                        if (($r = self::mergeLayouts($siteLayouts, $packageLayouts, $fieldHere))['added']) {
                            $site['fieldLayouts'] = $r['layouts'];
                            $merge = ['kind' => 'layouts', 'added' => array_map(fn ($el) => self::elementLabel($el, $name), $r['added'])];
                        }
                        $differ[] = ['label' => $label, 'own' => $ownLabels];
                    }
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

        return ['merges' => $merges, 'kept' => $kept, 'differ' => $differ];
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
                    $byField[self::fieldKey($el)] = (string) ($el['uid'] ?? '');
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
                if ($field !== '' && isset($byField[self::fieldKey($el)])) {
                    $prev = $byField[self::fieldKey($el)];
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
                    $byField[self::fieldKey($el)] = $uid;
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
     * A layout element's field as the layout knows it: its field and its own handle. One field can be in a layout
     * more than once under other handles (Hide Footer Newsletter and Hide H1 title are both the default-off switch).
     */
    private static function fieldKey(array $el): string
    {
        return (string) ($el['fieldUid'] ?? '') . '|' . (string) ($el['handle'] ?? '');
    }

    /**
     * Whether two field layouts (project config, uid => layout) are the same: their tabs in order, and in each its
     * elements in order with their field, handle, label, width and whether required.
     */
    public static function sameLayout(array $a, array $b): bool
    {
        $shape = function (array $layouts): array {
            $layout = $layouts ? reset($layouts) : [];
            $tabs = [];
            foreach (array_values((array) ($layout['tabs'] ?? [])) as $tab) {
                $els = [];
                foreach (array_values((array) ($tab['elements'] ?? [])) as $el) {
                    $els[] = [
                        (string) ($el['uid'] ?? ''), (string) ($el['type'] ?? ''), (string) ($el['fieldUid'] ?? ''),
                        (string) ($el['handle'] ?? ''), (string) ($el['label'] ?? ''), (string) ($el['width'] ?? '100'),
                        (bool) ($el['required'] ?? false),
                    ];
                }
                $tabs[] = [(string) ($tab['name'] ?? ''), $els];
            }

            return $tabs;
        };

        return $shape($a) === $shape($b);
    }

    /**
     * The package's layout in place of the site's (which the site never changed), under the site's layout UID.
     * Elements whose field isn't on this site are left out, and a tab left empty with them.
     *
     * @param callable(string): bool $fieldHere
     */
    public static function replaceLayout(array $site, array $package, callable $fieldHere): array
    {
        if (!$package) {
            return $site;
        }
        $layout = reset($package);
        $tabs = [];
        foreach (array_values((array) ($layout['tabs'] ?? [])) as $tab) {
            $tab['elements'] = array_values(array_filter((array) ($tab['elements'] ?? []),
                fn ($el) => empty($el['fieldUid']) || $fieldHere((string) $el['fieldUid'])));
            if ($tab['elements']) {
                $tabs[] = $tab;
            }
        }
        $layout['tabs'] = $tabs;
        $key = $site ? array_key_first($site) : array_key_first($package);

        return [$key => $layout];
    }

    /**
     * Use the new layout, for a layout the site changed: the package's tabs, order and fields. A field the site has
     * already keeps the site's element UID, so what its entries hold stays. This site's own fields (ones the package
     * hasn't) come at the end of the tab of the same name (a new tab when the package has none), unless $dropOwn;
     * this site's own tips, headings and lines are left out.
     *
     * @param callable(string): bool $fieldHere
     * @return array{layouts: array, own: list<array>} own: this site's own field elements (kept or left out)
     */
    public static function newLayout(array $site, array $package, callable $fieldHere, bool $dropOwn = false): array
    {
        if (!$package) {
            return ['layouts' => $site, 'own' => []];
        }
        $layouts = self::replaceLayout($site, $package, $fieldHere);
        $key = array_key_first($layouts);
        $tabs = array_values((array) ($layouts[$key]['tabs'] ?? []));

        $siteFields = [];
        foreach (array_values((array) (($site ? reset($site) : [])['tabs'] ?? [])) as $tab) {
            foreach (array_values((array) ($tab['elements'] ?? [])) as $el) {
                if (!empty($el['fieldUid']) && !isset($siteFields[self::fieldKey($el)])) {
                    $siteFields[self::fieldKey($el)] = ['tab' => $tab, 'el' => $el];
                }
            }
        }

        $inPackage = [];
        $tabUids = [];
        foreach ($tabs as $t => $tab) {
            $tabUids[(string) ($tab['uid'] ?? '')] = true;
            foreach ($tab['elements'] as $e => $el) {
                if (!empty($el['fieldUid'])) {
                    $k = self::fieldKey($el);
                    $inPackage[$k] = true;
                    if (isset($siteFields[$k]['el']['uid'])) {
                        $tabs[$t]['elements'][$e]['uid'] = $siteFields[$k]['el']['uid'];
                    }
                }
            }
        }

        $own = [];
        foreach ($siteFields as $k => ['tab' => $tab, 'el' => $el]) {
            if (isset($inPackage[$k])) {
                continue;
            }
            $own[] = $el;
            if ($dropOwn) {
                continue;
            }
            $i = array_search((string) ($tab['name'] ?? ''), array_map(fn ($t) => (string) ($t['name'] ?? ''), $tabs), true);
            if ($i === false) {
                $uid = (string) ($tab['uid'] ?? '');
                $tabs[] = array_merge($tab, [
                    'uid' => $uid === '' || isset($tabUids[$uid]) ? \craft\helpers\StringHelper::UUID() : $uid,
                    'elements' => [],
                ]);
                $i = array_key_last($tabs);
            }
            $tabs[$i]['elements'][] = $el;
        }
        $layouts[$key]['tabs'] = $tabs;

        return ['layouts' => $layouts, 'own' => $own];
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
