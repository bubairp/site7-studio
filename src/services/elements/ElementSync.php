<?php

namespace site7\studio\services\elements;

use Craft;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use site7\studio\services\theme\ThemeSchemaService;
use site7\studio\Site7Studio;

/**
 * Elements from the Theme package (Site7 Engine docs/28): the Theme's schema.json holds every builder
 * element (its entry type, its fields and what they point at). Site7 Studio → Elements compares each one
 * with this site:
 *
 *   new      the Theme has it, this site doesn't: Add creates it and puts it in the builder's element lists
 *   changed  this site has it, the Theme's version differs (entry type or its fields): Update applies the Theme's
 *   same     up to date
 *   conflict this site has another entry type with that handle: nothing is done
 *
 * Only that element changes: a whole-Theme update stays Site7 Studio → Updates. The element's templates come
 * with the Theme's files (site7/theme), so only its structure is applied here.
 */
final class ElementSync
{
    public const NEW = 'new';
    public const CHANGED = 'changed';
    public const SAME = 'same';
    public const CONFLICT = 'conflict';

    /** The kinds an element is made of; sections, volumes and groups are never added or changed here. */
    private const UPDATABLE = ['entryTypes', 'fields', 'ckeditor.configs'];

    /** @var array{dir: string, handle: string, schema: array, items: array<string, array>, index: array<string, string>}|null|false */
    private static array|null|false $package = false;

    /**
     * The Theme package this site uses: an installed one first, else the one in packages/ (the site it was
     * built on). Null when there is none, or it was built before Themes carried the elements.
     */
    public static function package(): ?array
    {
        if (self::$package !== false) {
            return self::$package;
        }
        $manager = Site7Studio::getInstance()->packageManager;
        $themes = array_values(array_filter($manager->getAllPackages(), fn ($r) => $r->type === 'theme'));
        usort($themes, fn ($a, $b) => (int) ($b->status !== 'available') <=> (int) ($a->status !== 'available'));
        foreach ($themes as $record) {
            $dir = $manager->getPackagePath($record->handle);
            $schema = $dir ? json_decode((string) @file_get_contents("{$dir}/" . ThemeSchemaService::FILE), true) : null;
            if (!is_array($schema) || empty($schema['items'])) {
                continue;
            }
            $schema = (new ThemeSchemaService())->forThisSite($schema);
            $items = array_column($schema['items'], 'config', 'path');
            if (!self::listOf($items, ElementSwitch::FIELDS[0])) {
                continue;
            }
            $index = [];
            foreach (array_keys($items) as $path) {
                $dot = strrpos($path, '.');
                $kind = substr($path, 0, $dot);
                $key = substr($path, $dot + 1);
                $index[$kind === 'fs' ? "fs:{$key}" : $key] = $path;
            }

            return self::$package = ['dir' => $dir, 'handle' => $record->handle, 'name' => $record->name, 'version' => $record->version, 'schema' => $schema, 'items' => $items, 'index' => $index];
        }

        return self::$package = null;
    }

    /** Forgets the package read before (after an install, or in tests). */
    public static function reset(): void
    {
        self::$package = false;
    }

    /**
     * Every element of the Theme with its state on this site, in the Theme's order.
     *
     * @return array<string, array{handle: string, name: string, uid: string, icon: ?string, color: ?string, status: string, changes: string[]}>
     */
    public static function compare(): array
    {
        $package = self::package();
        if (!$package) {
            return [];
        }
        $projectConfig = Craft::$app->getProjectConfig();
        $out = [];
        foreach (self::listOf($package['items'], ElementSwitch::FIELDS[0]) as $uid) {
            $config = $package['items']["entryTypes.{$uid}"] ?? null;
            $handle = (string) ($config['handle'] ?? '');
            if (!$config || !str_starts_with($handle, 'el')) {
                continue;
            }
            $row = ['handle' => $handle, 'name' => (string) ($config['name'] ?? $handle), 'uid' => $uid, 'icon' => $config['icon'] ?? null, 'color' => $config['color'] ?? null, 'status' => self::SAME, 'changes' => []];
            if ($projectConfig->get("entryTypes.{$uid}") === null) {
                $other = Craft::$app->getEntries()->getEntryTypeByHandle($handle);
                $row['status'] = $other ? self::CONFLICT : self::NEW;
            } else {
                $row['changes'] = self::changes($uid);
                $row['status'] = $row['changes'] ? self::CHANGED : self::SAME;
            }
            $out[$handle] = $row;
        }

        return $out;
    }

