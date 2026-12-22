<?php

namespace site7\studio\services\elements;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\events\DefineEntryTypesForFieldEvent;
use craft\fields\Matrix;
use craft\helpers\Json;
use craft\models\EntryType;
use site7\studio\Site7Studio;
use yii\base\Event;

/**
 * Builder elements on and off (Site7 Engine docs/28 §3). Every site has every element; the ones in
 * Settings::$elementsOff are left out of the builder's Add lists: the CP's Matrix menus and Page Studio,
 * which asks the field the same way. Only what is offered changes: the field still takes them, so an
 * element already on a page keeps showing and can be edited, moved and duplicated.
 */
final class ElementSwitch
{
    /** The builder's element fields (in a column, and in an inner section's column). */
    public const FIELDS = ['builderElements', 'builderInnerElements'];

    /**
     * System elements: always on, with no switch. Pages, list pages (Content List), contact and newsletter
     * forms (Form), single-entry templates and Agent 7 all rely on them, so a site can't switch them off.
     */
    public const SYSTEM = [
        'elTitle', 'elHeading', 'elText', 'elImage', 'elButton', 'elButtonGroup',
        'elSpacer', 'elDivider', 'elIcon', 'elIconList', 'elContentList', 'elForm',
    ];

    public static function attach(): void
    {
        Event::on(Matrix::class, Matrix::EVENT_DEFINE_ENTRY_TYPES, function (DefineEntryTypesForFieldEvent $event) {
            $field = $event->sender;
            if (!$field instanceof Matrix || !in_array($field->handle, self::FIELDS, true)) {
                return;
            }
            $off = self::hidden();
            if (!$off) {
                return;
            }
            $left = array_values(array_filter($event->entryTypes, fn (EntryType $t) => !in_array($t->handle, $off, true)));
            if (!$left || count($left) === count($event->entryTypes)) {
                return;
            }
            $out = array_values(array_filter($event->entryTypes, fn (EntryType $t) => in_array($t->handle, $off, true)));
            $event->entryTypes = $left;
            if (Craft::$app->getRequest()->getIsCpRequest() && !Craft::$app->getRequest()->getIsConsoleRequest()) {
                self::keepKnown((int) $field->id, $out);
            }
        });
    }

    /** @return string[] Handles of the elements switched off (never a system element, whatever the setting says) */
    public static function off(): array
    {
        return array_values(array_filter(
            Site7Studio::getInstance()->getSettings()->elementsOff,
            fn ($h) => is_string($h) && !in_array($h, self::SYSTEM, true),
        ));
    }

    /**
     * What the Add lists leave out: the elements switched off, and those whose site feature isn't installed
     * (docs/65 §4: a Pricing Table without Pricing). Agent 7 asks this too.
     *
     * @return string[]
     */
    public static function hidden(): array
    {
        return array_values(array_unique(array_merge(self::off(), \site7\studio\services\features\FeatureElements::missing())));
    }

    /**
     * Every element the builder has, in the field's order (the CP and Page Studio show them so).
     *
     * @return EntryType[]
     */
    public static function elements(): array
    {
        $field = Craft::$app->getFields()->getFieldByHandle(self::FIELDS[0]);
        if (!$field instanceof Matrix) {
            return [];
        }

        // getEntryTypes() is the field's whole list; only getEntryTypesForField() (the Add lists) leaves the off ones out.
        // Elements only (handles el…): an inner section is the builder's structure, not something to switch off.
        return array_values(array_filter($field->getEntryTypes(), fn (EntryType $t) => str_starts_with($t->handle, 'el')));
    }

    /**
     * How many times each element is used (entry type id => count), drafts and old revisions left out.
     *
     * @param int[] $typeIds
     * @return array<int, int>
     */
    public static function usage(array $typeIds): array
    {
        if (!$typeIds) {
            return [];
        }

        return array_map('intval', self::usageQuery($typeIds)
            ->select(['entries.typeId', 'count' => 'COUNT(*)'])
            ->groupBy(['entries.typeId'])
            ->pairs()) + [];
    }

    /**
     * The element entries usage() counts (alias "entries"), for a caller's own select: Elements → In use lists
     * them by page (ElementOwners), so its numbers add up to the count.
     *
     * @param int[] $typeIds
     */
    public static function usageQuery(array $typeIds): Query
    {
        return (new Query())
            ->from(['entries' => Table::ENTRIES])
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[entries.id]]')
            ->innerJoin(['owners' => Table::ELEMENTS], '[[owners.id]] = [[entries.primaryOwnerId]]')
            ->where(['entries.typeId' => $typeIds, 'elements.dateDeleted' => null, 'elements.draftId' => null, 'elements.revisionId' => null])
            ->andWhere(['owners.draftId' => null, 'owners.revisionId' => null]);
    }

    /**
     * Craft's Matrix input looks a block's type up in the list it was given to duplicate or paste it, so it is
     * told the hidden ones too (its menus are made from the event's list, without them). The same window key
     * and patch as Site7 Engine's hidden blocks, so either one may run first.
     */
    private static function keepKnown(int $fieldId, array $types): void
    {
        $info = Json::htmlEncode(array_map(fn (EntryType $t) => ['id' => $t->id, 'handle' => $t->handle, 'name' => Craft::t('site', $t->name)], $types));
        Craft::$app->getView()->registerJs(<<<JS
(() => {
  const known = (window.site7HiddenBlocks = window.site7HiddenBlocks || {});
  known[{$fieldId}] = (known[{$fieldId}] || []).concat({$info});
  const proto = window.Craft && Craft.MatrixInput && Craft.MatrixInput.prototype;
  if (!proto || proto.site7Known) return;
  proto.site7Known = true;
  const init = proto.init;
  proto.init = function (id, entryTypes, prefix, settings) {
    const more = (known[settings && settings.fieldId] || []).filter((t) => !entryTypes.some((e) => e.handle === t.handle));
    return init.call(this, id, entryTypes.concat(more), prefix, settings);
  };
})();
JS);
    }
}
