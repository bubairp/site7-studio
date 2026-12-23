<?php

namespace site7\studio\services\theme;

use Craft;
use craft\helpers\App;
use craft\helpers\FileHelper;
use site7\studio\records\PackageRecord;
use site7\studio\services\library\LibraryUpdater;
use site7\studio\services\support\PackageArchiveHelper;
use site7\studio\Site7Studio;
use Symfony\Component\Process\Process;

/**
 * Updates an installed Theme package (docs/53_LIBRARY_UPDATES.md §4) with
 * LibraryUpdater's rule:
 *   1. code files (templates, modules, frontend sources, web/assets, config,
 *      composer.json/lock) - each file through the rule;
 *   2. composer install + migrations when the Composer files changed, then
 *      plugin/install for plugins the new version adds - subprocesses;
 *   3. structure, plugin settings, CP element sources and settings content,
 *      in a new process (site7-studio/library/apply-theme): Composer may
 *      have replaced vendor/ under this one;
 *   4. the frontend build when frontend sources or templates changed.
 */
class ThemeUpdater extends ThemeInstaller
{
    public const REPORT_PREFIX = 'REPORT:';

    /** @var array{json: mixed, lock: mixed}|null this site's composer.json/lock before applyFiles() wrote anything */
    private ?array $siteComposerBefore = null;

    /** @var string[] Craft plugins the new Theme dropped that composer.json kept, for the report */
    private array $keptSitePlugins = [];

    public function updateTheme(PackageRecord $record, string $baseline, string $dir, callable $log): array
    {
        $old = json_decode((string)file_get_contents("{$baseline}/" . ThemeBuilder::META_FILE), true) ?: [];
        $new = json_decode((string)file_get_contents("{$dir}/" . ThemeBuilder::META_FILE), true) ?: [];
        if (!\site7\studio\services\support\CraftVersion::isCompatible($new['craftVersion'] ?? null)) {
            throw new \Exception('This version of the Theme is for Craft ' . \site7\studio\services\support\CraftVersion::range((string)$new['craftVersion']) . '; this site runs Craft ' . Craft::$app->getVersion() . '.');
        }
        // Before any file changes: a Theme on the site7/theme package removes
        // the core templates an older Site7 Studio can't find anywhere else.
        $minimum = (string)((json_decode((string)@file_get_contents("{$dir}/manifest.json"), true) ?: [])['minimumSite7Version'] ?? '');
        if (!\site7\studio\services\support\StudioVersion::satisfies($minimum)) {
            throw new \Exception(\site7\studio\services\support\StudioVersion::refusal('This version of the Theme', $minimum));
        }
        $root = $this->root();

        // Every file this update may write or delete is kept aside first; if any
        // step fails, they're put back (and vendor/ follows the restored lock),
        // so the site keeps working on the installed version (docs/43 #52).
        $backup = $this->backupFiles("{$baseline}/files", "{$dir}/files", $root);
        $composerTouched = false;
        try {
            $report = $this->updateThemeSteps($record, $baseline, $dir, $old, $new, $root, $log, $composerTouched);
        } catch (\Throwable $e) {
            $restored = $this->restoreFiles($backup, $root);
            $message = $e->getMessage() . " The Theme's files were put back as they were ({$restored} files).";
            if ($composerTouched) {
                $result = ['errors' => [], 'warnings' => []];
                $message .= $this->composerInstall($root, $result, $log)
                    ? ' composer install was run again, so vendor/ matches them.'
                    : ' composer install could not be run again: ' . implode(' ', $result['errors']) . ' Run composer install yourself.';
            }
            throw new \Exception($message, 0, $e);
        }
        FileHelper::removeDirectory($backup['dir']);

        // Parts the Theme dropped that this site still has: listed, never removed here (RetiredParts)
        try {
            if ($retired = (new RetiredParts())->check()['parts']) {
                $report['notes'][] = count($retired) . ' retired Theme part(s) on this site (' . implode(', ', array_column($retired, 'label'))
                    . '): Site7 Studio → Updates → Retired Theme parts removes them.';
            }
        } catch (\Throwable $e) {
            Craft::warning('Retired Theme parts: ' . $e->getMessage(), 'site7-studio');
        }

        return $report;
    }

