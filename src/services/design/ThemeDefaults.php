<?php

namespace site7\studio\services\design;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\fields\Color;
use craft\fields\Entries;
use craft\models\EntryType;
use craft\models\Section;

/**
 * A design's default colours and fonts in the site's Theme Settings (docs/60 §4e).
 *
 * A design names them in design.json:
 *   "defaults": {"colours": {"primary": "#2142e7"}, "fonts": {"body": "\"Inter Variable\", system-ui, sans-serif"}}
 * Theme Settings (a Single, handle themeSettings) relates each role to a Color
 * Library or Font Library entry, and the host's dynamic CSS puts those over the
 * design's own CSS. So on a switch a role is set to the new design's default
 * only when nobody chose it: it is empty, or it still is the previous design's
 * default. A role someone changed is kept and reported. A role the new design
 * doesn't name and that still is the old default is emptied, so the new
 * design's CSS shows.
 *
 * Sites without Theme Settings (or without these fields) are left alone.
 */
class ThemeDefaults
{
    /** design.json key */
    public const KEY = 'defaults';

    public const SECTION = 'themeSettings';

    /** Colour role => Theme Settings field (an Entries field on the Color Library) */
    public const COLOURS = [
        'primary' => 'colorPrimary',
        'secondary' => 'colorSecondary',
        'info' => 'colorInfo',
        'success' => 'colorSuccess',
        'warning' => 'colorWarning',
        'danger' => 'colorDanger',
        'light' => 'colorLight',
        'dark' => 'colorDark',
        'bodyBg' => 'colorBgBody',
        'bodyText' => 'colorTextBody',
        'link' => 'colorLink',
        'linkHover' => 'colorLinkHover',
    ];

    /** Font role => Theme Settings field (an Entries field on the Font Library) */
    public const FONTS = [
        'body' => 'fontBody',
        'heading' => 'fontHeading',
        'button' => 'fontButton',
    ];

    /** The Font Library entry's field holding the CSS font-family */
    public const FONT_FIELD = 'fontFamily';

    /**
     * A design's defaults from its design.json, as "colours.primary" => "#2142e7",
     * "fonts.body" => "...". Empty for the default design (null) and for a
     * design without defaults; unknown roles and bad values are left out
     * (validate() names them).
     *
     * @return array<string, string>
     */
    public static function forDesign(?string $handle, ?string $root = null): array
    {
        if ($handle === null) {
            return [];
        }
        $meta = json_decode((string)@file_get_contents(DesignPaths::dir($handle, $root) . '/' . DesignBuilder::META_FILE), true);
        $errors = [];

        return self::read(is_array($meta) ? ($meta[self::KEY] ?? null) : null, $errors);
    }

    /**
     * The "defaults" object flattened to role => value; what's wrong with it in $errors.
     *
     * @param string[] $errors
     * @return array<string, string>
     */
    public static function read(mixed $defaults, array &$errors = []): array
    {
        if ($defaults === null) {
            return [];
        }
        if (!is_array($defaults) || ($defaults && array_is_list($defaults))) {
            $errors[] = '"defaults" must be an object with "colours" and/or "fonts".';
            return [];
        }
        $roles = [];
        foreach ($defaults as $group => $values) {
            $known = match ($group) {
                'colours' => self::COLOURS,
                'fonts' => self::FONTS,
                default => null,
            };
            if ($known === null) {
                $errors[] = "\"defaults\": unknown group \"{$group}\" (colours, fonts).";
                continue;
            }
            if (!is_array($values) || ($values && array_is_list($values))) {
                $errors[] = "\"defaults.{$group}\" must be an object.";
                continue;
            }
            foreach ($values as $role => $value) {
                if (!isset($known[$role])) {
                    $errors[] = "\"defaults.{$group}\": unknown role \"{$role}\" (" . implode(', ', array_keys($known)) . ').';
                    continue;
                }
                $normal = $group === 'colours' ? self::hex($value) : self::font($value);
                if ($normal === null) {
                    $errors[] = "\"defaults.{$group}.{$role}\" must be " . ($group === 'colours' ? 'a hex colour like #2142e7.' : 'a CSS font-family.');
                    continue;
                }
                $roles["{$group}.{$role}"] = $normal;
            }
        }

        return $roles;
    }

