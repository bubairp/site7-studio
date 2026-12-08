<?php

namespace site7\studio\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\FileHelper;
use site7\studio\services\blocks\BlockLooks;
use site7\studio\services\blocks\LookPreview;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Block looks (docs/62): named style presets per block, in packages/<handle>/looks.json.
 *
 *   php craft site7-studio/blocks/check                     # every looks.json against its block's schema.json
 *   php craft site7-studio/blocks/catalog [--out=<path>]    # writes site7-blocks.json (default @storage/site7-studio/site7-blocks.json)
 *   php craft site7-studio/blocks/preview-urls              # the preview URL of every look, for screenshots
 *
 * Separate from library/catalog, which is the Commerce24 package catalogue.
 */
class BlocksController extends Controller
{
    /** Where blocks/catalog writes (default: DEFAULT_OUT) */
    public ?string $out = null;

    public const DEFAULT_OUT = '@storage/site7-studio/site7-blocks.json';

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'catalog') {
            $options[] = 'out';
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

        return $failed ? ExitCode::DATAERR : ExitCode::OK;
    }

    /** Writes the catalogue the intake reads; exits non-zero when a looks.json has errors (it's left out). */
    public function actionCatalog(): int
    {
        $errors = [];
        $catalog = (new BlockLooks())->catalog($errors);
        $path = (string)Craft::getAlias($this->out ?? self::DEFAULT_OUT);
        FileHelper::createDirectory(dirname($path));
        file_put_contents($path, json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        foreach ($errors as $error) {
            $this->stderr("  left out: {$error}\n", Console::FG_RED);
        }
        $looks = array_sum(array_map(fn(array $block) => count($block['looks']), $catalog['blocks']));
        $this->stdout(sprintf("Wrote %s: %d block(s), %d look(s).\n", $path, count($catalog['blocks']), $looks));

        return $errors ? ExitCode::DATAERR : ExitCode::OK;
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