    /**
     * The steps of updateTheme() after its backup; any exception means
     * "put the files back". $composerTouched tells the caller whether
     * vendor/ may have changed.
     */
    private function updateThemeSteps(PackageRecord $record, string $baseline, string $dir, array $old, array $new, string $root, callable $log, bool &$composerTouched): array
    {
        $php = App::phpExecutable() ?? 'php';
        $result = ['errors' => [], 'warnings' => []];

        // $arrived: files the Theme changed that this site now has as the new
        // version has them - written by this run, or by an earlier run that
        // failed after writing them, so the steps below are redone on a retry.
        [$report, $arrived] = $this->applyFiles("{$baseline}/files", "{$dir}/files", $root);
        $log('Code files: ' . LibraryUpdater::summary($report));

        // installPackages() copies both Composer files from the Theme, so only
        // when neither is the customer's own.
        $composerKept = (bool)array_intersect($report['kept'], ['file composer.json', 'file composer.lock']);
        if (array_intersect($arrived, ['composer.json', 'composer.lock']) && !$composerKept) {
            // Never run Composer with files that would uninstall this site's
            // own Site7 Studio (docs/43 #51).
            if (self::requiresSite7($this->siteComposerBefore['json'] ?? null) && !self::requiresSite7(json_decode((string)@file_get_contents("{$root}/composer.json"), true))) {
                throw new \Exception('The new composer.json would remove Site7 Studio from this site, so Composer was not run. Nothing was installed or removed.');
            }
            $composerTouched = true;
            if (!$this->installPackages("{$dir}/files", $root, $result, $log)) {
                throw new \Exception(implode(' ', $result['errors']));
            }
        } elseif ($composerKept) {
            $report['notes'][] = 'composer.json/lock were changed on this site, so the Theme\'s new Composer packages were not installed - merge them and run composer install.';
        }
        // A folder package Composer copies into vendor/ (symlink false, e.g.
        // themes/site7 → vendor/site7/theme) keeps its old files there: its
        // version doesn't change, so composer install leaves it alone.
        $reinstall = self::copiedPackagesChanged($root, $arrived);
        if ($reinstall) {
            $composerTouched = true;
            $composerPhar = Craft::$app->getRuntimePath() . '/composer.phar';
            copy(Craft::getAlias('@lib/composer.phar'), $composerPhar);
            if (!$this->run(array_merge([$php, $composerPhar, 'reinstall'], $reinstall, ['--no-interaction', '--no-scripts', '--working-dir=' . $root]), $root, 'composer reinstall ' . implode(' ', $reinstall), $result, $log)) {
                throw new \Exception(implode(' ', $result['errors']));
            }
        }
        foreach (array_diff($new['plugins'] ?? [], $old['plugins'] ?? []) as $pluginHandle) {
            if (Craft::$app->getPlugins()->isPluginInstalled($pluginHandle)) {
                continue;
            }
            if (!$this->run([$php, "{$root}/craft", 'plugin/install', $pluginHandle], $root, "plugin {$pluginHandle}", $result, $log)) {
                throw new \Exception(implode(' ', $result['errors']));
            }
            $report['added'][] = "plugin {$pluginHandle}";
        }

        // QA only: SITE7_TEST_FAIL_THEME_UPDATE=structure (Craft devMode) makes
        // this step fail, to test the restore above (docs/56).
        if (Craft::$app->getConfig()->getGeneral()->devMode && App::env('SITE7_TEST_FAIL_THEME_UPDATE') === 'structure') {
            throw new \Exception('Applying the structure and settings failed: forced by SITE7_TEST_FAIL_THEME_UPDATE.');
        }
        $process = new Process([$php, "{$root}/craft", 'site7-studio/library/apply-theme', $record->handle, $baseline], $root);
        $process->setTimeout(1200);
        $process->run();
        $applied = null;
        foreach (explode("\n", $process->getOutput()) as $line) {
            if (str_starts_with($line, self::REPORT_PREFIX)) {
                $applied = json_decode(substr($line, strlen(self::REPORT_PREFIX)), true);
            }
        }
        if (!$process->isSuccessful() || !is_array($applied)) {
            throw new \Exception('Applying the structure and settings failed: ' . substr(trim($process->getErrorOutput() ?: $process->getOutput()), -1500));
        }
        $log('Structure, plugin settings and settings content: ' . LibraryUpdater::summary($applied));
        $report = LibraryUpdater::mergeReports($report, $applied);
        self::reloadProjectConfig();
        if ($note = RecaptchaGuard::switchOffWithoutKeys()) {
            $report['notes'][] = $note;
        }

        // A Theme that ships its built frontend updates it through the file
        // rule above; only one without it is rebuilt here.
        $rebuild = empty($new['builtFrontend']) && array_filter($arrived, fn($path) => preg_match('#^(frontend|templates)/#', $path));
        // A site that builds its own CSS (its build's manifest isn't the
        // Theme's, so it was kept) or whose app.css was just merged needs its
        // own build: the Theme's prebuilt one lacks its rules.
        $ownManifest = !empty($new['builtFrontend']) ? "file {$new['builtFrontend']}/.vite/manifest.json" : null;
        $ownBuild = ($ownManifest !== null && in_array($ownManifest, $report['kept'], true)) || in_array(CssMerge::ENTRY, $arrived, true);
        if ($rebuild) {
            $this->buildFrontend($root, $result, $log);
            $report['notes'] = array_merge($report['notes'], $result['warnings']);
        } elseif ($ownBuild) {
            $built = $this->buildOwnFrontend($root, $log);
            if ($built === true && $ownManifest !== null && in_array($ownManifest, $report['kept'], true)) {
                $report['kept'] = array_values(array_diff($report['kept'], [$ownManifest]));
                $report['updated'][] = "{$ownManifest} (rebuilt on this site)";
            }
            if (is_string($built)) {
                $report['notes'][] = $built;
            }
        }

        return $report;
    }

