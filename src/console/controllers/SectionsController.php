<?php

namespace site7\studio\console\controllers;

use Craft;
use craft\console\Controller;
use craft\elements\Entry;
use craft\helpers\StringHelper;
use site7\studio\services\sections\PackageInstaller;
use site7\studio\services\sections\PackageWriter;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Library sections, cards and Entry templates (Site7 Engine docs/28 §4): export them as packages, install packages.
 *
 *   php craft site7-studio/sections/export <entryId> <handle> [--out=…]
 *   php craft site7-studio/sections/export-page <pageId> [--out=…]   every section (Container) on a page
 *   php craft site7-studio/sections/install <packageFolder>
 */
class SectionsController extends Controller
{
    /** Where packages are written (a folder of package folders). */
    public string $out = '@storage/library-packages';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), str_starts_with($actionID, 'export') ? ['out'] : []);
    }

    /** Exports a Saved Section, a Custom Card, an Entry template or one Container as a package. */
    public function actionExport(int $entryId, string $handle): int
    {
        $entry = Entry::find()->id($entryId)->status(null)->drafts(null)->one();
        if (!$entry) {
            $this->stderr("No entry $entryId.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $manifest = (new PackageWriter())->write($entry, Craft::getAlias($this->out), $handle);
        $this->report($manifest);

        return ExitCode::OK;
    }

    /** Exports every Container on a page, each as its own package named after its section name (or heading). */
    public function actionExportPage(int $pageId): int
    {
        $page = Entry::find()->id($pageId)->status(null)->one();
        if (!$page) {
            $this->stderr("No page $pageId.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $field = null;
        foreach ($page->getFieldLayout()?->getCustomFields() ?? [] as $f) {
            if ($f instanceof \craft\fields\Matrix && in_array('builderContainer', array_map(fn ($t) => $t->handle, $f->getEntryTypes()), true)) {
                $field = $f;
                break;
            }
        }
        if (!$field) {
            $this->stderr("Page $pageId has no builder field.\n", Console::FG_RED);

            return ExitCode::DATAERR;
        }
        $used = [];
        foreach ($page->getFieldValue($field->handle)->status(null)->all() as $block) {
            if ($block->getType()->handle !== 'builderContainer') {
                continue;
            }
            $name = trim((string) ($block->getFieldValue('sectionName') ?? '')) ?: $this->firstHeading($block) ?: 'section-' . $block->id;
            $handle = trim(StringHelper::toKebabCase(StringHelper::toAscii($name)), '-') ?: 'section-' . $block->id;
            $base = $handle;
            for ($i = 2; isset($used[$handle]); $i++) {
                $handle = "$base-$i";
            }
            $used[$handle] = true;
            try {
                $this->report((new PackageWriter())->write($block, Craft::getAlias($this->out), $handle, ['title' => $name]));
            } catch (\Throwable $e) {
                $this->stderr("$handle: " . $e->getMessage() . "\n", Console::FG_RED);
            }
        }

        return ExitCode::OK;
    }

    /** Installs a package folder as a new Saved Section, Custom Card or Entry template (switched off). */
    public function actionInstall(string $folder): int
    {
        try {
            $result = (new PackageInstaller())->install(Craft::getAlias($folder));
        } catch (\Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("Installed: #{$result['entry']->id} {$result['entry']->title}\n", Console::FG_GREEN);
        foreach ($result['todo'] as $line) {
            $this->stdout("  to do: $line\n");
        }

        return ExitCode::OK;
    }

    private function report(array $m): void
    {
        $this->stdout(sprintf("%s  (%s) %d elements, %d pictures%s\n", $m['handle'], $m['title'],
            count($m['elements']), count($m['images']), $m['requires'] ? ', needs ' . implode(', ', $m['requires']) : ''));
    }

    /** The first heading in a Container, for its name. */
    private function firstHeading(Entry $entry, int $depth = 0): string
    {
        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $f) {
            if ($f->handle === 'heading') {
                $h = trim(strip_tags((string) $entry->getFieldValue('heading')));
                if ($h !== '') {
                    return $h;
                }
            }
        }
        if ($depth > 4) {
            return '';
        }
        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $f) {
            if ($f instanceof \craft\fields\Matrix) {
                foreach ($entry->getFieldValue($f->handle)->status(null)->all() as $child) {
                    if (($h = $this->firstHeading($child, $depth + 1)) !== '') {
                        return $h;
                    }
                }
            }
        }

        return '';
    }
}
