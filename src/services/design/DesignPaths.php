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
