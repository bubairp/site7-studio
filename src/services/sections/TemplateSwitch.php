<?php

namespace site7\studio\services\sections;

use Craft;
use craft\elements\Entry;

/**
 * Turn on / Turn off an installed Entry template (docs/64 §7). The theme draws a section's entries with the newest
 * live template for that section (modules/theme/EntryTemplate::forSection), so Turn on switches the others for the
 * same section off: one on per section, and it is the one picked.
 */
final class TemplateSwitch
{
    public const FOR_FIELD = 'templateFor';

    /** The section handle a template is for ('' when it has none). */
    public static function sectionOf(Entry $template): string
    {
        if (!$template->getFieldLayout()?->getFieldByHandle(self::FOR_FIELD)) {
            return '';
        }
        $for = $template->getFieldValue(self::FOR_FIELD);

        return (string) (is_object($for) && isset($for->value) ? $for->value : $for);
    }

    /**
     * Other templates for the same section that are on.
     *
     * @return Entry[]
     */
    public static function othersOn(Entry $template): array
    {
        $section = self::sectionOf($template);
        if ($section === '') {
            return [];
        }
        $out = [];
        foreach (Entry::find()->sectionId($template->sectionId)->id(['not', $template->id])->status(Entry::STATUS_LIVE)->all() as $other) {
            if (self::sectionOf($other) === $section) {
                $out[] = $other;
            }
        }

        return $out;
    }

    /**
     * Switches it on and the others for its section off.
     *
     * @return Entry[] the templates switched off
     */
    public static function turnOn(Entry $template): array
    {
        $others = self::othersOn($template);
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            foreach ($others as $other) {
                self::set($other, false);
            }
            self::set($template, true);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $others;
    }

    public static function turnOff(Entry $template): void
    {
        self::set($template, false);
    }

    private static function set(Entry $entry, bool $on): void
    {
        $entry->enabled = $on;
        $entry->setEnabledForSite($on);
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new \RuntimeException(Craft::t('site7-studio', '“{title}” couldn’t be saved: {errors}', ['title' => $entry->title, 'errors' => implode(' ', $entry->getFirstErrors())]));
        }
    }
}
