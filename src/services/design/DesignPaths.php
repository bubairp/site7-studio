<?php

namespace site7\studio\services\design;

use Craft;

/**
 * Where a design's folder is (docs/60).
 *
 * Designs are moving from designs/<handle> to themes/<handle>, next to the
 * base theme in themes/site7 (Site7 Engine docs/25_THEMES_PLAN.md). Until
 * every site has moved, a design is read from themes/<handle> when its
 * design.json is there, otherwise from designs/<handle>, and a design that is
 * on neither path (an install) goes to NEW_DIR.
 *
 * The build stays in web/designs/<handle>, and packages keep their files in
 * files/designs/<handle>, so packages already published install unchanged.
 */
final class DesignPaths
{
    /** Folder of every theme: the base theme and the designs */
    public const THEMES_DIR = 'themes';

    /** Folder of the designs before the move */
    public const LEGACY_DIR = 'designs';

    /** Where an install writes a design that isn't on disk yet */
    public const NEW_DIR = self::LEGACY_DIR;

    /** themes/site7 is the base theme, never a design */
    public const BASE_HANDLE = 'site7';

    /** design.json key naming the theme a design builds on (only site7 today) */
    public const PARENT_KEY = 'parent';

    /** What to run when the base theme is missing */
    public const BASE_MISSING_FIX = 'run `git submodule update --init --recursive themes` on Site7 Engine, or `composer install` on a site.';

    /** Composer package of the base theme */
    public const BASE_PACKAGE = 'site7/theme';

    /** The project root, forward slashes, no trailing slash. */
    public static function root(?string $root = null): string
    {
        return rtrim(str_replace('\\', '/', $root ?? (string)Craft::getAlias('@root')), '/');
    }

    /**
     * The design's folder relative to the project root: themes/<handle> or
     * designs/<handle> where its design.json is, else NEW_DIR/<handle>.
     */
    public static function relativeDir(string $handle, ?string $root = null): string
    {
        $root = self::root($root);
        $dirs = $handle === self::BASE_HANDLE ? [self::LEGACY_DIR] : [self::THEMES_DIR, self::LEGACY_DIR];
        foreach ($dirs as $dir) {
            if (is_file("{$root}/{$dir}/{$handle}/" . DesignBuilder::META_FILE)) {
                return "{$dir}/{$handle}";
            }
        }

        return self::NEW_DIR . "/{$handle}";
    }

    /** The design's folder, absolute. */
    public static function dir(string $handle, ?string $root = null): string
    {
        return self::root($root) . '/' . self::relativeDir($handle, $root);
    }

    /** Whether the design is on disk here (its design.json, on either path). */
    public static function exists(string $handle, ?string $root = null): bool
    {
        return is_file(self::dir($handle, $root) . '/' . DesignBuilder::META_FILE);
    }

    /** The design's own templates folder (it may not exist). */
    public static function templatesDir(string $handle, ?string $root = null): string
    {
        return self::dir($handle, $root) . '/templates';
    }

    /**
     * Why design $handle can't be activated because of the theme it builds
     * on, or null. A design names it in design.json ("parent": "site7");
     * designs from before that name none and build on site7 too.
     *
     * @param string|null $baseTemplates the base theme's templates folder
     *   (DesignLoader::themeTemplatesPath()), null when it isn't installed
     */
    public static function parentProblem(string $handle, ?string $baseTemplates, ?string $root = null): ?string
    {
        $meta = json_decode((string)@file_get_contents(self::dir($handle, $root) . '/' . DesignBuilder::META_FILE), true);
        $parent = is_array($meta) ? ($meta[self::PARENT_KEY] ?? self::BASE_HANDLE) : self::BASE_HANDLE;
        if ($parent !== self::BASE_HANDLE) {
            $parent = is_string($parent) ? $parent : json_encode($parent);
            return "The design '{$handle}' builds on '{$parent}'; only the base theme " . self::BASE_HANDLE . ' can be a parent.';
        }
        if ($baseTemplates === null) {
            return "The design '{$handle}' builds on the base theme " . self::BASE_HANDLE . ", which isn't installed on this site: " . self::BASE_MISSING_FIX;
        }

        return null;
    }

    /** Whether the site's composer.json requires the base theme (a site without it has every template in templates/). */
    public static function siteRequiresBase(?string $root = null): bool
    {
        $composer = json_decode((string)@file_get_contents(self::root($root) . '/composer.json'), true);

        return is_array($composer) && isset($composer['require'][self::BASE_PACKAGE]);
    }

    /**
     * The Control Panel alert when the site requires the base theme but it
     * isn't there (its pages fail with "Template not found"), or null.
     */
    public static function baseMissingAlert(bool $required, ?string $baseTemplates): ?string
    {
        if (!$required || $baseTemplates !== null) {
            return null;
        }

        return 'Site7: the base theme (' . self::BASE_HANDLE . ', ' . self::BASE_PACKAGE . ") isn't installed, so pages that use its templates fail. To fix it, " . self::BASE_MISSING_FIX;
    }

    /**
     * The path of $targetPath inside the design's folder, whichever of the two
     * folders it names (baselines recorded before a move keep designs/…), or
     * null when it is in neither.
     */
    public static function relativeInside(string $targetPath, string $handle): ?string
    {
        foreach ([self::THEMES_DIR, self::LEGACY_DIR] as $dir) {
            $prefix = "{$dir}/{$handle}/";
            if (str_starts_with($targetPath, $prefix)) {
                return substr($targetPath, strlen($prefix));
            }
        }

        return null;
    }
}
