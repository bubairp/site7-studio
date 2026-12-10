<?php

namespace site7\studio\services\design;

use Craft;
use craft\events\ConfigEvent;
use site7\studio\models\Settings;
use site7\studio\services\library\LibraryDistribution;
use site7\studio\Site7Studio;
use yii\base\Event;
use yii\caching\TagDependency;

/**
 * The Appearance screen's model (docs/60 §4c): which designs this site has
 * or can get, which one is active, and switching between them.
 */
class DesignService
{
    /** Fired after the active design changed and caches were cleared; a host can clear its own caches. */
    public const EVENT_AFTER_ACTIVATE_DESIGN = 'afterActivateDesign';

    /** What the last activate() did to Theme Settings (ThemeDefaults::apply()), null when nothing or no Theme Settings */
    public ?array $themeDefaults = null;

    /**
     * Every design: the default first, then installed ones, then ones the
     * Library offers.
     *
     * @return array<int, array{handle: ?string, package: ?string, name: string, description: string, installed: bool, version: ?string, latest: ?string, active: bool, entitled: bool, pricingType: string, theme: ?array, themeMatches: bool, changedBases: string[], onDisk: bool, unreachable: string[], missing: string[]}>
     */
    public function designs(bool $withCatalog = true): array
    {
        $plugin = Site7Studio::getInstance();
        $active = DesignInstaller::activeHandle();
        $fullCatalog = $withCatalog ? (new LibraryDistribution())->catalog() : [];
        $catalog = array_filter($fullCatalog, fn($entry) => ($entry['type'] ?? '') === 'design');
        $theme = null;
        foreach ($plugin->packageManager->getAllPackages() as $record) {
            if ($record->type === 'theme' && in_array($record->status, ['installed', 'enabled'], true)) {
                $theme = ['handle' => $record->handle, 'version' => (string)$record->version];
            }
        }

        $designs = [[
            'handle' => null,
            'package' => null,
            'name' => 'Default',
            'description' => "The site's own templates and frontend.",
            'installed' => true,
            'version' => null,
            'latest' => null,
            'active' => $active === null,
            'entitled' => true,
            'pricingType' => 'free',
            'theme' => null,
            'themeMatches' => true,
            'changedBases' => [],
            'onDisk' => true,
            'unreachable' => [],
            'missing' => [],
        ]];
        $seen = [];
        foreach ($plugin->packageManager->getAllPackages() as $record) {
            if ($record->type !== 'design') {
                continue;
            }
            $dir = (string)$plugin->packageManager->getPackagePath($record->handle);
            $meta = json_decode((string)@file_get_contents("{$dir}/" . DesignBuilder::META_FILE), true) ?: [];
            $handle = DesignLoader::validHandle($meta['handle'] ?? null);
            if ($handle === null) {
                continue;
            }
            $entry = $catalog[$record->handle] ?? [];
            $installed = $record->status === 'installed';
            if (self::isWithdrawnLeftover($installed, DesignPaths::exists($handle), $fullCatalog !== [], $entry !== [])) {
                continue;
            }
            // Not installed: Install brings the catalog's latest version, so judge that
            // build, not an older copy left in the Library by an earlier install.
            $builtOn = $meta['theme'] ?? null;
            if (!$installed && isset($entry['metadata']['library']['theme'])) {
                $builtOn = $entry['metadata']['library']['theme'];
            }
            $designs[] = [
                'handle' => $handle,
                'package' => $record->handle,
                'name' => (string)($meta['name'] ?? $record->name),
                'description' => (string)($meta['description'] ?? ''),
                'installed' => $installed,
                'version' => (string)$record->version,
                'latest' => $entry['version'] ?? null,
                'active' => $active === $handle,
                'entitled' => (bool)($entry['entitled'] ?? true),
                'pricingType' => (string)($entry['pricingType'] ?? 'free'),
                'theme' => $builtOn,
                'themeMatches' => !isset($builtOn['handle'], $theme) || ($builtOn['handle'] === $theme['handle'] && ($builtOn['version'] ?? null) === $theme['version']),
                'changedBases' => $installed ? self::changedBases($meta['overrides'] ?? []) : [],
                'onDisk' => $onDisk = DesignPaths::exists($handle),
                'unreachable' => $onDisk ? DesignReachability::messages(
                    (string)($meta['name'] ?? $record->name),
                    DesignReachability::forSite($handle, (array)($meta['includedBy'] ?? []), (string)Craft::getAlias('@root'))
                ) : [],
                // Templates the design uses that this site lacks (a newer Theme's): activating would break pages.
                'missing' => $onDisk ? DesignReachability::missingMessages(
                    (string)($meta['name'] ?? $record->name),
                    DesignReachability::missingForSite($handle, (string)Craft::getAlias('@root'))
                ) : [],
            ];
            $seen[$record->handle] = true;
        }
        foreach ($catalog as $package => $entry) {
            if (isset($seen[$package])) {
                continue;
            }
            $library = $entry['metadata']['library'] ?? [];
            $designs[] = [
                'handle' => DesignLoader::validHandle($library['handle'] ?? null),
                'package' => (string)$package,
                'name' => (string)($entry['name'] ?? $package),
                'description' => (string)($entry['description'] ?? ''),
                'installed' => false,
                'version' => null,
                'latest' => $entry['version'] ?? null,
                'active' => false,
                'entitled' => (bool)($entry['entitled'] ?? true),
                'pricingType' => (string)($entry['pricingType'] ?? 'free'),
                'theme' => $library['theme'] ?? null,
                'themeMatches' => !isset($library['theme']['handle'], $theme) || $library['theme']['handle'] === $theme['handle'],
                'changedBases' => [],
                'onDisk' => false,
                'unreachable' => [],
                'missing' => [],
            ];
        }

        return $designs;
    }