    /**
     * What a switch does to Theme Settings. Per role (in $old or $new):
     * empty, or still the old default -> set to the new default, or emptied when
     * the new design has none; already the new default -> nothing; anything
     * else was chosen on the site -> kept.
     *
     * @param array<string, ?string> $current role => value now (null: empty)
     * @param array<string, string> $old the previous design's defaults
     * @param array<string, string> $new the new design's defaults
     * @return array{set: array<string, string>, clear: string[], kept: array<string, string>}
     */
    public static function plan(array $current, array $old, array $new): array
    {
        $plan = ['set' => [], 'clear' => [], 'kept' => []];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $role) {
            $now = $current[$role] ?? null;
            $want = $new[$role] ?? null;
            if ($now !== null && $now === $want) {
                continue;
            }
            if ($now === null || (isset($old[$role]) && $now === $old[$role])) {
                if ($want !== null) {
                    $plan['set'][$role] = $want;
                } elseif ($now !== null) {
                    $plan['clear'][] = $role;
                }
                continue;
            }
            $plan['kept'][$role] = $now;
        }

        return $plan;
    }

    /**
     * Applies a switch from $oldHandle to $newHandle (null: the default design)
     * to Theme Settings and saves it once, with a revision note. Null when the
     * site has no Theme Settings; otherwise the plan that was carried out.
     *
     * @return array{set: array<string, string>, clear: string[], kept: array<string, string>}|null
     */
    public function apply(?string $oldHandle, ?string $newHandle): ?array
    {
        $entry = Entry::find()->section(self::SECTION)->status(null)->one();
        if (!$entry) {
            return null;
        }
        $fields = $this->fields($entry);
        if (!$fields) {
            return null;
        }

        $current = [];
        foreach ($fields as $role => [$field]) {
            $current[$role] = $this->value($entry, $field, $role);
        }
        $old = array_intersect_key(self::forDesign($oldHandle), $fields);
        $new = array_intersect_key(self::forDesign($newHandle), $fields);
        $plan = self::plan($current, $old, $new);
        if (!$plan['set'] && !$plan['clear']) {
            return $plan;
        }

        $name = $newHandle === null ? 'the default design' : $newHandle;
        foreach ($plan['set'] as $role => $value) {
            [$field, $section] = $fields[$role];
            $entry->setFieldValue($field->handle, [$this->libraryEntry($section, $role, $value, $newHandle)->id]);
        }
        foreach ($plan['clear'] as $role) {
            $entry->setFieldValue($fields[$role][0]->handle, []);
        }
        $entry->setRevisionNotes("Site7 Studio: colours and fonts of {$name}");
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new \Exception('Theme Settings could not be saved: ' . implode(' ', $entry->getFirstErrors()));
        }

        return $plan;
    }

    /** One line for the CP and the console: what changed in Theme Settings, and what was kept. */
    public static function summary(?array $plan, string $designName): string
    {
        if ($plan === null) {
            return '';
        }
        $parts = [];
        // "The default design" starts the CP's sentence but sits mid-sentence here
        $designName = (string)preg_replace('/^The /', 'the ', $designName);
        if ($plan['set']) {
            $parts[] = "Theme Settings now use {$designName}'s " . self::roleList(array_keys($plan['set']));
        }
        if ($plan['clear']) {
            $parts[] = 'emptied ' . self::roleList($plan['clear']) . " ({$designName}'s own CSS applies)";
        }
        if ($plan['kept']) {
            $parts[] = 'kept your ' . self::roleList(array_keys($plan['kept']));
        }

        return $parts ? ucfirst(implode('; ', $parts)) . '.' : '';
    }

    /** "primary colour, body and heading fonts" */
    private static function roleList(array $roles): string
    {
        $colours = $fonts = [];
        foreach ($roles as $role) {
            [$group, $name] = explode('.', $role, 2);
            $group === 'colours' ? $colours[] = $name : $fonts[] = $name;
        }
        $list = [];
        if ($colours) {
            $list[] = self::join($colours) . (count($colours) > 1 ? ' colours' : ' colour');
        }
        if ($fonts) {
            $list[] = self::join($fonts) . (count($fonts) > 1 ? ' fonts' : ' font');
        }

        return implode(', ', $list);
    }

    private static function join(array $words): string
    {
        $last = array_pop($words);

        return $words ? implode(', ', $words) . " and {$last}" : $last;
    }

    /**
     * Theme Settings fields this site has, with the library section each one relates to.
     *
     * @return array<string, array{0: FieldInterface, 1: Section}> role => [field, library section]
     */
    private function fields(Entry $entry): array
    {
        $layout = $entry->getFieldLayout();
        $fields = [];
        foreach (['colours' => self::COLOURS, 'fonts' => self::FONTS] as $group => $roles) {
            foreach ($roles as $role => $handle) {
                $field = $layout?->getFieldByHandle($handle);
                $section = $field instanceof Entries ? $this->sourceSection($field) : null;
                if ($section) {
                    $fields["{$group}.{$role}"] = [$field, $section];
                }
            }
        }

        return $fields;
    }

    /** The one section an Entries field picks from ("section:<uid>"), or null. */
    private function sourceSection(Entries $field): ?Section
    {
        $sources = is_array($field->sources) ? $field->sources : [];
        if (count($sources) !== 1 || !str_starts_with((string)$sources[0], 'section:')) {
            return null;
        }

        return Craft::$app->getEntries()->getSectionByUid(substr($sources[0], 8));
    }

    /** The role's value now: the related entry's hex or font-family, normalised; null when empty. */
    private function value(Entry $entry, FieldInterface $field, string $role): ?string
    {
        $related = $entry->getFieldValue($field->handle)->status(null)->one();

        return $related ? $this->libraryValue($related, $role) : null;
    }

    private function libraryValue(Entry $libraryEntry, string $role): ?string
    {
        if (str_starts_with($role, 'colours.')) {
            $color = $this->colourField($libraryEntry->getType());

            return $color ? self::hex($libraryEntry->getFieldValue($color->handle)?->getHex()) : null;
        }
        $font = $libraryEntry->getFieldLayout()?->getFieldByHandle(self::FONT_FIELD);

        return $font ? self::font($libraryEntry->getFieldValue(self::FONT_FIELD)) : null;
    }

    /** The library entry holding $value (an existing one when the library has it, else a new one). */
    private function libraryEntry(Section $section, string $role, string $value, ?string $designHandle): Entry
    {
        foreach (Entry::find()->sectionId($section->id)->status(null)->all() as $candidate) {
            if ($this->libraryValue($candidate, $role) === $value) {
                return $candidate;
            }
        }

        $type = $section->getEntryTypes()[0] ?? null;
        if (!$type instanceof EntryType) {
            throw new \Exception("The library \"{$section->name}\" has no entry type.");
        }
        $entry = new Entry(['sectionId' => $section->id, 'typeId' => $type->id]);
        [$group, $name] = explode('.', $role, 2);
        if ($group === 'colours') {
            $color = $this->colourField($type) ?? throw new \Exception("The library \"{$section->name}\" has no colour field.");
            $entry->title = ucfirst((string)$designHandle) . ' ' . $name;
            $entry->setFieldValue($color->handle, $value);
        } else {
            if (!$type->getFieldLayout()->getFieldByHandle(self::FONT_FIELD)) {
                throw new \Exception("The library \"{$section->name}\" has no " . self::FONT_FIELD . ' field.');
            }
            // "Inter", or "Inter (Harbor)" when the library already has an "Inter" with another font list
            $entry->title = self::fontName($value);
            if (Entry::find()->sectionId($section->id)->status(null)->title($entry->title)->exists()) {
                $entry->title .= ' (' . ucfirst((string)$designHandle) . ')';
            }
            $entry->setFieldValue(self::FONT_FIELD, $value);
        }
        if (!Craft::$app->getElements()->saveElement($entry)) {
            throw new \Exception("Could not add {$entry->title} to \"{$section->name}\": " . implode(' ', $entry->getFirstErrors()));
        }

        return $entry;
    }

    private function colourField(EntryType $type): ?Color
    {
        foreach ($type->getFieldLayout()->getCustomFields() as $field) {
            if ($field instanceof Color) {
                return $field;
            }
        }

        return null;
    }

    /** "#2142E7" -> "#2142e7"; null when not a 6-digit hex colour. */
    public static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', trim($value)) ? strtolower(trim($value)) : null;
    }

    /**
     * A CSS font-family with single spaces and without quotes ("\"Inter Variable\", Inter" ->
     * "Inter Variable, Inter"); null when empty or not a plain font list. The host's dynamic
     * CSS HTML-escapes the value, so a quote would come out as &quot;. A family stays quoted
     * only when it needs to (a word that isn't a CSS identifier, such as "M PLUS 1p").
     */
    public static function font(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/[;{}<>\\\\]/', $value)) {
            return null;
        }
        $families = [];
        foreach (explode(',', $value) as $family) {
            $family = trim((string)preg_replace('/\s+/', ' ', $family));
            $bare = trim($family, "\"'");
            if ($bare === '') {
                return null;
            }
            $plain = (bool)preg_match('/^-?[A-Za-z_][A-Za-z0-9_-]*( -?[A-Za-z_][A-Za-z0-9_-]*)*$/', $bare);
            $families[] = $plain ? $bare : '"' . str_replace(['"', "'"], '', $bare) . '"';
        }

        return implode(', ', $families);
    }

    /** The first family of a font list, without "Variable": "Inter" for "\"Inter Variable\", system-ui". */
    public static function fontName(string $fontFamily): string
    {
        $first = trim(explode(',', $fontFamily)[0], " \"'");

        return trim((string)preg_replace('/\s+Variable$/i', '', $first)) ?: $fontFamily;
    }
}
