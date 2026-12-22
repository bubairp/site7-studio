<?php

namespace site7\studio\console\controllers;

use craft\console\Controller;
use site7\studio\services\features\FeatureBuilder;
use site7\studio\services\features\FeatureCatalog;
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
 */
class FeaturesController extends Controller
{
    /** The new version; empty: the library's version when the package has no schema yet, else its next patch */
    public string $version = '';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'build' ? ['version'] : []);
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
