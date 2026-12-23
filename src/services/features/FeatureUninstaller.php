<?php

namespace site7\studio\services\features;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use site7\studio\services\library\LibraryUpdater;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\TemplateSwitch;

/**
 * Takes an installed feature off this site (docs/65 §6). Its entries must be gone first, or go to the trash with
 * it ("Move its entries to the trash"). Pages that still use it aren't changed: its elements and Content Lists show
 * nothing to visitors and a note in Page Studio, and come back as they were when the feature is installed again.
 *
 * In order: a backup; its entries to the trash (when asked); menu links to its list page or entries removed; its
 * list page to the trash (Pages stays, so it can be restored there); its Entry templates switched off (kept); its
 * sections out of the Entries sidebar; its sections, entry types, fields and category / tag groups removed, except
 * the ones something else on the site uses; the record removed. Pictures and volumes stay. A failed step puts the
 * backup back.
 */
final class FeatureUninstaller
{
    /** Kinds of package items removed with the feature, in this order; others (volumes, filesystems) stay */
    private const REMOVED = ['sections', 'entryTypes', 'fields', 'categoryGroups', 'tagGroups'];
    /** Project config parts that name UIDs without using them (permissions, sidebars, GraphQL scopes, names) */
    private const NOT_USES = ['users', 'elementSources', 'graphql', 'meta', FeatureInstaller::RECORD, 'dateModified'];
    /** Uses listed per kind, at most */
    private const MAX_USES = 25;

    /**
     * What an uninstall would do, and what stops it. Nothing changes. Entries don't stop it here: the form asks
     * whether they go to the trash (uninstall() refuses without that).
     *
     * @return array{errors: string[], notes: string[], sections: array, entries: int, remove: string[], keep: string[],
     *   listPage: ?string, menu: string[], templates: string[], uses: string[]}
     */
    public function check(array $feature): array
    {
        $m = $feature['manifest'];
        $errors = [];
        $notes = [];
        $report = ['sections' => [], 'entries' => 0, 'remove' => [], 'keep' => [], 'listPage' => null, 'menu' => [], 'templates' => [], 'uses' => []];

        if (LibraryUpdater::isAuthorSite()) {
            $errors[] = 'This is the library’s own site: features are made from it, so they aren’t uninstalled here.';
        }
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $errors[] = 'Admin changes are off on this site: uninstall it on dev or staging, then deploy.';
        }
        $status = FeatureStatus::of($feature);
        if ($status['state'] === FeatureStatus::NONE) {
            $errors[] = 'It isn’t installed on this site.';
        }
        foreach ($status['sections'] as $s) {
            if ($s['section']) {
                $report['sections'][] = ['handle' => $s['handle'], 'name' => $s['section']->name, 'entries' => $s['entries']];
                $report['entries'] += $s['entries'];
            }
        }

        $parts = $this->parts($feature);
        $report['remove'] = array_map(fn ($p) => FeatureUpdater::label($p['path'], $p['config']), $parts['remove']);
        $report['keep'] = array_map(fn ($p) => FeatureUpdater::label($p['path'], $p['config']), $parts['keep']);

        $page = self::listPage($m);
        $report['listPage'] = $page?->title;
        $report['menu'] = array_column($this->menuItems($feature, $page), 'name');
        foreach (FeatureCatalog::list($m['entryTemplates'] ?? []) as $handle) {
            $entry = is_string($handle) ? LibraryFolder::installed('template', $handle) : null;
            if ($entry && $entry->enabled && $entry->getEnabledForSite()) {
                $report['templates'][] = $handle;
            }
        }
        $report['uses'] = $this->uses($feature, $page);

        foreach (FeatureCatalog::all() as $other) {
            if ($other['handle'] !== $feature['handle'] && in_array($feature['handle'], FeatureCatalog::list($other['manifest']['uses'] ?? []), true)
                && FeatureStatus::of($other)['state'] !== FeatureStatus::NONE) {
                $notes[] = ($other['manifest']['title'] ?? $other['handle']) . ' uses it: those links stay empty until it is installed again.';
            }
        }

