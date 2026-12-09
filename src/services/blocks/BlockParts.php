<?php

namespace site7\studio\services\blocks;

use site7\studio\services\design\DesignLoader;

/**
 * Block parts (engine docs/25 step 4): a block template such as
 * _blocks/ctaBanner.twig keeps the pieces a theme may change in
 * _blocks/ctaBanner/parts/<part>.twig and pulls them in with a bare
 * `{% include '_blocks/ctaBanner/parts/content' %}`. On a page Twig finds the
 * active theme's part first, then the base theme's, so a theme overrides one
 * part instead of copying the whole block.
 *
 * A Studio package keeps one template.twig, rendered on its own (Library
 * preview, a site without the theme), so it gets the block with its parts
 * written in: flatten(). Only bare includes of the block's own parts are
 * written in; an include with `with` or `only`, or of anything else, is left
 * as it is. A template without parts comes back unchanged, so its checksum is
 * the file's.
 */
final class BlockParts
{
    /** A bare include of a block part: quote, then _blocks/<block>/parts/<part>. */
    private const INCLUDE = '/\{%(-?)\s*include\s+([\'"])(_blocks\/[A-Za-z0-9_]+\/parts\/[A-Za-z0-9_\-]+)(?:\.twig)?\2\s*(-?)%\}/';

    /** Parts inside parts are written in up to this depth. */
    private const MAX_DEPTH = 5;

    /**
     * $file's content with its parts written in.
     *
     * @param string[]|null $dirs template folders to find parts in, first match
     *   wins; default: the folder $file is in (its templates/), then the base theme's
     * @throws \RuntimeException when a part it includes is in none of $dirs
     */
    public static function flatten(string $file, ?array $dirs = null): string
    {
        $content = (string)file_get_contents($file);
        if (!preg_match(self::INCLUDE, $content)) {
            return $content;
        }

        return self::expand($content, $dirs ?? self::dirsFor($file), 0);
    }

    /** sha256 of flatten(), the same hash PackageArchiveHelper::computeFileChecksum() gives a file; null without the file. */
    public static function checksum(string $file, ?array $dirs = null): ?string
    {
        return is_file($file) ? hash('sha256', self::flatten($file, $dirs)) : null;
    }

    /**
     * The parts $content includes directly, e.g. ["_blocks/ctaBanner/parts/content"].
     *
     * @return string[]
     */
    public static function includes(string $content): array
    {
        preg_match_all(self::INCLUDE, $content, $matches);

        return array_values(array_unique($matches[3]));
    }

    /**
     * Where a block template's parts are looked for: its own templates/
     * (the file is <templates>/_blocks/<handle>.twig), then the base theme's.
     *
     * @return string[]
     */
    public static function dirsFor(string $file): array
    {
        $own = dirname(str_replace('\\', '/', $file), 2);

        return array_values(array_unique(array_filter([$own, DesignLoader::themeTemplatesPath()])));
    }

    private static function expand(string $content, array $dirs, int $depth): string
    {
        return (string)preg_replace_callback(self::INCLUDE, function(array $match) use ($dirs, $depth): string {
            if ($depth >= self::MAX_DEPTH) {
                throw new \RuntimeException("Block parts nest deeper than " . self::MAX_DEPTH . " at {$match[3]}.");
            }
            $part = DesignLoader::firstFile($dirs, $match[3] . '.twig');
            if ($part === null) {
                throw new \RuntimeException("The block part {$match[3]}.twig isn't in " . implode(', ', $dirs) . '.');
            }

            return rtrim(self::expand((string)file_get_contents($part), $dirs, $depth + 1), "\n");
        }, $content);
    }
}