    /**
     * Makes $handle (null: the default) the design every page renders, then
     * clears the template caches. Development site only; deployed with
     * project config.
     *
     * @throws \Exception
     */
    public function activate(?string $handle): void
    {
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new \Exception('Activate designs on your development site and deploy: admin changes are off here.');
        }
        if (in_array('activeDesign', Settings::overriddenKeys(), true)) {
            throw new \Exception('SITE7_DESIGN in .env sets the active design on this environment; remove it to switch here.');
        }
        if ($handle !== null) {
            $design = null;
            foreach ($this->designs() as $candidate) {
                if ($candidate['handle'] === $handle) {
                    $design = $candidate;
                }
            }
            // On disk: installed, or authored here (Site7 Engine builds designs from designs/<handle>).
            if (!$design || !$design['onDisk']) {
                throw new \Exception("The design '{$handle}' isn't installed on this site.");
            }
            // It builds on the base theme: refused when it names another parent or the base is missing
            if (($problem = DesignPaths::parentProblem($handle, DesignLoader::themeTemplatesPath())) !== null) {
                throw new \Exception($problem);
            }
            // A template it uses isn't on this site (a newer Theme's): its pages would fail.
            if ($design['missing']) {
                throw new \Exception($design['missing'][0]);
            }
            // After a downgrade, an active paid design keeps working, but one
            // switched away from can't come back without the plan (docs/60 §4).
            if (!$design['entitled'] && !$design['active']) {
                throw new \Exception("'{$design['name']}' isn't in your plan or purchases.");
            }
        }
        $plugin = Site7Studio::getInstance();
        // The design's colours and fonts into Theme Settings, before the switch is saved: the
        // project-config listener below then finds nothing left to do here (docs/60 §4e).
        $this->themeDefaults = (new ThemeDefaults())->apply(DesignInstaller::activeHandle(), $handle);
        Craft::$app->getPlugins()->savePluginSettings($plugin, Settings::mergeWithStored(['activeDesign' => $handle]));
        $plugin->getSettings()->activeDesign = $handle;
        $this->clearCaches();
    }

    /**
     * Template caches ({% cache %}, tagged "template") and element caches:
     * without this a switch shows a mix of both designs.
     */
    public function clearCaches(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), 'template');
        Craft::$app->getElements()->invalidateAllCaches();
        Event::trigger(self::class, self::EVENT_AFTER_ACTIVATE_DESIGN);
    }

    /**
     * Clears caches when a deploy (craft up) applies a changed activeDesign
     * from project config, not only when it's switched in this CP.
     * Theme Settings are content, which a deploy doesn't carry: the new
     * design's colours and fonts go in here too, after the config is applied
     * (a no-op on the site where activate() already did it). Not when
     * SITE7_DESIGN sets the design on this environment.
     */
    public static function registerProjectConfigListener(): void
    {
        Craft::$app->getProjectConfig()->onUpdate('plugins.site7-studio.settings', function(ConfigEvent $event) {
            $old = $event->oldValue['activeDesign'] ?? null;
            $new = $event->newValue['activeDesign'] ?? null;
            if ($old === $new) {
                return;
            }
            (new self())->clearCaches();
            if (in_array('activeDesign', Settings::overriddenKeys(), true)) {
                return;
            }
            Craft::$app->onAfterRequest(function() use ($old, $new) {
                try {
                    $plan = (new ThemeDefaults())->apply(DesignLoader::validHandle($old), DesignLoader::validHandle($new));
                    if ($plan && ($plan['set'] || $plan['clear'])) {
                        Craft::info(ThemeDefaults::summary($plan, DesignLoader::validHandle($new) ?? 'the default design'), __METHOD__);
                    }
                } catch (\Throwable $e) {
                    Craft::warning('Theme Settings were not updated for the new design: ' . $e->getMessage(), __METHOD__);
                }
            });
        });
    }

    /**
     * A design record left in the Library after Commerce24 stopped offering it: not
     * installed, not authored here (no designs/<handle>) and missing from a catalog that
     * did answer. It has nothing to install, so Appearance shows no card for it. With
     * no catalog (Commerce24 unreachable) nothing is hidden.
     */
    public static function isWithdrawnLeftover(bool $installed, bool $onDisk, bool $catalogAnswered, bool $inCatalog): bool
    {
        return !$installed && !$onDisk && $catalogAnswered && !$inCatalog;
    }

    /**
     * Base templates the design overrides that changed since it was built
     * (a Theme or block update the design's copy hides). The base is the
     * site's own templates/<path>, else the theme package's.
     *
     * @param array<string, string|null> $overrides
     * @param string[]|null $baseDirs default DesignLoader::baseTemplateDirs()
     * @return string[]
     */
    public static function changedBases(array $overrides, ?array $baseDirs = null): array
    {
        $baseDirs ??= DesignLoader::baseTemplateDirs((string)Craft::getAlias('@root'));
        $changed = [];
        foreach ($overrides as $path => $checksum) {
            if ($checksum === null) {
                continue;
            }
            $base = DesignLoader::firstFile($baseDirs, $path);
            if ($base === null || sha1_file($base) !== $checksum) {
                $changed[] = $path;
            }
        }

        return $changed;
    }
}
