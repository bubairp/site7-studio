<?php

namespace site7\studio\services\theme;

use Craft;
use craft\base\Component;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use site7\studio\services\sitekit\ComposerFiles;
use site7\studio\services\sitekit\SiteKitContent;
use site7\studio\services\sitekit\SiteKitFiles;
use site7\studio\Site7Studio;

/**
 * Builds a Theme package from this site (docs/49_THEME_PACKAGE.md): the
 * site's structure, code, frontend and settings content - everything a
 * fresh install needs, the page builder's Container and elements included -
 * as a Library package in packages/<handle>/:
 *
 *   manifest.json   type "theme"
 *   theme.json      Craft version, plugins, settings sections, env keys, path repositories
 *   schema.json     structure (ThemeSchemaService), page-builder field with its elements
 *   plugins.json    plugin project config (settings) and CP element sources
 *   retired.json    parts the Theme dropped (RetiredParts), from the base theme
 *   files/          composer.json/lock, templates, modules, frontend, web/assets,
 *                   config files
 *   content/        entries of the settings singles (Singles without URLs:
 *                   header, footer, general...) with their nested entries and assets
 *
 * With base sections (docs/49 §2c) every other section is optional: it
 * stays in schema.json and content/, but installs only when a page or
 * pack needs it (ThemeInstaller::addSections()).
 *
 * Site features (docs/65 §7: Blog, People, Shop…) are left out: their own
 * sections, entry types and fields and their content come from Library →
 * Features (ThemeFeatures).
 */
class ThemeBuilder extends Component
{
    public const META_FILE = 'theme.json';
    public const PLUGINS_FILE = 'plugins.json';

    /** Plugin data that is site configuration rather than page content. */
    public const SETTINGS_PLUGIN_TABLES = ['wheelform_forms', 'wheelform_form_fields'];

    /**
     * Plugin data a new site gets once, at install, and a Theme update leaves alone: the menus (their names and
     * handles, which the header and footer name; not their items, which point at this site's pages).
     */
    public const INSTALL_PLUGIN_TABLES = ['simplerpmenu'];