    /**
     * Copies every site file the installed or the new Theme version ships
     * (plus composer.json/lock) to storage/site7-studio/update-backups/,
     * and lists those that don't exist yet, so restoreFiles() can undo
     * whatever this update writes, adds or deletes.
     *
     * @return array{dir: string, missing: string[]}
     */
    public function backupFiles(string $baselineFiles, string $newFiles, string $root): array
    {
        $dir = Craft::getAlias('@storage') . '/site7-studio/update-backups/' . date('Ymd-His') . '-theme-' . substr(md5(uniqid('', true)), 0, 6);
        FileHelper::createDirectory("{$dir}/files");
        $missing = [];
        foreach (array_unique(array_merge(self::relativeFiles($baselineFiles), self::relativeFiles($newFiles), ['composer.json', 'composer.lock'])) as $path) {
            if (str_starts_with($path, 'config/project/')) {
                continue;
            }
            if (is_file("{$root}/{$path}")) {
                FileHelper::createDirectory(dirname("{$dir}/files/{$path}"));
                copy("{$root}/{$path}", "{$dir}/files/{$path}");
            } else {
                $missing[] = $path;
            }
        }
        file_put_contents("{$dir}/missing.json", json_encode($missing));

        return ['dir' => $dir, 'missing' => $missing];
    }

    /** Puts backupFiles()'s copies back and deletes the files that didn't exist; returns how many files changed. */
    public function restoreFiles(array $backup, string $root): int
    {
        $count = 0;
        foreach (self::relativeFiles("{$backup['dir']}/files") as $path) {
            $target = "{$root}/{$path}";
            if (!is_file($target) || PackageArchiveHelper::computeFileChecksum($target) !== PackageArchiveHelper::computeFileChecksum("{$backup['dir']}/files/{$path}")) {
                FileHelper::createDirectory(dirname($target));
                copy("{$backup['dir']}/files/{$path}", $target);
                $count++;
            }
        }
        foreach ($backup['missing'] as $path) {
            if (is_file("{$root}/{$path}")) {
                unlink("{$root}/{$path}");
                $count++;
            }
        }

        return $count;
    }

    /**
     * npm run build for a site that builds its own CSS, after Composer (the
     * build imports vendor/site7/theme). True when it built; otherwise what
     * the site should do. A failed build doesn't fail the update: the site
     * keeps its previous CSS.
     */
    private function buildOwnFrontend(string $root, callable $log): bool|string
    {
        $npm = (new \Symfony\Component\Process\ExecutableFinder())->find('npm');
        if (!$npm || !is_file("{$root}/frontend/package.json")) {
            return 'This site builds its own CSS: run npm run build in frontend/ to include the new Theme (until then it keeps its previous CSS).';
        }
        $result = ['errors' => [], 'warnings' => []];
        $this->buildFrontend($root, $result, $log);

        return $result['errors']
            ? 'npm run build failed, so this site keeps its previous CSS: ' . implode(' ', $result['errors'])
            : true;
    }

