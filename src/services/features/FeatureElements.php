<?php

namespace site7\studio\services\features;

use Craft;
use craft\events\DefineInputOptionsEvent;
use craft\fields\BaseOptionsField;
use craft\fields\Dropdown;
use yii\base\Event;

/**
 * What the builder offers follows the features a site has (docs/65 §4):
 *
 * - Elements that only work with a feature (a Pricing Table needs Pricing's plans; a Person Profile, People's
 *   Entry template) are left out of the Add lists while its section isn't here, as if switched off
 *   (ElementSwitch::hidden()). They come back when the feature is installed. The site knows this itself, without
 *   the library: a feature's manifest lists the same elements, for its page (a test keeps both alike).
 * - The Content List's Section dropdown offers only sections that are here (its current value stays).
 */
final class FeatureElements
{
    /** element handle => [feature handle, the section it needs] */
    public const NEEDS = [
        'elPricingTable' => ['pricing', 'pricingPlans'],
        'elPersonProfile' => ['people', 'people'],
        'elAuthorBox' => ['people', 'people'],
        'elProductDetails' => ['shop', 'products'],
        'elProductReviews' => ['shop', 'products'],
    ];

    /** The Content List's Section dropdown */
    public const LIST_FIELD = 'builderListSection';
    /** Dropdown values that aren't a section handle: People's two lists (docs/65 §0c) */
    public const LIST_ALIASES = ['teamMembers' => 'people', 'authors' => 'people'];

    /** @return string[] elements whose feature's section isn't on this site */
    public static function missing(): array
    {
        return array_keys(array_filter(self::NEEDS, fn ($need) => !self::sectionHere($need[1])));
    }

    /** The feature an element needs, when that feature isn't on this site */
    public static function missingFeature(string $element): ?string
    {
        $need = self::NEEDS[$element] ?? null;

        return $need && !self::sectionHere($need[1]) ? $need[0] : null;
    }

    /** The missing feature's title (from the library when it has the package), for a note in the editor */
    public static function missingTitle(string $element): ?string
    {
        $feature = self::missingFeature($element);
        if ($feature === null) {
            return null;
        }
        $package = FeatureCatalog::find($feature);

        return (string) ($package['manifest']['title'] ?? ucfirst($feature));
    }

    /** The section a Content List dropdown value shows */
    public static function listSection(string $value): string
    {
        return self::LIST_ALIASES[$value] ?? $value;
    }

    /**
     * The dropdown's options without the sections this site lacks; the value it has now always stays (a page made
     * before a feature was removed still shows what it points at).
     */
    public static function listOptions(array $options, mixed $value, callable $here): array
    {
        $current = is_object($value) && property_exists($value, 'value') ? (string) $value->value : (is_scalar($value) ? (string) $value : '');

        return array_values(array_filter($options, function ($option) use ($current, $here) {
            $v = is_array($option) ? ($option['value'] ?? null) : null;

            return !is_string($v) || $v === '' || $v === $current || $here(self::listSection($v));
        }));
    }

    public static function attach(): void
    {
        Event::on(Dropdown::class, BaseOptionsField::EVENT_DEFINE_OPTIONS, function (DefineInputOptionsEvent $event) {
            if (($event->sender->handle ?? null) === self::LIST_FIELD) {
                $event->options = self::listOptions($event->options, $event->value, [self::class, 'sectionHere']);
            }
        });
    }

    /**
     * Asked of Craft each time (it keeps the sections in memory): a list taken once could be read while Craft is
     * still loading (the element event runs early in a CP request) and stay empty for the whole request.
     */
    public static function sectionHere(string $handle): bool
    {
        return Craft::$app->getEntries()->getSectionByHandle($handle) !== null;
    }
}