    /**
     * @param string[]|null $baseSections handles of the sections every site
     *   gets; null keeps the package's earlier list (none: every section)
     * @return array{path: string, meta: array}
     * @throws \Exception
     */
    public function build(string $name, ?string $version = null, ?array $baseSections = null): array
    {
        $root = rtrim(Craft::getAlias('@root'), '/');
        $handle = StringHelper::toKebabCase($name);
        $plugin = Site7Studio::getInstance();
        $pageBuilderUid = $plugin->getSettings()->matrixFieldUid;
        if (!$pageBuilderUid) {
            throw new \Exception('Choose the page-builder field first (Site7 Studio > Settings > General).');
        }

        // Built next to the package and swapped in at the end: a failed
        // rebuild leaves the package - with its version and price - as it was.
        $final = Craft::getAlias('@packages') . "/{$handle}";
        $pricingType = self::existingPricingType($final);
        $version ??= self::existingVersion($final);
        $name = self::existingName($final) ?? $name;
        $projectConfig = Craft::$app->getProjectConfig();
        // Site features (docs/65 §7) never travel with the Theme: they come from Library → Features.
        $features = ThemeFeatures::onThisSite();
        $featureSectionUids = [];
        foreach ($projectConfig->get('sections') ?? [] as $uid => $section) {
            foreach ($features as $feature) {
                if (in_array($section['handle'], $feature['sections'], true)) {
                    $featureSectionUids[$uid] = $section['handle'];
                }
            }
        }
        // Without features, a rebuild keeps the earlier base list; with them, every other section is base unless
        // a list is given (the earlier list predates the features and names their sections)
        if (!$features) {
            $baseSections ??= (json_decode((string)@file_get_contents("{$final}/" . self::META_FILE), true) ?: [])['baseSections'] ?? null;
        }
        $optionalSections = [];
        if ($baseSections) {
            $handles = array_column($projectConfig->get('sections') ?? [], 'handle');
            if ($unknown = array_diff($baseSections, $handles)) {
                throw new \Exception('These base sections are not on this site: ' . implode(', ', $unknown));
            }
            if ($inFeatures = array_intersect($baseSections, $featureSectionUids)) {
                throw new \Exception('These are site features’ sections, which come from Library → Features: ' . implode(', ', $inFeatures));
            }
            foreach ($projectConfig->get('sections') ?? [] as $uid => $section) {
                if (!in_array($section['handle'], $baseSections, true) && !isset($featureSectionUids[$uid])) {
                    $optionalSections[$uid] = $section['handle'];
                }
            }
        }
        $dir = self::startStaging($final);
        FileHelper::createDirectory("{$dir}/files");

        // Structure.
        $schema = (new ThemeSchemaService())->capture($pageBuilderUid);
        $withoutFeatures = ThemeFeatures::withoutFeatureItems($schema, array_column($features, 'sections'));
        $schema = $withoutFeatures['schema'];
        file_put_contents("{$dir}/" . ThemeSchemaService::FILE, $this->json($schema));

        // Plugins: every installed plugin except Site7 Studio itself, with its project config.
        $pluginConfigs = [];
        foreach (Craft::$app->getPlugins()->getAllPluginInfo() as $pluginHandle => $info) {
            if (!empty($info['isInstalled']) && $pluginHandle !== 'site7-studio') {
                $pluginConfigs[$pluginHandle] = $projectConfig->get("plugins.{$pluginHandle}");
            }
        }
        file_put_contents("{$dir}/" . self::PLUGINS_FILE, $this->json([
            'plugins' => $pluginConfigs,
            'elementSources' => $projectConfig->get('elementSources'),
        ]));

        // Code: every template, the Container's and the elements' included.
        foreach (SiteKitFiles::CODE_DIRECTORIES as $directory) {
            if (is_dir("{$root}/{$directory}")) {
                FileHelper::copyDirectory("{$root}/{$directory}", "{$dir}/files/{$directory}", [
                    'filter' => fn(string $path) => in_array(basename($path), SiteKitFiles::EXCLUDED_DIRECTORY_NAMES, true) ? false : null,
                ]);
            }
        }
        // The built frontend (Vite's output folder), so a site works without
        // running npm - on shared hosting, or offline (docs/49 §2b).
        $builtFrontend = self::builtFrontendPath($root);
        if ($builtFrontend !== null) {
            FileHelper::copyDirectory("{$root}/{$builtFrontend}", "{$dir}/files/{$builtFrontend}");
        }
        // Config files, except site7-studio.php: it holds this install's own
        // Commerce24 connection and trusted signing keys.
        $configFiles = [];
        FileHelper::createDirectory("{$dir}/files/config");
        foreach (scandir("{$root}/config") ?: [] as $entry) {
            if ($entry[0] === '.' || !SiteKitFiles::isTravellingConfigFile($entry) || $entry === 'site7-studio.php') {
                continue;
            }
            if (is_dir("{$root}/config/{$entry}")) {
                FileHelper::copyDirectory("{$root}/config/{$entry}", "{$dir}/files/config/{$entry}");
            } else {
                copy("{$root}/config/{$entry}", "{$dir}/files/config/{$entry}");
            }
            $configFiles[] = $entry;
        }
        // Composer files without Site7 Studio: a site keeps its own, however
        // it was installed (ThemeInstaller::withThisSitesPlugin()). The other
        // local plugin folders travel with the Theme, installed as copies
        // (docs/49 §2d).
        [$composerJson, $composerLock] = ComposerFiles::withoutPackage(
            json_decode((string)file_get_contents("{$root}/composer.json"), true),
            json_decode((string)file_get_contents("{$root}/composer.lock"), true),
            ComposerFiles::SITE7_PACKAGE
        );
        $bundledPaths = [];
        foreach (SiteKitFiles::pathRepositories($composerJson) as $path) {
            if (is_dir("{$root}/{$path}")) {
                FileHelper::copyDirectory("{$root}/{$path}", "{$dir}/files/{$path}", [
                    'filter' => fn(string $file) => in_array(basename($file), [...SiteKitFiles::EXCLUDED_DIRECTORY_NAMES, 'vendor'], true) ? false : null,
                ]);
                $bundledPaths[] = $path;
            }
        }
        [$composerJson, $composerLock] = ComposerFiles::copyPathRepositories($composerJson, $composerLock, $bundledPaths);
        file_put_contents("{$dir}/files/composer.json", ComposerFiles::encode($composerJson));
        file_put_contents("{$dir}/files/composer.lock", ComposerFiles::encode($composerLock));

        // Settings and data content: sections without URLs (header, footer,
        // pricing plans, colour options...), except sections visitors post
        // into (reviews).
        $visitorSections = self::visitorSectionUids($projectConfig->get('plugins.guest-entries.settings') ?? []);
        $settingsSections = [];
        foreach ($projectConfig->get('sections') ?? [] as $uid => $section) {
            $hasUrls = false;
            foreach ($section['siteSettings'] ?? [] as $siteSettings) {
                $hasUrls = $hasUrls || !empty($siteSettings['hasUrls']);
            }
            if (!$hasUrls && !isset($visitorSections[$uid]) && !isset($featureSectionUids[$uid])) {
                $settingsSections[$uid] = $section['handle'];
            }
        }
        // Forms are site settings; menus point at pages, so they stay out.
        $siteKitContent = new SiteKitContent();
        $content = $siteKitContent->exportToDir($dir, array_keys($settingsSections), [...self::SETTINGS_PLUGIN_TABLES, ...self::INSTALL_PLUGIN_TABLES]);
        // content/ keeps every section's settings content, so a Theme update
        // compares like with like; a fresh install imports the base part
        // (baseContentIds) and each optional section's part when it's added.
        $baseContentIds = null;
        $sectionContent = [];
        if ($optionalSections) {
            $baseContentIds = $siteKitContent->elementIds(array_keys(array_diff_key($settingsSections, $optionalSections)));
            foreach (array_intersect_key($settingsSections, $optionalSections) as $uid => $sectionHandle) {
                if ($ids = array_values(array_diff($siteKitContent->elementIds([$uid]), $baseContentIds))) {
                    $sectionContent[$sectionHandle] = $ids;
                }
            }
        }

        // Retired Theme parts (RetiredParts): the base theme's list, for sites updated from an older Theme
        $retired = RetiredParts::parts(json_decode((string)@file_get_contents("{$root}/" . RetiredParts::SOURCE), true) ?: []);
        $kept = array_column($schema['items'], 'path');
        if ($stillHere = array_intersect(array_column($retired, 'path'), $kept)) {
            throw new \Exception('retired.json lists parts the Theme still has: ' . implode(', ', $stillHere));
        }
        if ($retired) {
            copy("{$root}/" . RetiredParts::SOURCE, "{$dir}/" . RetiredParts::FILE);
        }

        $meta = [
            'craftVersion' => Craft::$app->getVersion(),
            'retiredParts' => count($retired),
            'plugins' => array_keys($pluginConfigs),
            'pageBuilderField' => Craft::$app->getFields()->getFieldByUid($pageBuilderUid)?->handle,
            'pageBuilderBlocks' => count($schema['pageBuilderEntryTypes']),
            'structure' => array_count_values(array_map(fn($item) => substr($item['path'], 0, strrpos($item['path'], '.')), $schema['items'])),
            'settingsSections' => array_values($settingsSections),
            'content' => $content,
            'baseSections' => $baseSections ? array_values($baseSections) : null,
            // Site features left out (docs/65 §7): handle => version built against, and their sections by UID
            'features' => $features ? array_map(fn ($f) => $f['version'], $features) : new \stdClass(),
            'featureSectionUids' => $featureSectionUids ?: new \stdClass(),
            'featureItemsLeftOut' => count($withoutFeatures['dropped']),
            'optionalSections' => array_values($optionalSections),
            'baseContentIds' => $baseContentIds,
            'sectionContent' => $sectionContent ?: new \stdClass(),
            'configFiles' => $configFiles,
            'builtFrontend' => $builtFrontend,
            'pathRepositories' => SiteKitFiles::pathRepositories($composerJson),
            'bundledPaths' => $bundledPaths,
            'envKeys' => is_file("{$root}/.env") ? SiteKitFiles::envKeys((string)file_get_contents("{$root}/.env")) : [],
        ];
        file_put_contents("{$dir}/" . self::META_FILE, $this->json($meta));

        file_put_contents("{$dir}/manifest.json", $this->json([
            'schemaVersion' => '1',
            'handle' => $handle,
            'name' => $name,
            'type' => 'theme',
            'version' => $version,
            'author' => Craft::$app->getUser()->getIdentity()?->friendlyName ?? 'Site7',
            'description' => "Structure, templates, frontend and settings of {$name}: " . count($schema['items']) . ' structure items, ' . count($pluginConfigs) . ' plugins. Pages are built with its elements.',
            'pricingType' => $pricingType,
        ] + self::studioRequirement()));
        file_put_contents("{$dir}/README.md", "# {$name}\n\nTheme package built with `site7-studio/theme/build`. See docs/49_THEME_PACKAGE.md.\n");
        $dir = self::commitStaging($dir, $final);

        $plugin->packageManager->discoverPackages();
        $record = $plugin->packageManager->getPackageByHandle($handle);
        if ($record) {
            $record->creatorId = Craft::$app->getUser()->getId()
                ?? \craft\elements\User::find()->admin(true)->status(null)->ids()[0] ?? null;
            $record->save(false);
        }

        return ['path' => $dir, 'meta' => $meta];
    }

