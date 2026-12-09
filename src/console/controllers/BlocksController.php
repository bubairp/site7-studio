<?php

namespace site7\studio\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\FileHelper;
use site7\studio\services\blocks\BlockFolder;
use site7\studio\services\blocks\BlockLooks;
use site7\studio\services\blocks\LookPreview;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Block looks (docs/62): named style presets per block, in packages/<handle>/looks.json.
 *
 *   php craft site7-studio/blocks/check                     # every looks.json against its block's schema.json
 *   php craft site7-studio/blocks/catalog [--out=<path>] [--images=<dir>]
 *                                                           # writes site7-blocks.json (default @storage/site7-studio/site7-blocks.json):
 *                                                           # every block package, with its looks; --images copies the
 *                                                           # screenshots to <dir>/<handle>/ for the intake
 *   php craft site7-studio/blocks/preview-urls              # the preview URL of every look, for screenshots
 *   php craft site7-studio/blocks/folders [handle]          # block folders (theme templates/_blocks/<block>/) and their
 *                                                           # packages in step: looks.json, preview/ -> package; fields.yaml -> folder
 *
 * blocks/check also fails when a block folder and its package differ.
 * Separate from library/catalog, which is the Commerce24 package catalogue.
 */
class BlocksController extends Controller
{
    /** Where blocks/catalog writes (default: DEFAULT_OUT) */
    public ?string $out = null;

    /** blocks/catalog: copy every block and look screenshot to <images>/<handle>/ (same relative paths) */
    public ?string $images = null;

    public const DEFAULT_OUT = '@storage/site7-studio/site7-blocks.json';

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'catalog') {
            $options[] = 'out';
            $options[] = 'images';
        }

        return $options;
    }

    /** Checks every looks.json; exits non-zero when any has errors. */
    public function actionCheck(): int
    {
        $looks = new BlockLooks();
        $handles = $looks->handles();
        $failed = 0;
        foreach ($handles as $handle) {
            $errors = $looks->check($handle);
            if ($errors) {
                $failed++;
                foreach ($errors as $error) {
                    $this->stderr("  {$error}\n", Console::FG_RED);
                }
                continue;
            }
            $count = count($looks->load($handle)['looks']['looks']);
            $this->stdout("  {$handle}: {$count} look(s) OK\n", Console::FG_GREEN);
        }

        $this->stdout(sprintf("%d block(s) with looks, %d with errors.\n", count($handles), $failed));

        $drift = 0;
        foreach ($this->blockFolders() as $handle => [$folder, $packageDir]) {
            $different = BlockFolder::differences($folder, $packageDir);
            if ($different) {
                $drift++;
                $this->stderr("  {$handle}: block folder and package differ: " . implode(', ', $different) . " (run blocks/folders {$handle})\n", Console::FG_RED);
            }
        }

        return $failed || $drift ? ExitCode::DATAERR : ExitCode::OK;
    }

    /** Brings block folders and their packages in step (all, or one package handle). */
    public function actionFolders(?string $handle = null): int
    {
        $folders = $this->blockFolders();
        if ($handle !== null) {
            if (!isset($folders[$handle])) {
                $this->stderr("No block folder for the package '{$handle}'.\n", Console::FG_RED);
                return ExitCode::DATAERR;
            }
            $folders = [$handle => $folders[$handle]];
        }
        foreach ($folders as $package => [$folder, $packageDir]) {
            $copied = BlockFolder::sync($folder, $packageDir);
            $this->stdout("  {$package}: " . ($copied ? implode(', ', $copied) : 'in step') . "\n", $copied ? Console::FG_YELLOW : Console::FG_GREEN);
        }
        $this->stdout(count($folders) . " block folder(s).\n");

        return ExitCode::OK;
    }

    /**
     * Packages whose block has a folder.
     *
     * @return array<string, array{0: string, 1: string}> package handle => [folder, package dir]
     */
    private function blockFolders(): array
    {
        $folders = [];
        foreach (glob((new BlockLooks())->packagesPath() . '/*/manifest.json') ?: [] as $manifest) {
            $packageDir = dirname($manifest);
            $block = BlockFolder::blockHandle($packageDir);
            $folder = $block !== null ? BlockFolder::dir($block) : null;
            if ($folder !== null) {
                $folders[basename($packageDir)] = [$folder, $packageDir];
            }
        }
        ksort($folders, SORT_STRING);

        return $folders;
    }

    /** Writes the catalogue the intake reads; exits non-zero when a looks.json has errors (that block is listed without looks). */
    public function actionCatalog(): int
    {
        $errors = [];
        $catalog = (new BlockLooks())->catalog($errors);
        $path = (string)Craft::getAlias($this->out ?? self::DEFAULT_OUT);
        FileHelper::createDirectory(dirname($path));
        file_put_contents($path, json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        foreach ($errors as $error) {
            $this->stderr("  looks left out: {$error}\n", Console::FG_RED);
        }
        $looks = array_sum(array_map(fn(array $block) => count($block['looks']), $catalog['blocks']));
        $this->stdout(sprintf("Wrote %s: %d block(s), %d look(s).\n", $path, count($catalog['blocks']), $looks));
        if ($this->images !== null) {
            $dir = (string)Craft::getAlias($this->images);
            $copied = $this->copyImages($catalog, $dir);
            $this->stdout("Copied {$copied} screenshot(s) to {$dir}.\n");
        }

        return $errors ? ExitCode::DATAERR : ExitCode::OK;
    }

    /** Copies each catalogue screenshot to <dir>/<handle>/<its path in the package>; returns how many. */
    private function copyImages(array $catalog, string $dir): int
    {
        $root = (new BlockLooks())->packagesPath();
        $copied = 0;
        foreach ($catalog['blocks'] as $block) {
            foreach (array_filter([$block['preview'], ...array_column($block['looks'], 'preview')]) as $relative) {
                $target = "{$dir}/{$block['handle']}/{$relative}";
                FileHelper::createDirectory(dirname($target));
                copy("{$root}/{$block['handle']}/{$relative}", $target);
                $copied++;
            }
        }

        return $copied;
    }

    /** Prints the preview URL of every look of every valid block. */
    public function actionPreviewUrls(): int
    {
        $looks = new BlockLooks();
        foreach ($looks->handles() as $handle) {
            if ($looks->check($handle)) {
                $this->stderr("  {$handle}: has errors, run blocks/check\n", Console::FG_RED);
                continue;
            }
            foreach ($looks->load($handle)['looks']['looks'] as $look) {
                $this->stdout(sprintf("%-18s %-20s %s\n", $handle, $look['key'], LookPreview::url($handle, $look['key'])));
            }
        }
        $this->stdout("Dev Mode and an admin login are needed; screenshots go in packages/<handle>/" . BlockLooks::PREVIEW_DIR . "/<key>.png\n");

        return ExitCode::OK;
    }
}
