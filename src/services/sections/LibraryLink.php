<?php

namespace site7\studio\services\sections;

use craft\elements\Entry;
use craft\helpers\StringHelper;

/**
 * A Saved Section / Custom Card / Entry template and its library package (docs/64 §1): the package is the one
 * whose handle is the entry's slug (as installing makes it). Whether the package was made from this entry, and
 * whether the entry changed after it went to the library (manifest "fingerprint").
 */
final class LibraryLink
{
    /** The package type of an entry of the library's sections, or null for any other entry. */
    public static function typeOf(Entry $entry): ?string
    {
        $type = array_search($entry->getSection()?->handle, LibraryFolder::INSTALL_SECTIONS, true);

        return is_string($type) ? $type : null;
    }

    /** The handle a package of this entry gets: its slug, else its title in kebab case. */
    public static function handleFor(Entry $entry): string
    {
        $slug = (string) $entry->slug;
        if (LibraryFolder::validHandle($slug)) {
            return $slug;
        }

        return trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9-]/', '', StringHelper::toKebabCase((string) $entry->title))), '-');
    }

    /**
     * @return array{type: string, handle: string, package: ?array, version: ?string, fromThis: bool, changed: ?bool}
     *   changed: null when it isn't in the library, or the package has no fingerprint yet
     */
    public static function state(Entry $entry): array
    {
        $type = self::typeOf($entry) ?? 'section';
        $handle = self::handleFor($entry);
        $package = LibraryFolder::find($type, $handle);
        $manifest = $package['manifest'] ?? [];
        $changed = null;
        if ($package && !empty($manifest['fingerprint'])) {
            $changed = (new PackageWriter())->fingerprint($entry) !== $manifest['fingerprint'];
        }

        return [
            'type' => $type,
            'handle' => $handle,
            'package' => $package,
            'version' => $package ? (string) ($manifest['version'] ?? '') : null,
            'fromThis' => $package !== null && ($manifest['source']['uid'] ?? null) === $entry->getCanonicalUid(),
            'changed' => $changed,
        ];
    }
}