    /**
     * The pricingType of the package already at $dir, so a rebuild keeps a
     * price set on it (site7-studio/library/pricing); "free" for a new one.
     */
    /**
     * minimumSite7Version for a Theme (or a kit on it) built here: on a site
     * with the site7/theme package the Theme bundles it and ships no core
     * templates, so a site needs a Site7 Studio that serves the package
     * (docs/52 §5, docs/60 §3). Otherwise none.
     *
     * @return array{minimumSite7Version?: string}
     */
    public static function studioRequirement(): array
    {
        return \site7\studio\services\design\DesignLoader::themePackagePath() !== null
            ? ['minimumSite7Version' => \site7\studio\services\support\StudioVersion::THEME_PACKAGE]
            : [];
    }

    public static function existingPricingType(string $dir): string
    {
        $manifest = json_decode((string)@file_get_contents("{$dir}/manifest.json"), true);

        return is_string($manifest['pricingType'] ?? null) && $manifest['pricingType'] !== '' ? $manifest['pricingType'] : 'free';
    }

    /**
     * The name of the package already at $dir, so a rebuild keeps a name
     * set on it (site7-studio/library/rename) - the build argument only
     * decides the handle; null for a new one.
     */
    public static function existingName(string $dir): ?string
    {
        $manifest = json_decode((string)@file_get_contents("{$dir}/manifest.json"), true);

        return is_string($manifest['name'] ?? null) && $manifest['name'] !== '' ? $manifest['name'] : null;
    }

