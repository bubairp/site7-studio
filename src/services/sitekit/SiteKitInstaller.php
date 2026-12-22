<?php

namespace site7\studio\services\sitekit;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\helpers\FileHelper;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Shared install steps for ThemeInstaller / ThemeUpdater: copy code and
 * config files, back up, install exact composer packages, run migrations,
 * build the frontend.
 *
 * Steps after `composer install` run as subprocesses: this process still
 * has the old autoloader and plugin list loaded.
 */
class SiteKitInstaller extends Component
{
    private const TIMEOUT_SECONDS = 1200;

    /**
     * Copies a kit's code directories and config files (never config/project)
     * into the project. templates/ is replaced, the rest merged.
     */
    protected function copyCode(string $kit, string $root, callable $log, array $configFiles): void
    {
        foreach (SiteKitFiles::CODE_DIRECTORIES as $directory) {
            if (is_dir("{$kit}/{$directory}")) {
                if (is_dir("{$root}/{$directory}") && $directory === 'templates') {
                    FileHelper::removeDirectory("{$root}/{$directory}");
                }
                FileHelper::copyDirectory("{$kit}/{$directory}", "{$root}/{$directory}");
                $log("Copied {$directory}/");
            }
        }
        foreach (is_dir("{$kit}/config") ? scandir("{$kit}/config") : [] as $entry) {
            if ($entry[0] === '.' || $entry === 'project') {
                continue;
            }
            is_dir("{$kit}/config/{$entry}")
                ? FileHelper::copyDirectory("{$kit}/config/{$entry}", "{$root}/config/{$entry}")
                : copy("{$kit}/config/{$entry}", "{$root}/config/{$entry}");
        }
        $log('Copied config files: ' . implode(', ', $configFiles));
    }

    /**
     * The kit's composer.json/composer.lock, `composer install`, then
     * `craft migrate/all` - both as subprocesses.
     */
    protected function installPackages(string $kit, string $root, array &$result, callable $log): bool
    {
        $php = App::phpExecutable() ?? 'php';
        copy("{$kit}/composer.json", "{$root}/composer.json");
        copy("{$kit}/composer.lock", "{$root}/composer.lock");
        $composerPhar = Craft::$app->getRuntimePath() . '/composer.phar';
        copy(Craft::getAlias('@lib/composer.phar'), $composerPhar);

        return $this->run([$php, $composerPhar, 'install', '--no-interaction', '--no-scripts', '--working-dir=' . $root], $root, 'composer install', $result, $log)
            && $this->run([$php, "{$root}/craft", 'migrate/all', '--interactive=0'], $root, 'craft migrate/all', $result, $log);
    }

    protected function buildFrontend(string $root, array &$result, callable $log): void
    {
        $npm = (new ExecutableFinder())->find('npm');
        $frontend = "{$root}/frontend";
        if ($npm && is_file("{$frontend}/package.json")) {
            $this->run([$npm, is_file("{$frontend}/package-lock.json") ? 'ci' : 'install', '--no-audit', '--no-fund'], $frontend, 'npm install', $result, $log)
                && !empty(json_decode((string)file_get_contents("{$frontend}/package.json"), true)['scripts']['build'])
                && $this->run([$npm, 'run', 'build'], $frontend, 'npm run build', $result, $log);
        }
    }

    protected function backup(string $root): string
    {
        $dir = Craft::getAlias('@storage') . '/site7-studio/site-kit-backups/' . date('Ymd-His');
        FileHelper::createDirectory($dir);
        foreach (['composer.json', 'composer.lock'] as $file) {
            if (is_file("{$root}/{$file}")) {
                copy("{$root}/{$file}", "{$dir}/{$file}");
            }
        }
        foreach (['config', 'templates'] as $directory) {
            if (is_dir("{$root}/{$directory}")) {
                FileHelper::copyDirectory("{$root}/{$directory}", "{$dir}/{$directory}");
            }
        }

        return $dir;
    }

    /**
     * Plugin handles composer installed, read from Craft's plugin manifest
     * on disk (this process's plugin list predates composer install).
     *
     * @return string[]
     */
    protected function availablePluginHandles(string $root): array
    {
        $file = "{$root}/vendor/craftcms/plugins.php";
        $plugins = is_file($file) ? (static fn() => require $file)() : [];

        return array_values(array_filter(array_map(fn($info) => $info['handle'] ?? null, is_array($plugins) ? $plugins : [])));
    }

    protected function run(array $command, string $cwd, string $label, array &$result, callable $log): bool
    {
        $process = new Process($command, $cwd);
        $process->setTimeout(self::TIMEOUT_SECONDS);
        $process->run();

        if (!$process->isSuccessful()) {
            $output = trim($process->getErrorOutput() ?: $process->getOutput());
            $result['errors'][] = "{$label} failed: " . substr($output, -1500);
            $log("FAILED {$label}");
            return false;
        }

        $log("Done: {$label}");
        return true;
    }

    protected function root(): string
    {
        return rtrim(Craft::getAlias('@root'), '/');
    }
}
