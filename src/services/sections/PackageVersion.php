<?php

namespace site7\studio\services\sections;

/** A library package's version: major.minor.patch (docs/64 §3). */
final class PackageVersion
{
    public static function valid(string $version): bool
    {
        return (bool) preg_match('/^\d+\.\d+\.\d+$/', $version);
    }

    /** The next patch: 1.0.0 → 1.0.1; anything else starts at 1.0.0. */
    public static function next(?string $version): string
    {
        if ($version === null || !self::valid($version)) {
            return '1.0.0';
        }
        [$major, $minor, $patch] = array_map('intval', explode('.', $version));

        return $major . '.' . $minor . '.' . ($patch + 1);
    }

    /** Whether $new is after $old (both valid). */
    public static function newer(string $new, string $old): bool
    {
        return self::valid($new) && self::valid($old) && version_compare($new, $old, '>');
    }
}