    /**
     * An empty staging directory next to $final ("<handle>.building"):
     * builders write there and commitStaging() swaps it in, so a failed
     * build never removes the package it was rebuilding.
     */
    public static function startStaging(string $final): string
    {
        $staging = "{$final}.building";
        if (is_dir($staging)) {
            FileHelper::removeDirectory($staging);
        }
        FileHelper::createDirectory($staging);

        return $staging;
    }

    /** Replaces $final with the finished $staging directory; returns $final. */
    public static function commitStaging(string $staging, string $final): string
    {
        if (is_dir($final)) {
            FileHelper::removeDirectory($final);
        }
        rename($staging, $final);

        return $final;
    }

    /**
     * The version of the package already at $dir, so a rebuild keeps it -
     * library/publish raises it when the content changed (docs/53).
     */
    public static function existingVersion(string $dir): string
    {
        $manifest = json_decode((string)@file_get_contents("{$dir}/manifest.json"), true);

        return is_string($manifest['version'] ?? null) && $manifest['version'] !== '' ? $manifest['version'] : '1.0.0';
    }

    /**
     * Sections Guest Entries lets visitors post into.
     *
     * @return array<string, true> section UID => true
     */
    public static function visitorSectionUids(array $guestEntriesSettings): array
    {
        $sections = \craft\helpers\ProjectConfig::unpackAssociativeArrays(['x' => $guestEntriesSettings['sections'] ?? []])['x'];
        $uids = [];
        foreach ((array)$sections as $key => $settings) {
            if (is_array($settings) && !empty($settings['allowGuestSubmissions'])) {
                $uids[(string)($settings['sectionUid'] ?? $key)] = true;
            }
        }

        return $uids;
    }

    private function json(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The built frontend folder, relative to the site root, from the Vite
     * plugin's manifestPath (…/.vite/manifest.json in Vite 5, …/manifest.json
     * before); null when there's no Vite config or no build.
     */
    public static function builtFrontendPath(string $root): ?string
    {
        $manifestPath = Craft::$app->getConfig()->getConfigFromFile('vite')['manifestPath'] ?? null;
        if (!is_string($manifestPath) || $manifestPath === '') {
            return null;
        }
        $manifest = str_replace('\\', '/', Craft::getAlias($manifestPath));
        $dir = dirname($manifest);
        if (basename($dir) === '.vite') {
            $dir = dirname($dir);
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (!is_file($manifest) || !str_starts_with($dir, "{$root}/")) {
            return null;
        }

        return substr($dir, strlen($root) + 1);
    }
}
