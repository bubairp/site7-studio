<?php

namespace site7\studio\services\features;

use Craft;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\PackageInstaller;
use site7\studio\services\sections\TemplateSwitch;
use site7\studio\services\sitekit\SiteKitContent;
use site7\studio\services\theme\ThemeSchemaService;
use Symfony\Component\Process\Process;

/**
 * Installs a feature package on this site (docs/65 §3). Runs where admin changes are allowed (dev / staging): the
 * new sections go into the project config, and reach production with the next deploy.
 *
 * In order: a backup (database and config/project), its own sections, entry types and fields, its section(s) under
 * their Entries sidebar heading, its list page and (with samples) its live entries with their pictures, a main
 * menu link, its Entry templates (installed from the library and switched on), and a record of what was installed
 * (project config site7Features.<handle>). When a step fails, the backup is put back.
 */
final class FeatureInstaller
{
    /** The menu the list page's link goes in */
    public const MENU = 'headerMenu';
    /** The footer's second links column ("Explore"): the list page's link goes in it too */
    public const FOOTER_MENU_FIELD = 'footerMenuCol2';
    public const FOOTER_MENU = 'support';
    /** Project config: what was installed, per feature */
    public const RECORD = 'site7Features';
    public const BACKUPS = 'site7-studio/feature-backups';
    /** The import's report line in the subprocess output */
    public const REPORT_PREFIX = '__FEATURE_CONTENT__ ';

    /**
     * What an install would do, and what stops it. Nothing changes.
     *
     * @return array{errors: string[], notes: string[], create: int, reuse: int, entries: int, pictures: int,
     *   listPage: ?string, keepsPage: bool, menu: ?string, templates: string[]}
     */
    public function check(array $feature): array
    {
        $m = $feature['manifest'];
        $dir = $feature['dir'];
        $errors = $feature['errors'];
        $notes = [];
        $report = ['create' => 0, 'reuse' => 0, 'entries' => 0, 'pictures' => 0, 'listPage' => null, 'keepsPage' => false, 'menu' => null, 'templates' => [], 'trashed' => 0];

        if (!is_file("$dir/" . FeatureBuilder::SCHEMA_FILE) || !is_file("$dir/" . FeatureStatus::CONTENT_FILE)) {
            $errors[] = 'The package has no schema or content yet: the library team builds it first.';

            return ['errors' => $errors, 'notes' => $notes] + $report;
        }
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $errors[] = 'Admin changes are off on this site: install it on dev or staging, then deploy.';
        }
        $state = FeatureStatus::of($feature)['state'];
        if ($state === FeatureStatus::INSTALLED) {
            $errors[] = 'It is installed on this site.';
        } elseif ($state === FeatureStatus::PARTLY) {
            $errors[] = 'Some of its sections are on this site already: it can’t be installed over them.';
        }

        $schema = self::schema($dir);
        if ($needs = self::missingNeeds($schema)) {
            $errors[] = $needs;
        }
        $schemaService = new ThemeSchemaService();
        $plan = $schemaService->plan($schemaService->forThisSite($schema));
        $errors = array_merge($errors, $plan['conflicts'], $plan['missingTypes']);
        $report['create'] = count($plan['create']);
        $report['reuse'] = count($plan['reuse']);

        $content = self::contentRows($dir);
        $sectionUids = self::sectionUids($schema);
        $report['trashed'] = count(self::trashedEntries($sectionUids));
        if ($report['trashed']) {
            $notes[] = "{$report['trashed']} of its entries from before are in the trash: bring them back, or its sections start empty (the package’s samples can’t come over them).";
        }
        $page = self::pageRow($content, (string) ($m['listPage']['slug'] ?? ''), $sectionUids);
        $report['entries'] = count(self::topEntryIds($content, $sectionUids));
        $report['pictures'] = count($content['assets']);
        if ($page !== null) {
            $report['listPage'] = (string) ($m['listPage']['title'] ?? $m['listPage']['slug']);
            if (self::trashedPage((string) $m['listPage']['slug'])) {
                $notes[] = 'Its list page /' . $m['listPage']['slug'] . ' is in the trash: it comes back from there.';
            } elseif (self::pageHere((string) $m['listPage']['slug'])) {
                $report['keepsPage'] = true;
                $notes[] = 'This site has a page /' . $m['listPage']['slug'] . ' already: it is kept, the package’s isn’t added.';
            }
        }
        $label = trim((string) ($m['menu']['label'] ?? ''));
        if ($label !== '' && $page !== null) {
            $report['menu'] = $label;
        }