    /**
     * Composer packages from a folder of this site that Composer copies
     * (repository type "path", symlink false) and whose files this update
     * changed, by name.
     *
     * @param string[] $arrived site paths the update wrote
     * @return string[]
     */
    public static function copiedPackagesChanged(string $root, array $arrived): array
    {
        $json = json_decode((string)@file_get_contents("{$root}/composer.json"), true);
        $names = [];
        foreach ($json['repositories'] ?? [] as $repo) {
            if (($repo['type'] ?? '') !== 'path' || ($repo['options']['symlink'] ?? null) !== false) {
                continue;
            }
            $folder = trim((string)($repo['url'] ?? ''), '/');
            if ($folder === '' || str_contains($folder, '*') || str_starts_with($folder, '.')) {
                continue;
            }
            $name = (json_decode((string)@file_get_contents("{$root}/{$folder}/composer.json"), true) ?: [])['name'] ?? null;
            if (!$name || !is_dir("{$root}/vendor/{$name}")) {
                continue;
            }
            foreach ($arrived as $path) {
                if (str_starts_with($path, "{$folder}/")) {
                    $names[] = $name;
                    break;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** composer install from this site's own composer.lock, as installPackages() runs it. */
    private function composerInstall(string $root, array &$result, callable $log): bool
    {
        $php = App::phpExecutable() ?? 'php';
        $composerPhar = Craft::$app->getRuntimePath() . '/composer.phar';
        copy(Craft::getAlias('@lib/composer.phar'), $composerPhar);

        return $this->run([$php, $composerPhar, 'install', '--no-interaction', '--no-scripts', '--working-dir=' . $root], $root, 'composer install (restore)', $result, $log);
    }

    /**
     * Every code file the installed or the new version ships, mapped
     * files/<path> -> <site root>/<path> as ThemeInstaller copied it.
     *
     * @return array{0: array, 1: string[]} report, and the paths the Theme
     *   changed that this site now has as the new version has them
     */
    public function applyFiles(string $baselineFiles, string $newFiles, string $root): array
    {
        $report = LibraryUpdater::emptyReport();
        $changed = [];
        // This site's Composer files as they were, read before either is
        // written: the Theme's are applied with this site's own Site7 Studio
        // merged in (docs/49 §2d), and installPackages() reads them afterwards.
        $this->siteComposerBefore = [
            'json' => json_decode((string)@file_get_contents("{$root}/composer.json"), true),
            'lock' => json_decode((string)@file_get_contents("{$root}/composer.lock"), true),
        ];
        // composer.lock is compared against composer.json (its content-hash),
        // so both are compared as they were: comparing the lock against an
        // already-written new composer.json made it look up to date, and it
        // was never written (docs/43 #51).
        $siteComposer = Craft::$app->getRuntimePath() . '/site7-theme-site-composer-' . md5($root);
        FileHelper::createDirectory($siteComposer);
        foreach (['composer.json', 'composer.lock'] as $composerFile) {
            @unlink("{$siteComposer}/{$composerFile}");
            if (is_file("{$root}/{$composerFile}")) {
                copy("{$root}/{$composerFile}", "{$siteComposer}/{$composerFile}");
            }
        }
        foreach (array_unique(array_merge(self::relativeFiles($baselineFiles), self::relativeFiles($newFiles))) as $path) {
            if (str_starts_with($path, 'config/project/')) {
                continue;
            }
            $target = "{$root}/{$path}";
            $source = "{$newFiles}/{$path}";
            // The Tailwind safelist only grows: this site's list (its own
            // blocks merged in) plus the new Theme's, never replaced (docs/59).
            if (basename($path) === TailwindSafelist::FILE) {
                $incomingList = is_file($source) ? TailwindSafelist::parseList((string)file_get_contents($source)) : [];
                $liveList = is_file($target) ? TailwindSafelist::parseList((string)file_get_contents($target)) : [];
                if (array_diff($incomingList, $liveList)) {
                    FileHelper::createDirectory(dirname($target));
                    file_put_contents($target, TailwindSafelist::render(array_merge($liveList, $incomingList)));
                    $report[$liveList ? 'updated' : 'added'][] = "file {$path} (merged)";
                    $changed[] = $path;
                } else {
                    $report['unchanged']++;
                }
                continue;
            }
            [$base, $live, $incoming] = ["{$baselineFiles}/{$path}", $target, $source];
            // The site's composer files hold its own Site7 Studio, the Theme's
            // don't (docs/49 §2d): compare all three without it.
            if (in_array($path, ['composer.json', 'composer.lock'], true)) {
                [$base, $live, $incoming] = [self::withoutSite7($baselineFiles, $path), self::withoutSite7($siteComposer, $path), self::withoutSite7($newFiles, $path)];
            }
            if (!is_file($incoming)) {
                // Gone from the Theme: removed here too, unless edited here.
                if (is_file($base) && is_file($live)) {
                    if (PackageArchiveHelper::computeFileChecksum($live) === PackageArchiveHelper::computeFileChecksum($base)) {
                        unlink($target);
                        $report['trashed'][] = "file {$path}";
                        $changed[] = $path;
                    } else {
                        $report['kept'][] = "file {$path} (removed from the Theme, edited here)";
                        if (str_starts_with($path, 'frontend/src/css/')) {
                            $report['notes'][] = "{$path} was edited on this site but the Theme no longer uses it, so nothing imports it now: move your changes into " . CssMerge::ENTRY . ' (below the theme), then delete it.';
                        }
                    }
                }
                continue;
            }
            $decision = LibraryUpdater::decideFile($base, $live, $incoming);
            if ($decision === 'apply') {
                $report[is_file($target) ? 'updated' : 'added'][] = "file {$path}";
                FileHelper::createDirectory(dirname($target));
                if (in_array($path, ['composer.json', 'composer.lock'], true)) {
                    // The Theme's file, with this site's Site7 Studio kept (docs/43 #51).
                    file_put_contents($target, $this->composerFileWithSite7($newFiles, $path));
                    if ($path === 'composer.json') {
                        foreach ($this->keptSitePlugins as $package) {
                            $report['notes'][] = "The Theme no longer uses {$package}; it was kept because this site has it installed. Remove it with composer remove {$package} when it's no longer needed.";
                        }
                    }
                } else {
                    copy($source, $target);
                }
                $changed[] = $path;
            } elseif ($decision === 'kept' && $path === CssMerge::ENTRY
                && ($additions = CssMerge::additions((string)file_get_contents($base), (string)file_get_contents($live))) !== null) {
                // The site only added rules to app.css: the new one, with them (CssMerge).
                file_put_contents($target, CssMerge::merge((string)file_get_contents($source), $additions));
                $report['updated'][] = "file {$path} (merged: this site's " . count($additions) . ' added lines kept)';
                $changed[] = $path;
            } elseif ($decision === 'kept') {
                $report['kept'][] = "file {$path}";
                if ($path === CssMerge::ENTRY) {
                    file_put_contents("{$target}.site7-new", (string)file_get_contents($source));
                    $report['notes'][] = "{$path} was changed on this site in a way that can't be merged automatically, so it was kept. The Theme's new version is next to it as app.css.site7-new: move your changes into it, replace app.css with it, and run npm run build.";
                }
            } else {
                $report['unchanged']++;
                // Changed upstream and already here (an earlier, failed run).
                $incomingSum = PackageArchiveHelper::computeFileChecksum($incoming);
                if ($incomingSum !== PackageArchiveHelper::computeFileChecksum($base) && $incomingSum === PackageArchiveHelper::computeFileChecksum($live)) {
                    $changed[] = $path;
                }
            }
        }

        return [$report, $changed];
    }

    /**
     * The new process of updateTheme(): structure, plugin settings, element
     * sources and settings content through the rule.
     */
    public function applyStructureAndContent(string $handle, string $baseline): array
    {
        $packageManager = Site7Studio::getInstance()->packageManager;
        $record = $packageManager->getPackageByHandle($handle) ?? throw new \Exception("Package '{$handle}' was not found.");
        $dir = (string)$packageManager->getPackagePath($handle);
        $updater = new LibraryUpdater();
        $schemaService = new ThemeSchemaService();

        // Optional sections this site doesn't have stay away (docs/49 §2c),
        // with their settings content.
        $oldMeta = json_decode((string)file_get_contents("{$baseline}/" . ThemeBuilder::META_FILE), true) ?: [];
        $meta = json_decode((string)file_get_contents("{$dir}/" . ThemeBuilder::META_FILE), true) ?: [];
        $absent = array_values(array_filter(
            array_unique(array_merge($oldMeta['optionalSections'] ?? [], $meta['optionalSections'] ?? [])),
            fn($sectionHandle) => Craft::$app->getEntries()->getSectionByHandle($sectionHandle) === null
        ));
        $skipIds = [];
        foreach ($absent as $sectionHandle) {
            $skipIds = array_merge($skipIds, $oldMeta['sectionContent'][$sectionHandle] ?? [], $meta['sectionContent'][$sectionHandle] ?? []);
        }
        // Site features' content is theirs (docs/65 §7): an update from a Theme that still carried it must not trash
        // it because the new Theme hasn't it
        $featureSectionUids = array_keys(array_merge((array) ($oldMeta['featureSectionUids'] ?? []), (array) ($meta['featureSectionUids'] ?? [])));
        $skipIds = array_merge($skipIds, ThemeFeatures::contentIds($baseline, $featureSectionUids), ThemeFeatures::contentIds($dir, $featureSectionUids));
        $oldSchema = $schemaService->forThisSite(ThemeSchemaService::withoutSections(json_decode((string)file_get_contents("{$baseline}/" . ThemeSchemaService::FILE), true), $absent));
        $newSchema = $schemaService->forThisSite(ThemeSchemaService::withoutSections(json_decode((string)file_get_contents("{$dir}/" . ThemeSchemaService::FILE), true), $absent));
        $oldItems = array_column($oldSchema['items'], 'config', 'path');
        $newItems = array_map(fn($item) => ['path' => $item['path'], 'label' => $item['path'] . " ({$item['handle']})", 'config' => $item['config']], $newSchema['items']);
        // The page-builder field itself is left as this site has it (it only
        // holds the Container; sites from older Themes have other blocks on
        // it). The Container's columns and elements update like any field.
        $structure = $updater->applyItems($oldItems, $newItems, $record, ["fields.{$newSchema['pageBuilderField']}"]);

        $oldExtras = $this->extras($baseline, $oldSchema, $schemaService);
        $newExtras = $this->extras($dir, $newSchema, $schemaService);
        $settings = $updater->applyItems($oldExtras, array_map(
            fn($path) => ['path' => $path, 'label' => $path, 'config' => $newExtras[$path]],
            array_keys($newExtras)
        ), $record);

        $sectionUids = [];
        foreach ($meta['settingsSections'] ?? [] as $sectionHandle) {
            if ($section = Craft::$app->getEntries()->getSectionByHandle($sectionHandle)) {
                $sectionUids[] = $section->uid;
            }
        }
        $content = $updater->applyContent($baseline, $dir, ['sectionUids' => $sectionUids], ThemeBuilder::SETTINGS_PLUGIN_TABLES, array_unique($skipIds));

        return LibraryUpdater::mergeReports($structure, $settings, $content);
    }

    /**
     * Plugin settings (of plugins installed here) and CP element sources,
     * as project config path => config.
     */
    private function extras(string $packageDir, array $schema, ThemeSchemaService $schemaService): array
    {
        $plugins = $schemaService->forThisSite(['sourceSites' => $schema['sourceSites'] ?? [], 'sourceSiteGroups' => $schema['sourceSiteGroups'] ?? []]
            + (json_decode((string)@file_get_contents("{$packageDir}/" . ThemeBuilder::PLUGINS_FILE), true) ?: []));
        $projectConfig = Craft::$app->getProjectConfig();
        $items = [];
        foreach ($plugins['plugins'] ?? [] as $pluginHandle => $config) {
            if (isset($config['settings']) && $projectConfig->get("plugins.{$pluginHandle}") !== null) {
                $items["plugins.{$pluginHandle}.settings"] = $config['settings'];
            }
        }
        if (!empty($plugins['elementSources'])) {
            $items['elementSources'] = $plugins['elementSources'];
        }

        return $items;
    }

    /**
     * The Theme's $file (composer.json or composer.lock) with this site's own
     * Site7 Studio - require line, repository, locked version - as it was
     * before this update wrote anything, and every other Craft plugin this
     * site requires that the new Theme no longer has: Composer would delete
     * its code while Craft still has it installed (docs/43 #51). The Theme's
     * file unchanged when this site's Composer files can't be read.
     */
    private function composerFileWithSite7(string $newFiles, string $file): string
    {
        $incoming = (string)file_get_contents("{$newFiles}/{$file}");
        $json = json_decode((string)@file_get_contents("{$newFiles}/composer.json"), true);
        $lock = json_decode((string)@file_get_contents("{$newFiles}/composer.lock"), true);
        $siteJson = $this->siteComposerBefore['json'] ?? null;
        $siteLock = $this->siteComposerBefore['lock'] ?? null;
        if (!is_array($json) || !is_array($lock) || !is_array($siteJson) || !is_array($siteLock)) {
            return $incoming;
        }
        $keep = $this->sitePluginsToKeep($lock, $siteJson, $siteLock);
        $this->keptSitePlugins = array_values(array_filter($keep, fn($package) => $package !== \site7\studio\services\sitekit\ComposerFiles::SITE7_PACKAGE && isset($siteJson['require'][$package])));
        foreach ($keep as $package) {
            [$json, $lock] = \site7\studio\services\sitekit\ComposerFiles::withPackageFrom($json, $lock, $siteJson, $siteLock, $package);
        }

        return \site7\studio\services\sitekit\ComposerFiles::encode($file === 'composer.json' ? $json : $lock);
    }

    /**
     * Site7 Studio, plus the Craft plugins (type craft-plugin) this site
     * requires that the new Theme's lock doesn't have.
     *
     * @return string[] package names
     */
    private function sitePluginsToKeep(array $newLock, array $siteJson, array $siteLock): array
    {
        $incoming = array_column($newLock['packages'] ?? [], 'name');
        $keep = [\site7\studio\services\sitekit\ComposerFiles::SITE7_PACKAGE];
        foreach ($siteLock['packages'] ?? [] as $entry) {
            $name = $entry['name'] ?? null;
            if ($name && ($entry['type'] ?? null) === 'craft-plugin' && isset($siteJson['require'][$name]) && !in_array($name, $incoming, true)) {
                $keep[] = $name;
            }
        }

        return array_values(array_unique($keep));
    }

    /**
     * The structure step ran in another process and raised the stored project
     * config version; this process still has the old one loaded, so its next
     * project config write (a block or page installed later in the same run)
     * failed with "The loaded project config is out-of-date" (docs/43 #54).
     * Reload it, and the fields and entry types that process changed.
     */
    private static function reloadProjectConfig(): void
    {
        Craft::$app->getIsInstalled(true);
        Craft::$app->getProjectConfig()->reset();
        Craft::$app->getFields()->refreshFields();
        Craft::$app->getEntries()->refreshEntryTypes();
    }

    /** Whether a decoded composer.json requires Site7 Studio. */
    private static function requiresSite7(mixed $json): bool
    {
        return is_array($json) && isset($json['require'][\site7\studio\services\sitekit\ComposerFiles::SITE7_PACKAGE]);
    }

    /**
     * A temporary copy of $dir/$file (composer.json or composer.lock)
     * without Site7 Studio, for comparing; the original when it can't be read.
     */
    private static function withoutSite7(string $dir, string $file): string
    {
        $json = json_decode((string)@file_get_contents("{$dir}/composer.json"), true);
        $lock = json_decode((string)@file_get_contents("{$dir}/composer.lock"), true);
        if (!is_array($json) || !is_array($lock)) {
            return "{$dir}/{$file}";
        }
        [$json, $lock] = \site7\studio\services\sitekit\ComposerFiles::withoutPackage($json, $lock, \site7\studio\services\sitekit\ComposerFiles::SITE7_PACKAGE);
        $temp = Craft::$app->getRuntimePath() . '/site7-theme-compare-' . md5($dir) . "-{$file}";
        file_put_contents($temp, \site7\studio\services\sitekit\ComposerFiles::encode($file === 'composer.json' ? $json : $lock));

        return $temp;
    }

    /** @return string[] paths relative to $dir */
    private static function relativeFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        return array_map(
            fn($file) => ltrim(str_replace('\\', '/', substr($file, strlen($dir))), '/'),
            FileHelper::findFiles($dir)
        );
    }
}