    /**
     * Labels of this element's structure items that differ from the Theme's (entry type, fields...).
     *
     * @return string[]
     */
    public static function changes(string $uid): array
    {
        $package = self::package();
        $projectConfig = Craft::$app->getProjectConfig();
        $changes = [];
        foreach (self::closure("entryTypes.{$uid}") as $path) {
            if (!in_array(self::kind($path), self::UPDATABLE, true)) {
                continue;
            }
            $here = $projectConfig->get($path);
            if ($here === null || self::normal($here) !== self::normal($package['items'][$path])) {
                $changes[] = self::label($path, $package['items'][$path]);
            }
        }

        return $changes;
    }

    /**
     * Adds a new element, or updates a changed one, from the Theme.
     *
     * @return string what was done
     * @throws \Exception when the element isn't in the Theme, has a handle conflict, or Craft didn't take it
     */
    public static function apply(string $handle): string
    {
        $row = self::compare()[$handle] ?? null;
        if (!$row) {
            throw new \Exception("The Theme has no element '{$handle}'.");
        }
        if ($row['status'] === self::CONFLICT) {
            throw new \Exception("This site has another entry type with the handle '{$handle}'.");
        }
        if ($row['status'] === self::SAME) {
            return "{$row['name']} is up to date.";
        }

        $package = self::package();
        $projectConfig = Craft::$app->getProjectConfig();
        $set = [];
        foreach (self::closure("entryTypes.{$row['uid']}") as $path) {
            $here = $projectConfig->get($path);
            if ($here === null) {
                $set[$path] = $package['items'][$path];
            } elseif (in_array(self::kind($path), self::UPDATABLE, true) && self::normal($here) !== self::normal($package['items'][$path])) {
                $set[$path] = $package['items'][$path];
            }
        }
        // A handle taken by another item stops it before anything changes.
        foreach ($set as $path => $config) {
            if ($projectConfig->get($path) !== null || !isset($config['handle']) || self::kind($path) === 'fs') {
                continue;
            }
            foreach ($projectConfig->get(self::kind($path)) ?? [] as $key => $other) {
                if (($other['handle'] ?? null) === $config['handle'] && self::kind($path) . ".{$key}" !== $path) {
                    throw new \Exception(sprintf("This site has another %s '%s': %s can't be added.", rtrim(self::kind($path), 's'), $config['handle'], $row['name']));
                }
            }
            if (self::kind($path) === 'fields' && is_string($config['type'] ?? null) && !class_exists($config['type'])) {
                throw new \Exception("Field '{$config['handle']}' needs {$config['type']}: install its plugin first.");
            }
        }

        // Twice, like a Theme install: the second pass resolves items that point at each other.
        foreach ($set as $path => $config) {
            $projectConfig->set($path, $config, "Site7 Studio element {$handle}: {$path}");
        }
        foreach ($set as $path => $config) {
            $projectConfig->set($path, $config, null, true, true);
        }
        if ($projectConfig->get("entryTypes.{$row['uid']}") === null) {
            throw new \Exception("Craft did not create {$row['name']}.");
        }

        $listed = $row['status'] === self::NEW ? self::addToLists($row['uid']) : 0;
        Craft::$app->getEntries()->refreshEntryTypes();
        Craft::$app->getFields()->refreshFields();

        return $row['status'] === self::NEW
            ? sprintf('%s added (%d structure item(s)), offered in %d element list(s).', $row['name'], count($set), $listed)
            : sprintf('%s updated: %s.', $row['name'], implode(', ', array_map(fn ($p) => self::label($p, $set[$p]), array_keys($set))));
    }