        foreach (FeatureCatalog::list($m['uses'] ?? []) as $used) {
            $other = is_string($used) ? FeatureCatalog::find($used) : null;
            if ($other && FeatureStatus::of($other)['state'] !== FeatureStatus::INSTALLED) {
                $notes[] = 'It uses ' . ($other['manifest']['title'] ?? $used) . ', which isn’t installed: that part stays empty until it is.';
            }
        }
        foreach (FeatureCatalog::list($m['entryTemplates'] ?? []) as $handle) {
            if (!is_string($handle)) {
                continue;
            }
            if (!LibraryFolder::find('template', $handle)) {
                $notes[] = "Entry template “{$handle}” isn’t in the library: its entries use the theme’s page.";
            } else {
                $report['templates'][] = $handle;
            }
        }

        return ['errors' => array_values(array_unique($errors)), 'notes' => $notes] + $report;
    }

    /**
     * Installs it. $log gets a line per step.
     *
     * @return array{check: array, content: array, menu: ?string, templates: string[], notes: string[], backup: string}
     * @throws \Exception when the check fails, or a step fails (the backup is put back first)
     */
    public function install(array $feature, bool $samples, ?callable $log = null, bool $restore = true): array
    {
        $log ??= static fn (string $line) => null;
        $check = $this->check($feature);
        if ($check['errors']) {
            throw new \Exception(implode(' ', $check['errors']));
        }
        $m = $feature['manifest'];
        $handle = $feature['handle'];
        $backup = $this->backup($handle);
        $log('Backup: ' . $backup);
        $notes = $check['notes'];

        try {
            $schema = self::schema($feature['dir']);
            $result = (new ThemeSchemaService())->install($schema);
            $log("Sections, entry types and fields: {$result['created']} added, {$result['reused']} here already");

            self::placeInSidebar($m, $schema);
            $log('Entries sidebar: placed under its headings');

            // Uninstalled before (docs/65 §6): its entries and list page wait in the trash. They come back from there
            // (when asked), instead of the package's samples, which carry the same UIDs and can't come over them.
            $restored = 0;
            if ($check['trashed']) {
                if ($restore) {
                    $restored = $this->restoreEntries(self::trashedEntries(self::sectionUids($schema)));
                    $log("Entries: {$restored} brought back from the trash");
                } else {
                    $log('Entries: the ones in the trash stay there; its sections start empty');
                }
                $samples = false;
            }
            $trashedPage = self::trashedPage((string) ($m['listPage']['slug'] ?? ''));
            if ($trashedPage) {
                $this->restoreEntries([$trashedPage]);
                $log("List page “{$trashedPage->title}”: brought back from the trash");
            }

            $content = $this->importContent($handle, $samples);
            $log('Content: ' . ($content['entries'] ?? 0) . ' entries, ' . ($content['assetFiles'] ?? 0) . ' picture files'
                . ($samples ? '' : ' (list page only, no sample entries)'));

            $menu = $this->addMenuLink($m, self::MENU);
            if ($menu) {
                $log("Main menu: “{$menu['name']}”");
            }
            $footerMenu = $this->addMenuLink($m, self::footerMenu());
            if ($footerMenu) {
                $log("Footer menu: “{$footerMenu['name']}”");
            }

            $templates = [];
            foreach ($check['templates'] as $templateHandle) {
                try {
                    $templates[] = $this->installTemplate($templateHandle);
                    $log("Entry template “{$templateHandle}”: on");
                } catch (\Throwable $e) {
                    $notes[] = "Entry template “{$templateHandle}”: " . $e->getMessage();
                    $log("Entry template “{$templateHandle}”: not installed - " . $e->getMessage());
                }
            }

            Craft::$app->getProjectConfig()->set(self::RECORD . '.' . $handle, [
                'version' => (string) ($m['version'] ?? ''),
                'fingerprint' => (string) ($m['fingerprint'] ?? ''),
                'samples' => $samples,
                'restored' => $restored,
                'menuItem' => $menu['uid'] ?? null,
                'footerMenuItem' => $footerMenu['uid'] ?? null,
                'installed' => date(DATE_ATOM),
            ], "Site7 Studio: feature {$handle} installed");
            FeatureUpdater::saveBaseline($handle, $feature['dir']);
            Craft::$app->getElements()->invalidateAllCaches();
        } catch (\Throwable $e) {
            $log('Failed: ' . $e->getMessage() . ' - putting the backup back');
            $this->restore($backup);
            throw $e;
        }

        return ['check' => $check, 'content' => $content, 'menu' => $menu['name'] ?? null, 'templates' => $templates, 'notes' => $notes, 'backup' => $backup];
    }

    /**
     * The content import, in a process of its own: it needs the sections the schema step just added loaded fresh
     * (as the theme install does).
     */
    public function importContent(string $handle, bool $samples): array
    {
        $root = rtrim((string) Craft::getAlias('@root'), '/');
        $process = new Process([App::phpExecutable() ?? 'php', "{$root}/craft", 'site7-studio/features/import-content', $handle, '--samples=' . ($samples ? 1 : 0)], $root);
        $process->setTimeout(1200);
        $process->run();
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (str_starts_with($line, self::REPORT_PREFIX)) {
                $report = json_decode(substr($line, strlen(self::REPORT_PREFIX)), true);
                if (is_array($report)) {
                    return $report;
                }
            }
        }
        throw new \Exception('Importing the content failed: ' . substr(trim($process->getErrorOutput() ?: $process->getOutput()), -1500));
    }

    /** The import itself (site7-studio/features/import-content, run by importContent()) */
    public function importContentHere(array $feature, bool $samples): array
    {
        $dir = $feature['dir'];
        $schema = self::schema($dir);
        $content = self::contentRows($dir);
        $slug = (string) ($feature['manifest']['listPage']['slug'] ?? '');
        $sectionUids = self::sectionUids($schema);
        $page = self::pageRow($content, $slug, $sectionUids);
        $roots = $samples ? self::topEntryIds($content, $sectionUids) : [];
        if ($page !== null && !self::pageHere($slug)) {
            $roots[] = (int) $page['id'];
        }
        $ids = self::withOwnedAndRelated($content, $roots);
        if (!$ids) {
            return ['entries' => 0, 'assetFiles' => 0];
        }
        $counts = (new SiteKitContent())->import($dir, $ids);
        $counts['entries'] ??= 0;

        return $counts;
    }

    // ------------------------------------------------------------------ package reading (static: tested)

    /** What the package needs from the theme and this site lacks, as an error; null when nothing is missing */
    public static function missingNeeds(array $schema): ?string
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $missing = [];
        foreach ($schema['needs'] ?? [] as $need) {
            if ($projectConfig->get((string) $need['path']) === null) {
                $missing[] = strstr((string) $need['path'], '.', true) . ' “' . ($need['handle'] ?? $need['path']) . '”';
            }
        }

        return $missing
            ? 'This site lacks what it needs from the theme: ' . implode(', ', array_slice($missing, 0, 8))
                . (count($missing) > 8 ? ' and ' . (count($missing) - 8) . ' more' : '') . '. Update the theme first.'
            : null;
    }

    public static function schema(string $dir): array
    {
        $schema = json_decode((string) @file_get_contents("$dir/" . FeatureBuilder::SCHEMA_FILE), true);

        return is_array($schema) ? $schema : ['items' => [], 'needs' => []];
    }

    /** @return string[] UIDs of the package's own sections */
    public static function sectionUids(array $schema): array
    {
        $uids = [];
        foreach ($schema['items'] ?? [] as $item) {
            if (str_starts_with((string) $item['path'], 'sections.')) {
                $uids[] = substr((string) $item['path'], 9);
            }
        }

        return $uids;
    }

    /** @return array{entries: array, elements_sites: array, elements_owners: array, relations: array, assets: array, elements: array} */
    public static function contentRows(string $dir): array
    {
        $rows = [];
        foreach (['entries', 'elements', 'elements_sites', 'elements_owners', 'relations', 'assets'] as $table) {
            $file = "$dir/content/tables/$table.json";
            $rows[$table] = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        }

        return $rows;
    }

    /** @return int[] the entries of the feature's sections (not nested ones) */
    public static function topEntryIds(array $content, array $sectionUids): array
    {
        $set = array_flip(array_map(fn ($uid) => '@uid:' . $uid, $sectionUids));
        $ids = [];
        foreach ($content['entries'] as $row) {
            if (is_string($row['sectionId'] ?? null) && isset($set[$row['sectionId']])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /** The list page's entries row: a top-level entry outside the feature's sections, with the list page's slug */
    public static function pageRow(array $content, string $slug, array $sectionUids): ?array
    {
        if ($slug === '') {
            return null;
        }
        $own = array_flip(array_map(fn ($uid) => '@uid:' . $uid, $sectionUids));
        $withSlug = [];
        foreach ($content['elements_sites'] as $row) {
            if (($row['slug'] ?? null) === $slug) {
                $withSlug[(int) $row['elementId']] = true;
            }
        }
        foreach ($content['entries'] as $row) {
            if (isset($withSlug[(int) $row['id']]) && ($row['sectionId'] ?? null) !== null && !isset($own[$row['sectionId']])) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The roots with everything nested in them (any depth) and the package's elements they relate to (pictures,
     * tags, categories), and those pictures' own nested elements.
     *
     * @param int[] $roots
     * @return int[]
     */
    public static function withOwnedAndRelated(array $content, array $roots): array
    {
        $children = [];
        foreach ($content['entries'] as $row) {
            if (($row['primaryOwnerId'] ?? null) !== null) {
                $children[(int) $row['primaryOwnerId']][] = (int) $row['id'];
            }
        }
        foreach ($content['elements_owners'] as $row) {
            $children[(int) $row['ownerId']][] = (int) $row['elementId'];
        }
        $inPackage = array_flip(array_map(fn ($row) => (int) $row['id'], $content['elements']));
        $related = [];
        foreach ($content['relations'] as $row) {
            $related[(int) $row['sourceId']][] = (int) $row['targetId'];
        }

        $set = [];
        $queue = array_values(array_filter($roots, fn ($id) => isset($inPackage[$id])));
        while ($queue) {
            $id = array_pop($queue);
            if (isset($set[$id])) {
                continue;
            }
            $set[$id] = true;
            foreach (array_merge($children[$id] ?? [], $related[$id] ?? []) as $next) {
                if (!isset($set[$next]) && isset($inPackage[$next])) {
                    $queue[] = $next;
                }
            }
        }
        $ids = array_keys($set);
        sort($ids);

        return $ids;
    }

    /**
     * The Entries sidebar with the sections added: each after the last item under its heading (the heading is
     * added at the end when the site has none). A section already listed is moved.
     *
     * @param array<string, string> $add section UID => heading
     */
    public static function withSources(array $sources, array $add): array
    {
        foreach ($add as $uid => $heading) {
            $key = 'section:' . $uid;
            $item = ['key' => $key, 'type' => 'native'];
            foreach ($sources as $source) {
                if (($source['key'] ?? null) === $key) {
                    $item = $source; // keeps its columns and sort
                }
            }
            $sources = array_values(array_filter($sources, fn ($s) => ($s['key'] ?? null) !== $key));
            $at = null;
            foreach ($sources as $i => $source) {
                if (($source['type'] ?? null) === 'heading') {
                    if ($at !== null) {
                        break;
                    }
                    if (($source['heading'] ?? null) === $heading) {
                        $at = $i + 1;
                    }
                } elseif ($at !== null) {
                    $at = $i + 1;
                }
            }
            if ($at === null) {
                $sources[] = ['heading' => $heading, 'type' => 'heading'];
                $sources[] = $item;
            } else {
                array_splice($sources, $at, 0, [$item]);
            }
        }

        return $sources;
    }

    // ------------------------------------------------------------------ steps

    /**
     * The feature's sections in the Entries sidebar under their headings.
     *
     * @param string[]|null $only these section UIDs only (an update places just the sections it added)
     */
    public static function placeInSidebar(array $manifest, array $schema, ?array $only = null): void
    {
        $uidsByHandle = [];
        foreach ($schema['items'] ?? [] as $item) {
            if (str_starts_with((string) $item['path'], 'sections.')) {
                $uidsByHandle[(string) ($item['config']['handle'] ?? '')] = substr((string) $item['path'], 9);
            }
        }
        $add = [];
        foreach ($manifest['sections'] ?? [] as $section) {
            $uid = $uidsByHandle[$section['handle'] ?? ''] ?? null;
            if ($uid && ($only === null || in_array($uid, $only, true))) {
                $add[$uid] = (string) ($section['heading'] ?? 'Content');
            }
        }
        $path = 'elementSources.' . \craft\elements\Entry::class;
        $projectConfig = Craft::$app->getProjectConfig();
        $sources = $projectConfig->get($path);
        if (!is_array($sources) || !$add) {
            return; // Craft's default sidebar lists every section
        }
        $projectConfig->set($path, self::withSources(array_values($sources), $add), 'Site7 Studio: feature sections in the Entries sidebar');
    }

    /** The menu the footer shows as its second links column: the footer's own choice, else "support" */
    public static function footerMenu(): string
    {
        $footer = \craft\elements\Entry::find()->section('footer')->status(null)->one();
        $handle = $footer && $footer->getFieldLayout()?->getFieldByHandle(self::FOOTER_MENU_FIELD)
            ? trim((string) $footer->getFieldValue(self::FOOTER_MENU_FIELD))
            : '';

        return $handle !== '' ? $handle : self::FOOTER_MENU;
    }

    /** @return array{name: string, uid: string}|null */
    private function addMenuLink(array $manifest, string $menuHandle): ?array
    {
        $label = trim((string) ($manifest['menu']['label'] ?? ''));
        $slug = (string) ($manifest['listPage']['slug'] ?? '');
        $db = Craft::$app->getDb();
        if ($label === '' || $slug === '' || !$db->tableExists('{{%simplerpmenu_items}}')) {
            return null;
        }
        $page = \craft\elements\Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($slug)->status(null)->one();
        $menuId = (new Query())->select('id')->from('{{%simplerpmenu}}')->where(['handle' => $menuHandle])->scalar();
        if (!$page || !$menuId) {
            return null;
        }
        $here = (new Query())->from('{{%simplerpmenu_items}}')->where(['menu_id' => $menuId, 'entry_id' => $page->id, 'parent_id' => 0])->exists();
        if ($here) {
            return null;
        }
        $order = (int) (new Query())->from('{{%simplerpmenu_items}}')->where(['menu_id' => $menuId])->max('item_order');
        $now = Db::prepareDateForDb(new \DateTime());
        $uid = StringHelper::UUID();
        $db->createCommand()->insert('{{%simplerpmenu_items}}', [
            'menu_id' => $menuId, 'parent_id' => 0, 'item_order' => $order + 1, 'name' => $label, 'entry_id' => $page->id,
            'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => $uid,
        ])->execute();

        return ['name' => $label, 'uid' => $uid];
    }

    /** Installs an Entry template from the library when missing, and switches it on */
    public function installTemplate(string $handle): string
    {
        $entry = LibraryFolder::installed('template', $handle);
        if (!$entry) {
            $package = LibraryFolder::find('template', $handle) ?? throw new \Exception('not in the library');
            $entry = (new PackageInstaller())->install($package['dir'])['entry'];
        }
        TemplateSwitch::turnOn($entry);

        return $handle;
    }

    /** Database and config/project into storage/site7-studio/feature-backups/<date>-<handle>; returns the folder */
    public function backup(string $handle): string
    {
        $dir = Craft::getAlias('@storage') . '/' . self::BACKUPS . '/' . date('Ymd-His') . '-' . $handle;
        FileHelper::createDirectory($dir);
        Craft::$app->getDb()->backupTo("$dir/db.sql");
        $project = Craft::getAlias('@config/project');
        if (is_dir($project)) {
            FileHelper::copyDirectory($project, "$dir/project");
        }

        return $dir;
    }

    /** Puts a backup() back */
    public function restore(string $dir): void
    {
        try {
            Craft::$app->getDb()->restore("$dir/db.sql");
            $project = Craft::getAlias('@config/project');
            if (is_dir("$dir/project")) {
                FileHelper::removeDirectory($project);
                FileHelper::copyDirectory("$dir/project", $project);
            }
            Craft::$app->getProjectConfig()->reset();
        } catch (\Throwable $e) {
            Craft::error("Putting the feature backup $dir back failed: " . $e->getMessage(), 'site7-studio');
        }
    }

    /**
     * Entries in the trash in the package's sections (an earlier uninstall): looked up by the sections' UIDs, as
     * the sections themselves may be soft-deleted.
     *
     * @return \craft\elements\Entry[]
     */
    private static function trashedEntries(array $sectionUids): array
    {
        if (!$sectionUids) {
            return [];
        }
        $ids = (new Query())->select(['id'])->from('{{%sections}}')->where(['uid' => $sectionUids])->column();

        return $ids ? \craft\elements\Entry::find()->sectionId($ids)->trashed()->status(null)->site('*')->unique()->all() : [];
    }

    /** The list page in the trash, when there is no live page at its slug */
    private static function trashedPage(string $slug): ?\craft\elements\Entry
    {
        if ($slug === '' || self::pageHere($slug)) {
            return null;
        }

        return \craft\elements\Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($slug)->trashed()->status(null)->one();
    }

    /** @param \craft\elements\Entry[] $entries */
    private function restoreEntries(array $entries): int
    {
        $count = 0;
        foreach ($entries as $entry) {
            if (Craft::$app->getElements()->restoreElement($entry)) {
                $count++;
            } else {
                Craft::warning("Feature install: couldn’t bring entry {$entry->id} back from the trash", 'site7-studio');
            }
        }

        return $count;
    }

    private static function pageHere(string $slug): bool
    {
        return $slug !== '' && \craft\elements\Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($slug)->status(null)->exists();
    }
}
