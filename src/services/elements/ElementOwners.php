<?php

namespace site7\studio\services\elements;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;

/**
 * Where builder entries live: a nested entry (an element in a column, in a Container, on a page) walked up to the
 * page that owns it, through entries.primaryOwnerId. Used by Elements → In use (which pages have an element) and
 * by the Library's Remove (which pages use a Saved Section or a Custom Card).
 *
 * The walking, counting, sorting and wording are pure (resolveRoots, countByRoot, sortRows, label, summary), so
 * they are unit-tested without a database.
 */
final class ElementOwners
{
    /** Nesting deeper than this is not a builder page (an inner section's element is 6 levels down) */
    public const MAX_DEPTH = 12;

    /**
     * Each id's top-level owner, from a child => parent map. An id without a parent is its own root; a loop or
     * a chain longer than MAX_DEPTH stops where it is.
     *
     * @param int[] $ids
     * @param array<int, int> $parentOf
     * @return array<int, int> id => root id
     */
    public static function resolveRoots(array $ids, array $parentOf): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            $root = $id;
            $seen = [$root => true];
            for ($i = 0; $i < self::MAX_DEPTH && isset($parentOf[$root]); $i++) {
                $next = (int) $parentOf[$root];
                if (isset($seen[$next])) {
                    break;
                }
                $seen[$next] = true;
                $root = $next;
            }
            $out[$id] = $root;
        }

        return $out;
    }

    /**
     * How many of $ids are on each root.
     *
     * @param int[] $ids
     * @param array<int, int> $rootOf
     * @return array<int, int> root id => count
     */
    public static function countByRoot(array $ids, array $rootOf): array
    {
        $out = [];
        foreach ($ids as $id) {
            $root = $rootOf[(int) $id] ?? (int) $id;
            $out[$root] = ($out[$root] ?? 0) + 1;
        }

        return $out;
    }

    /**
     * Rows for a list: the live pages first, then drafts, then revisions; within each the most uses first, then
     * by title.
     *
     * @param array<int, array{title: string, count?: int, draft?: bool, revision?: bool}> $rows
     */
    public static function sortRows(array $rows): array
    {
        $rank = fn (array $r) => !empty($r['revision']) ? 2 : (!empty($r['draft']) ? 1 : 0);
        usort($rows, fn ($a, $b) => [$rank($a), -($a['count'] ?? 0), mb_strtolower($a['title'])] <=> [$rank($b), -($b['count'] ?? 0), mb_strtolower($b['title'])]);

        return $rows;
    }

    /** "Home", "Home (draft)", "Home (revision)" */
    public static function label(array $row): string
    {
        $title = trim((string) ($row['title'] ?? '')) ?: Craft::t('site7-studio', 'Untitled');
        if (!empty($row['revision'])) {
            return Craft::t('site7-studio', '{title} (revision)', ['title' => $title]);
        }
        if (!empty($row['draft'])) {
            return Craft::t('site7-studio', '{title} (draft)', ['title' => $title]);
        }

        return $title;
    }

    /**
     * "Home, About us (draft)" - each label once, at most $max, then "and N more".
     *
     * @param string[] $labels
     */
    public static function summary(array $labels, int $max = 8): string
    {
        $labels = array_values(array_unique(array_filter($labels, fn ($l) => $l !== '')));
        if (count($labels) <= $max) {
            return implode(', ', $labels);
        }

        return Craft::t('site7-studio', '{list} and {count} more', [
            'list' => implode(', ', array_slice($labels, 0, $max)),
            'count' => count($labels) - $max,
        ]);
    }

    /**
     * Each element's top-level owner, from the database (entries.primaryOwnerId, one query per level).
     *
     * @param int[] $ids
     * @return array<int, int> id => root id
     */
    public static function roots(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $parentOf = [];
        $level = $ids;
        for ($i = 0; $i < self::MAX_DEPTH && $level; $i++) {
            $pairs = [];
            foreach (array_chunk($level, 1000) as $chunk) {
                $pairs += (new Query())
                    ->select(['primaryOwnerId'])
                    ->from(Table::ENTRIES)
                    ->where(['id' => $chunk])
                    ->andWhere(['not', ['primaryOwnerId' => null]])
                    ->indexBy('id')
                    ->column();
            }
            $level = [];
            foreach ($pairs as $child => $parent) {
                if (!isset($parentOf[(int) $child])) {
                    $parentOf[(int) $child] = (int) $parent;
                    $level[] = (int) $parent;
                }
            }
            $level = array_values(array_unique(array_diff($level, array_keys($parentOf))));
        }

        return self::resolveRoots($ids, $parentOf);
    }

    /**
     * What each root is: title, section, edit link and whether it is a draft or a revision. Roots in the trash
     * (and ones that no longer exist) are left out.
     *
     * @param int[] $rootIds
     * @return array<int, array{id: int, title: string, section: string, url: ?string, draft: bool, revision: bool}>
     */
    public static function describe(array $rootIds): array
    {
        $rootIds = array_values(array_unique(array_map('intval', $rootIds)));
        $out = [];
        $found = [];
        foreach (array_chunk($rootIds, 500) as $chunk) {
            $entries = Entry::find()->id($chunk)->status(null)->drafts(null)->provisionalDrafts(null)->revisions(null)
                ->site('*')->unique()->all();
            foreach ($entries as $entry) {
                $found[(int) $entry->id] = true;
                $out[(int) $entry->id] = self::row($entry, $entry->getSection()?->name ?? $entry->getType()->name);
            }
        }
        // Builder content on something that is not an entry (a global set, a category…)
        foreach (array_diff($rootIds, array_keys($found)) as $id) {
            $element = Craft::$app->getElements()->getElementById($id, null, '*');
            if ($element) {
                $out[$id] = self::row($element, $element::displayName());
            }
        }

        return $out;
    }

    private static function row(ElementInterface $element, string $group): array
    {
        $revision = $element->getIsRevision();

        return [
            'id' => (int) $element->id,
            'title' => (string) ($element->title ?? ''),
            'section' => $group,
            // A revision's own page is its canonical entry's (with the revision chosen)
            'url' => $element->getCpEditUrl(),
            'draft' => !$revision && $element->getIsDraft(),
            'revision' => $revision,
        ];
    }
}