    /**
     * Puts a new element into this site's element lists (a column's, an inner section column's), where the
     * Theme has it: after the element it follows there, else at the end.
     *
     * @return int how many lists got it
     */
    private static function addToLists(string $uid): int
    {
        $package = self::package();
        $projectConfig = Craft::$app->getProjectConfig();
        $count = 0;
        foreach (ElementSwitch::FIELDS as $fieldHandle) {
            $field = Craft::$app->getFields()->getFieldByHandle($fieldHandle);
            $theirs = self::listOf($package['items'], $fieldHandle);
            if (!$field || !in_array($uid, $theirs, true)) {
                continue;
            }
            $path = "fields.{$field->uid}";
            $config = $projectConfig->get($path);
            $entries = ProjectConfigHelper::unpackAssociativeArrays(['x' => $config['settings']['entryTypes'] ?? []])['x'];
            $entries = array_values((array) $entries);
            $mine = array_map(fn ($e) => is_array($e) ? ($e['uid'] ?? null) : $e, $entries);
            if (in_array($uid, $mine, true)) {
                continue;
            }
            $at = count($entries);
            for ($i = array_search($uid, $theirs, true) - 1; $i >= 0; $i--) {
                $pos = array_search($theirs[$i], $mine, true);
                if ($pos !== false) {
                    $at = $pos + 1;
                    break;
                }
            }
            array_splice($entries, $at, 0, [['uid' => $uid]]);
            $config['settings']['entryTypes'] = ProjectConfigHelper::packAssociativeArrays(['x' => $entries])['x'];
            $projectConfig->set($path, $config, "Site7 Studio: offer element in {$fieldHandle}");
            $count++;
        }

        return $count;
    }

    /**
     * Entry type UIDs of the Theme's element list field (by handle), in order.
     *
     * @return string[]
     */
    private static function listOf(array $items, string $fieldHandle): array
    {
        foreach ($items as $path => $config) {
            if (str_starts_with($path, 'fields.') && ($config['handle'] ?? null) === $fieldHandle) {
                $entries = ProjectConfigHelper::unpackAssociativeArrays(['x' => $config['settings']['entryTypes'] ?? []])['x'];

                return array_values(array_filter(array_map(fn ($e) => is_array($e) ? ($e['uid'] ?? null) : $e, (array) $entries)));
            }
        }

        return [];
    }

    /**
     * The Theme's structure items an item needs, itself last, each after what it points at. The element lists
     * (and the page-builder field) are never part of an element.
     *
     * @return string[]
     */
    private static function closure(string $start): array
    {
        $package = self::package();
        $skip = [];
        foreach ($package['items'] as $path => $config) {
            if (str_starts_with($path, 'fields.') && in_array($config['handle'] ?? null, [...ElementSwitch::FIELDS, 'builderColumns', 'builderInnerColumns'], true)) {
                $skip[$path] = true;
            }
        }
        if (!empty($package['schema']['pageBuilderField'])) {
            $skip["fields.{$package['schema']['pageBuilderField']}"] = true;
        }
        $out = [];
        $seen = [];
        $visit = function (string $path) use (&$visit, &$out, &$seen, $package, $skip) {
            // Sections, volumes and groups stay the Theme's business: a field that points at one this site
            // doesn't have just offers nothing there.
            if (isset($seen[$path]) || isset($skip[$path]) || !isset($package['items'][$path]) || !in_array(self::kind($path), self::UPDATABLE, true)) {
                return;
            }
            $seen[$path] = true;
            foreach (ThemeSchemaService::references($path, $package['items'][$path], $package['index']) as $ref) {
                $visit($ref);
            }
            $out[] = $path;
        };
        $visit($start);

        return $out;
    }

    private static function kind(string $path): string
    {
        return substr($path, 0, strrpos($path, '.'));
    }

    private static function label(string $path, array $config): string
    {
        $kinds = ['entryTypes' => 'entry type', 'fields' => 'field', 'ckeditor.configs' => 'CKEditor config'];

        return ($kinds[self::kind($path)] ?? self::kind($path)) . ' ' . ($config['handle'] ?? $config['name'] ?? substr($path, strrpos($path, '.') + 1));
    }

    /** A config with its associative keys sorted, so key order alone isn't a change. */
    private static function normal(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (!is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (!array_is_list($v)) {
                ksort($v);
            }

            return $v;
        };

        return json_encode($sort($value));
    }
}
