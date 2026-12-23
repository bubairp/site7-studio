<?php

namespace site7\studio\console\controllers;

use craft\console\Controller;
use site7\studio\services\features\FeatureBuilder;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureInstaller;
use site7\studio\services\features\FeatureUninstaller;
use site7\studio\services\features\FeatureUpdater;
use site7\studio\services\sections\PackageVersion;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Site feature packages (docs/65 §2), for the library team: build a feature from this site into the library folder
 * (the repo), from its library manifest.
 *
 *   php craft site7-studio/features/check <handle>
 *   php craft site7-studio/features/build <handle> [--version=1.0.1]
 *   php craft site7-studio/features/build-all
 *
 * And for any site (docs/65 §3), where admin changes are allowed:
 *
 *   php craft site7-studio/features/install <handle> [--samples=0] [--restore=0] [--dry-run]
 *   php craft site7-studio/features/update <handle> [--new-layouts=1 [--drop-own=1]] [--dry-run]
 *   php craft site7-studio/features/uninstall <handle> [--trash=1] [--dry-run]
 */
class FeaturesController extends Controller
{
    /** The new version; empty: the library's version when the package has no schema yet, else its next patch */
    public string $version = '';

    /** install / import-content: with the sample entries (1) or the list page only (0) */
    public int $samples = 1;
    /** install / update / uninstall: only say what it would do */
    public bool $dryRun = false;
    /** install: bring its entries from an earlier uninstall back from the trash (1), or leave them there (0) */
    public int $restore = 1;
    /** uninstall: move its entries to the trash first (1) */
    public int $trash = 0;
    /** update: Use the new layout - layouts this site changed become the new version's too (1) */
    public int $newLayouts = 0;
    /** update, with --new-layouts=1: leave this site's own fields out of those layouts (1) */
    public int $dropOwn = 0;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'build' => ['version'],
            'install' => ['samples', 'restore', 'dryRun'],
            'update' => ['newLayouts', 'dropOwn', 'dryRun'],
            'uninstall' => ['trash', 'dryRun'],
            'import-content' => ['samples'],
            default => [],
        });
    }

    /** Installs a feature from the library on this site (docs/65 §3) */
    public function actionInstall(string $handle): int
    {
        $feature = $this->feature($handle);
        if (!$feature) {
            return ExitCode::DATAERR;
        }
        $installer = new FeatureInstaller();
        $check = $installer->check($feature);
        $title = (string) ($feature['manifest']['title'] ?? $handle);
        $this->stdout(sprintf("%s %s: %d parts to add (%d here already), %d entries, %d pictures, list page: %s, menu link: %s, templates: %s\n",
            $title, $feature['manifest']['version'] ?? '', $check['create'], $check['reuse'], $check['entries'], $check['pictures'],
            $check['listPage'] ?? '-', $check['menu'] ?? '-', implode(', ', $check['templates']) ?: '-'));
        foreach ($check['notes'] as $note) {
            $this->stdout("  Note: $note\n", Console::FG_YELLOW);
        }
        if ($check['errors']) {
            foreach ($check['errors'] as $error) {
                $this->stderr("  $error\n", Console::FG_RED);
            }

            return ExitCode::UNSPECIFIED_ERROR;
        }
        if ($this->dryRun) {
            $this->stdout("Dry run: nothing changed.\n");

            return ExitCode::OK;
        }
        try {
            $result = $installer->install($feature, (bool) $this->samples, fn (string $line) => $this->stdout("  $line\n"), (bool) $this->restore);
        } catch (\Throwable $e) {
            $this->stderr("Not installed: {$e->getMessage()}\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        foreach (array_diff($result['notes'], $check['notes']) as $note) {
            $this->stdout("  Note: $note\n", Console::FG_YELLOW);
        }
        $this->stdout("$title installed.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /** Updates an installed feature to the library's version: adds only (docs/65 §5) */
    public function actionUpdate(string $handle): int
    {
        $feature = $this->feature($handle);
        if (!$feature) {
            return ExitCode::DATAERR;
        }
        $updater = new FeatureUpdater();
        $newLayouts = (bool) $this->newLayouts;
        $dropOwn = $newLayouts && $this->dropOwn;
        $check = $updater->check($feature, $newLayouts, $dropOwn);
        $title = (string) ($feature['manifest']['title'] ?? $handle);
        $this->stdout(sprintf("%s %s → %s: %d change(s)\n", $title, $check['from'] ?? '(no record)', $check['to'], $check['changes']));
        foreach ($check['differ'] as $differ) {
            $this->stdout("  Layout unlike the new version's (--new-layouts=1 makes it the same): {$differ['label']}"
                . ($differ['own'] ? '; this site’s own fields: ' . implode(', ', $differ['own']) : '') . "\n", Console::FG_GREY);
        }
        foreach (['add' => 'Adds', 'layouts' => 'Layout', 'options' => 'Options', 'sectionTypes' => 'Section', 'templates' => 'Entry template'] as $key => $label) {
            foreach ($check[$key] as $line) {
                $this->stdout("  $label: $line\n");
            }
        }
        foreach ($check['kept'] as $line) {
            $this->stdout("  Kept as here: $line\n", Console::FG_GREY);
        }
        foreach ($check['notes'] as $note) {
            $this->stdout("  Note: $note\n", Console::FG_YELLOW);
        }
        if ($check['errors']) {
            foreach ($check['errors'] as $error) {
                $this->stderr("  $error\n", Console::FG_RED);
            }

            return ExitCode::UNSPECIFIED_ERROR;
        }
        if ($this->dryRun) {
            $this->stdout("Dry run: nothing changed.\n");

            return ExitCode::OK;
        }
        try {
            $result = $updater->update($feature, fn (string $line) => $this->stdout("  $line\n"), $newLayouts, $dropOwn);
        } catch (\Throwable $e) {
            $this->stderr("Not updated: {$e->getMessage()}\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        foreach (array_diff($result['notes'], $check['notes']) as $note) {
            $this->stdout("  Note: $note\n", Console::FG_YELLOW);
        }
        $this->stdout("$title updated to {$check['to']}.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /** Takes an installed feature off this site (docs/65 §6) */
    public function actionUninstall(string $handle): int
    {
        $feature = $this->feature($handle);
        if (!$feature) {
            return ExitCode::DATAERR;
        }
        $uninstaller = new FeatureUninstaller();
        $check = $uninstaller->check($feature);
        $title = (string) ($feature['manifest']['title'] ?? $handle);
        $this->stdout(sprintf("%s: %d entries, list page: %s, menu links: %s, templates off: %s\n", $title, $check['entries'],
            $check['listPage'] ?? '-', implode(', ', $check['menu']) ?: '-', implode(', ', $check['templates']) ?: '-'));
        foreach ($check['remove'] as $line) {
            $this->stdout("  Removes: $line\n");
        }
        foreach ($check['keep'] as $line) {
            $this->stdout("  Keeps (used elsewhere): $line\n");
        }
        foreach ($check['uses'] as $line) {
            $this->stdout("  Shows nothing until installed again: $line\n", Console::FG_YELLOW);
        }
        foreach ($check['notes'] as $note) {
            $this->stdout("  Note: $note\n", Console::FG_YELLOW);
        }
        $errors = $check['errors'];
        if ($check['entries'] > 0 && !$this->trash) {
            $errors[] = "Its sections have {$check['entries']} entries: add --trash=1 to move them to the trash, or delete them first.";
        }
        if ($errors) {
            foreach ($errors as $error) {
                $this->stderr("  $error\n", Console::FG_RED);
            }

            return ExitCode::UNSPECIFIED_ERROR;
        }
        if ($this->dryRun) {
            $this->stdout("Dry run: nothing changed.\n");

            return ExitCode::OK;
        }
        try {
            $uninstaller->uninstall($feature, (bool) $this->trash, fn (string $line) => $this->stdout("  $line\n"));
        } catch (\Throwable $e) {
            $this->stderr("Not uninstalled: {$e->getMessage()}\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("$title uninstalled.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /** Used by install, in a process of its own: the feature's content (prints a report line) */
    public function actionImportContent(string $handle): int
    {
        $feature = $this->feature($handle);
        if (!$feature) {
            return ExitCode::DATAERR;
        }
        $counts = (new FeatureInstaller())->importContentHere($feature, (bool) $this->samples);
        $this->stdout(FeatureInstaller::REPORT_PREFIX . json_encode($counts) . "\n");

        return ExitCode::OK;
    }

    /** What would go, and whether it changed since the library's version */
    public function actionCheck(string $handle): int
    {
        $feature = $this->feature($handle);
        if (!$feature) {
            return ExitCode::DATAERR;
        }
        $report = (new FeatureBuilder())->check($feature['manifest']);
        $this->report($handle, $report);
        $this->stdout(($report['changed'] ? 'Changed since the library\'s version.' : 'Nothing changed.') . "\n");

        return ExitCode::OK;
    }

    public function actionBuild(string $handle): int
    {
        $feature = $this->feature($handle);
        if (!$feature) {
            return ExitCode::DATAERR;
        }

        return $this->build($feature, $this->version) ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /** Every feature in the library: the ones whose content or structure changed get their next patch */
    public function actionBuildAll(): int
    {
        $ok = true;
        foreach (FeatureCatalog::all() as $feature) {
            $ok = $this->build($feature, '') && $ok;
        }

        return $ok ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    private function build(array $feature, string $version): bool
    {
        $handle = $feature['handle'];
        $manifest = $feature['manifest'];
        if ($feature['errors']) {
            $this->stderr("$handle: " . implode(' ', $feature['errors']) . "\n", Console::FG_RED);

            return false;
        }
        $built = is_file($feature['dir'] . '/' . FeatureBuilder::SCHEMA_FILE);
        $builder = new FeatureBuilder();
        if ($version === '' && $built && !$builder->check($manifest)['changed']) {
            $this->stdout("$handle {$manifest['version']}: nothing changed.\n");

            return true;
        }
        $manifest['version'] = $version !== '' ? $version : ($built ? PackageVersion::next($manifest['version']) : $manifest['version']);
        if ($built && !PackageVersion::newer($manifest['version'], (string) $feature['manifest']['version'])) {
            $this->stderr("$handle: the version must be after {$feature['manifest']['version']}.\n", Console::FG_RED);

            return false;
        }
        try {
            $result = $builder->write($manifest);
        } catch (\Throwable $e) {
            $this->stderr("$handle: {$e->getMessage()}\n", Console::FG_RED);

            return false;
        }
        $this->report($handle . ' ' . $manifest['version'], $result['report']);
        $this->stdout("Written.\n", Console::FG_GREEN);

        return true;
    }

    private function feature(string $handle): ?array
    {
        $feature = FeatureCatalog::find($handle);
        if (!$feature) {
            $this->stderr("No feature \"$handle\" in the library.\n", Console::FG_RED);
        }

        return $feature;
    }

    private function report(string $label, array $r): void
    {
        $own = implode('; ', array_map(fn ($k, $h) => "$k: " . implode(', ', $h), array_keys($r['own']), $r['own']));
        $this->stdout("$label: $own\n");
        $this->stdout(sprintf("  %d entries, %d pictures (%d files), list page: %s, needs %d base parts, %d files, %.1f MB%s\n",
            $r['entries'], $r['assets'], $r['assetFiles'], $r['listPage'] ?? '-', count($r['needs']), $r['files'], $r['bytes'] / 1048576,
            $r['skipped'] ? ', left out: ' . json_encode($r['skipped']) : ''));
    }
}
