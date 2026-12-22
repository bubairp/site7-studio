<?php

namespace site7\studio\services\sections;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use site7\studio\services\elements\ElementOwners;

/**
 * Where an installed library package is used, so the Library's Remove can refuse while it is (Site7 Engine
 * docs/28 §7, Studio docs/63):
 *  - a Saved Section: elements whose builderSavedPick (the Saved Section element, elBlock) relates to it;
 *  - a Custom Card: a relation from any field (the Content List's "Custom card" picker, cardFill…);
 *  - an Entry template: a relation from any field too, and while it is the template its section's entries are
 *    drawn with (the newest live one with rows for that section, modules/theme/EntryTemplate::forSection) and that
 *    section has entries. A switched-off or older template draws nothing, so it can go.
 * Each related element is walked up to the page that owns it (ElementOwners); drafts are named as drafts, old
 * revisions don't count (Craft keeps them, but nothing shows them).
 */
final class PackageUsage
{
    /** The field a Saved Section element picks its Saved Section with */
    public const SAVED_PICK_FIELD = 'builderSavedPick';

    /**
     * Labels of the pages (and the like) that use the installed entry; empty when nothing does.
     *
     * @return string[]
     */
    public function usedOn(string $type, Entry $entry): array
    {
        $field = $type === 'section' ? Craft::$app->getFields()->getFieldByHandle(self::SAVED_PICK_FIELD) : null;
        $labels = self::labels($this->relatedRoots((int) $entry->id, $field ? (int) $field->id : null));
        if ($type === 'template' && ($note = $this->activeTemplateNote($entry)) !== null) {
            array_unshift($labels, $note);
        }

        return $labels;
    }

    /**
     * Labels from ElementOwners::describe() rows, live pages first; revisions are left out.
     *
     * @param array<int, array{title: string, draft?: bool, revision?: bool}> $rows
     * @return string[]
     */
    public static function labels(array $rows): array
    {
        $rows = array_filter($rows, fn ($r) => empty($r['revision']));

        return array_values(array_unique(array_map([ElementOwners::class, 'label'], ElementOwners::sortRows(array_values($rows)))));
    }

    /**
     * The flash for a refused Remove.
     *
     * @param string[] $labels
     */
    public static function refusal(array $labels): string
    {
        return Craft::t('site7-studio', 'Not removed. Used on: {list}', ['list' => ElementOwners::summary($labels)]);
    }

    /** The pages whose elements relate to $targetId (through $fieldId only, when given), described. */
    private function relatedRoots(int $targetId, ?int $fieldId): array
    {
        $query = (new Query())
            ->select(['relations.sourceId'])
            ->distinct()
            ->from(['relations' => Table::RELATIONS])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[relations.sourceId]]')
            ->where(['relations.targetId' => $targetId, 'elements.dateDeleted' => null, 'elements.revisionId' => null]);
        if ($fieldId !== null) {
            $query->andWhere(['relations.fieldId' => $fieldId]);
        }
        $sources = array_map('intval', $query->column());
        if (!$sources) {
            return [];
        }

        // Not the package's own entry (its rows relating to itself)
        $roots = array_diff(array_unique(ElementOwners::roots($sources)), [$targetId]);

        return ElementOwners::describe(array_values($roots));
    }

    /** "All Blog entries (it is their template)", when the template is the one its section's entries use. */
    private function activeTemplateNote(Entry $template): ?string
    {
        $class = 'modules\\theme\\EntryTemplate';
        if (class_exists($class)) {
            $section = $class::sectionOf($template);
            $active = $section ? $class::forSection($section) : null;
            if (!$active || (int) $active->id !== (int) $template->id) {
                return null;
            }
        } else {
            // Without the theme module: a live template is taken to be in use
            $for = $template->getFieldLayout()?->getFieldByHandle('templateFor') ? $template->getFieldValue('templateFor') : null;
            $section = (string) (is_object($for) && isset($for->value) ? $for->value : $for);
            if ($section === '' || $template->getStatus() !== Entry::STATUS_LIVE) {
                return null;
            }
        }
        $sectionModel = Craft::$app->getEntries()->getSectionByHandle($section);
        if (!$sectionModel) {
            return null;
        }
        $count = (int) Entry::find()->section($section)->status(null)->count();
        if ($count === 0) {
            return null;
        }

        return Craft::t('site7-studio', '{count, plural, =1{the one {section} entry} other{all # {section} entries}} (it is their template; switch it off first)', [
            'count' => $count,
            'section' => $sectionModel->name,
        ]);
    }
}