        return ['errors' => $errors, 'notes' => $notes] + $report;
    }

    /**
     * Uninstalls it. $log gets a line per step.
     *
     * @return array{check: array, backup: string, trashed: int}
     * @throws \Exception when the check fails, entries are left and $trash is off, or a step fails (backup put back)
     */
    public function uninstall(array $feature, bool $trash, ?callable $log = null): array
    {
        $log ??= static fn (string $line) => null;
        $check = $this->check($feature);
        if ($check['errors']) {
            throw new \Exception(implode(' ', $check['errors']));
        }
        if ($check['entries'] > 0 && !$trash) {
            throw new \Exception("Its sections have {$check['entries']} entries: move them to the trash with it, or delete them first.");
        }
        $handle = $feature['handle'];
        $installer = new FeatureInstaller();
        $backup = $installer->backup($handle);
        $log('Backup: ' . $backup);
        $elements = Craft::$app->getElements();
        $projectConfig = Craft::$app->getProjectConfig();
        $trashed = 0;

        try {
            $page = self::listPage($feature['manifest']);
            $menu = $this->menuItems($feature, $page);
            if ($menu) {
                $this->removeMenuItems($menu);
                $log('Menu links removed: ' . implode(', ', array_column($menu, 'name')));
            }

            if ($trash) {
                foreach ($check['sections'] as $s) {
                    foreach (Entry::find()->section($s['handle'])->status(null)->site('*')->unique()->all() as $entry) {
                        if ($elements->deleteElement($entry)) {
                            $trashed++;
                        }
                    }
                }
                $log("Entries: {$trashed} moved to the trash");
            }

            if ($page) {
                $elements->deleteElement($page);
                $log("List page “{$page->title}”: moved to the trash (Pages → Trashed to bring it back)");
            }

            foreach ($check['templates'] as $templateHandle) {
                $entry = LibraryFolder::installed('template', $templateHandle);
                if ($entry) {
                    TemplateSwitch::turnOff($entry);
                    $log("Entry template “{$templateHandle}”: off (kept)");
                }
            }

            $parts = $this->parts($feature);
            $sectionUids = array_map(fn ($p) => substr($p['path'], 9), array_filter($parts['remove'], fn ($p) => str_starts_with($p['path'], 'sections.')));
            $path = 'elementSources.' . Entry::class;
            $sources = $projectConfig->get($path);
            if (is_array($sources) && $sectionUids) {
                $projectConfig->set($path, self::withoutSources(array_values($sources), $sectionUids), "Site7 Studio: feature {$handle} out of the Entries sidebar");
                $log('Entries sidebar: its sections taken out');
            }

            foreach ($parts['remove'] as $part) {
                $projectConfig->remove($part['path'], "Site7 Studio: feature {$handle} uninstalled");
                $log(FeatureUpdater::label($part['path'], $part['config']) . ': removed');
            }
            foreach ($parts['keep'] as $part) {
                $log(FeatureUpdater::label($part['path'], $part['config']) . ': kept (used elsewhere on the site)');
            }

            $projectConfig->remove(FeatureInstaller::RECORD . '.' . $handle, "Site7 Studio: feature {$handle} uninstalled");
            $elements->invalidateAllCaches();
        } catch (\Throwable $e) {
            $log('Failed: ' . $e->getMessage() . ' - putting the backup back');
            $installer->restore($backup);
            throw $e;
        }

        return ['check' => $check, 'backup' => $backup, 'trashed' => $trashed];
    }

    // ------------------------------------------------------------------ static (tested)

    /**
     * The UIDs that something outside the given paths uses: anywhere in the project config but the package's own
     * items and the parts that only name UIDs (NOT_USES).
     *
     * @param string[] $ownPaths
     * @param string[] $uids
     * @return string[]
     */
    public static function usedElsewhere(array $config, array $ownPaths, array $uids): array
    {
        foreach (self::NOT_USES as $key) {
            unset($config[$key]);
        }
        foreach ($ownPaths as $path) {
            [$kind, $uid] = array_pad(explode('.', $path, 2), 2, '');
            unset($config[$kind][$uid]);
        }
        $json = json_encode($config);

        return array_values(array_filter($uids, fn ($uid) => str_contains($json, $uid)));
    }

    /**
     * The Entries sidebar without these sections, and without a heading left with nothing under it.
     *
     * @param string[] $sectionUids
     */
    public static function withoutSources(array $sources, array $sectionUids): array
    {
        $drop = array_flip(array_map(fn ($uid) => 'section:' . $uid, $sectionUids));
        $sources = array_values(array_filter($sources, fn ($s) => !isset($drop[$s['key'] ?? ''])));
        $kept = [];
        foreach ($sources as $i => $source) {
            if (($source['type'] ?? null) === 'heading') {
                $next = $sources[$i + 1] ?? null;
                if ($next === null || ($next['type'] ?? null) === 'heading') {
                    continue;
                }
            }
            $kept[] = $source;
        }

        return $kept;
    }

    // ------------------------------------------------------------------ this site

    /**
     * The package's items here, split into the ones removed and the ones kept (used elsewhere).
     *
     * @return array{remove: list<array{path: string, config: array}>, keep: list<array{path: string, config: array}>}
     */
    private function parts(array $feature): array
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $schema = FeatureInstaller::schema($feature['dir']);
        $here = [];
        foreach ($schema['items'] ?? [] as $item) {
            $path = (string) $item['path'];
            $config = $projectConfig->get($path);
            if (is_array($config) && in_array(strstr($path, '.', true), self::REMOVED, true)) {
                $here[$path] = $config;
            }
        }
        $uids = array_map(fn ($path) => substr($path, strpos($path, '.') + 1), array_keys($here));
        $shared = array_flip(self::usedElsewhere((array) $projectConfig->get(), array_keys($here), $uids));

        $remove = [];
        $keep = [];
        foreach (self::REMOVED as $kind) {
            foreach ($here as $path => $config) {
                if (strstr($path, '.', true) !== $kind) {
                    continue;
                }
                // A section is never shared; anything else used outside the feature stays
                if ($kind !== 'sections' && isset($shared[substr($path, strlen($kind) + 1)])) {
                    $keep[] = ['path' => $path, 'config' => $config];
                } else {
                    $remove[] = ['path' => $path, 'config' => $config];
                }
            }
        }

        return ['remove' => $remove, 'keep' => $keep];
    }

    private static function listPage(array $manifest): ?Entry
    {
        $slug = (string) ($manifest['listPage']['slug'] ?? '');
        if ($slug === '' || !Craft::$app->getEntries()->getSectionByHandle(FeatureStatus::PAGES_SECTION)) {
            return null;
        }

        return Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($slug)->status(null)->one();
    }

    /** @return list<array{id: int, name: string, parent_id: int}> menu links to the list page or the feature's entries */
    private function menuItems(array $feature, ?Entry $page): array
    {
        $db = Craft::$app->getDb();
        if (!$db->tableExists('{{%simplerpmenu_items}}')) {
            return [];
        }
        $ids = $page ? [$page->id] : [];
        foreach (FeatureCatalog::sectionHandles($feature['manifest']) as $handle) {
            if (Craft::$app->getEntries()->getSectionByHandle($handle)) {
                $ids = array_merge($ids, Entry::find()->section($handle)->status(null)->ids());
            }
        }
        $record = FeatureUpdater::record($feature['handle']);
        $query = (new Query())->select(['id', 'name', 'parent_id'])->from('{{%simplerpmenu_items}}');
        $where = ['or'];
        if ($ids) {
            $where[] = ['entry_id' => $ids];
        }
        $uids = array_values(array_filter([$record['menuItem'] ?? null, $record['footerMenuItem'] ?? null]));
        if ($uids) {
            $where[] = ['uid' => $uids];
        }
        if (count($where) === 1) {
            return [];
        }

        return array_map(fn ($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'parent_id' => (int) $r['parent_id']], $query->where($where)->all());
    }

    /** Removes the links; a link's own sub-links move up to its parent */
    private function removeMenuItems(array $items): void
    {
        $db = Craft::$app->getDb();
        foreach ($items as $item) {
            $db->createCommand()->update('{{%simplerpmenu_items}}', ['parent_id' => $item['parent_id']], ['parent_id' => $item['id']])->execute();
            $db->createCommand()->delete('{{%simplerpmenu_items}}', ['id' => $item['id']])->execute();
        }
    }

    /**
     * Pages that will show nothing of the feature once it is gone (its elements, Content Lists of its sections):
     * "Page: what". Not the list page or the feature's own entries, which go with it.
     *
     * @return string[]
     */
    private function uses(array $feature, ?Entry $page): array
    {
        $sections = FeatureCatalog::sectionHandles($feature['manifest']);
        $values = $sections;
        foreach (FeatureElements::LIST_ALIASES as $alias => $section) {
            if (in_array($section, $sections, true)) {
                $values[] = $alias;
            }
        }
        $elements = array_keys(array_filter(FeatureElements::NEEDS, fn ($need) => $need[0] === $feature['handle']));

        $found = [];
        $entries = Craft::$app->getEntries();
        if ($entries->getEntryTypeByHandle('elContentList') && $values) {
            foreach (Entry::find()->type('elContentList')->status(null)->site('*')->unique()->limit(2000)->all() as $el) {
                $value = self::option($el, FeatureElements::LIST_FIELD);
                $source = $el->getFieldLayout()?->getFieldByHandle('builderListSource') ? self::option($el, 'builderListSource') : '';
                if (in_array($source, ['', 'section'], true) && in_array($value, $values, true)) {
                    $found[] = [$el, 'Content List (' . $value . ')'];
                }
            }
        }
        $types = array_values(array_filter($elements, fn ($h) => $entries->getEntryTypeByHandle($h) !== null));
        if ($types) {
            foreach (Entry::find()->type($types)->status(null)->site('*')->unique()->limit(self::MAX_USES * 4)->all() as $el) {
                $found[] = [$el, $el->getType()->name];
            }
        }

        $own = array_flip($sections);
        $lines = [];
        foreach ($found as [$el, $what]) {
            $top = self::top($el);
            // A draft or revision of a page is that page: listed once, by the page
            if ($top && ($top->getIsDraft() || $top->getIsRevision())) {
                $top = $top->getCanonical();
            }
            if (!$top || ($page && $top->id === $page->id) || isset($own[$top->getSection()?->handle ?? ''])) {
                continue;
            }
            $lines[$top->id . '|' . $what] = '“' . $top->title . '”' . ($top->getSection() ? ' (' . $top->getSection()->name . ')' : '') . ': ' . $what;
        }

        return array_slice(array_values($lines), 0, self::MAX_USES);
    }

    private static function option(Entry $el, string $field): string
    {
        $value = $el->getFieldValue($field);

        return is_object($value) && property_exists($value, 'value') ? (string) $value->value : (is_scalar($value) ? (string) $value : '');
    }

    /** The page (or saved section, template) an element is on */
    private static function top(Entry $el): ?Entry
    {
        $seen = 0;
        while ($el && $el->getPrimaryOwner() instanceof Entry && $seen++ < 20) {
            $el = $el->getPrimaryOwner();
        }

        return $el;
    }
}
