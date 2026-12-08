<?php

namespace site7\studio\services\blocks;

use Craft;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use site7\studio\services\import\SectionSchemaService;
use site7\studio\services\ManifestReader;

/**
 * Block looks (docs/62_BLOCK_LOOKS.md): named sets of a block's style field
 * values, e.g. Accordion "Bordered". A block package lists its looks in
 * packages/<handle>/looks.json; this class reads that file, checks every look
 * against the block's own schema.json (format v2, SectionSchemaService) and
 * builds the catalogue entry the intake reads.
 *
 * A look value's key is a field handle as the block's field layout names it
 * ("productPerRow", not the field's own "columnSlidePerRow"), or a path through
 * nested Matrix fields to a field of a nested entry type
 * ("accordionStyle.accordionDisplayStyle", "blockStyle.background.themeDark").
 * Only style fields can be set: Dropdown, Radio Buttons and Button Group values
 * must be one of the field's option values, Lightswitch values booleans. An
 * Entries field that picks a colour from the colour library takes
 * {"colour": "darkest"}, "lightest" or a colour entry's slug (an entry id
 * differs per site): see colourId().
 *
 * Invalid data comes back as a list of error strings, never an exception.
 * Reads files only - no Craft app needed except for the catalogue's manifest
 * read (ManifestReader, logs through Craft on a broken manifest).
 */
class BlockLooks
{
    public const FILE = 'looks.json';
    /** Screenshot of a look, relative to the package: preview/looks/<key>.png */
    public const PREVIEW_DIR = 'preview/looks';

    /** The block's own screenshot, relative to the package */
    public const BLOCK_PREVIEW = 'preview/preview.png';

    /** Same rule as package handles (docs/07) */
    public const KEY_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/';

    /** Field classes a look can set, by the type name the catalogue uses */
    public const STYLE_TYPES = [
        'craft\\fields\\Dropdown' => 'dropdown',
        'craft\\fields\\RadioButtons' => 'radioButtons',
        'craft\\fields\\ButtonGroup' => 'buttonGroup',
        'craft\\fields\\Lightswitch' => 'lightswitch',
    ];

    private const MATRIX = 'craft\\fields\\Matrix';

    /** An Entries field: a look sets it to a colour of the colour library */
    private const ENTRIES = 'craft\\fields\\Entries';

    private ?string $packagesPath;

    /** @param string|null $packagesPath the Library folder (null: @packages) */
    public function __construct(?string $packagesPath = null)
    {
        $this->packagesPath = $packagesPath;
    }

    public function packagesPath(): string
    {
        return rtrim($this->packagesPath ?? (string)Craft::getAlias('@packages'), '/\\');
    }

    /** Handles of the packages that have a looks.json, sorted. */
    public function handles(): array
    {
        $handles = [];
        foreach (glob($this->packagesPath() . '/*/' . self::FILE) ?: [] as $file) {
            $handles[] = basename(dirname($file));
        }
        sort($handles, SORT_STRING);

        return $handles;
    }

    /**
     * A package's looks.json and schema.json, decoded.
     *
     * @return array{looks: mixed, schema: ?array, errors: string[]}
     */
    public function load(string $handle): array
    {
        $dir = $this->packagesPath() . '/' . $handle;
        $errors = [];
        $looks = self::readJson($dir . '/' . self::FILE, $errors);
        $schema = self::readJson($dir . '/' . SectionSchemaService::FILE, $errors);
        if ($schema !== null && !is_array($schema)) {
            $errors[] = SectionSchemaService::FILE . ' is not a JSON object.';
            $schema = null;
        }

        return ['looks' => $looks, 'schema' => $schema, 'errors' => $errors];
    }

    /**
     * Every problem with a package's looks.json, prefixed with the handle.
     *
     * @return string[] empty when it's valid
     */
    public function check(string $handle): array
    {
        $loaded = $this->load($handle);
        $errors = $loaded['errors'];
        if (!$errors) {
            $errors = self::validateLooks($loaded['looks'], $loaded['schema'] ?? [], $handle);
        }

        return array_map(fn(string $error) => "{$handle}: {$error}", $errors);
    }

    /**
     * One look of a valid package, or null (unknown block or look, or the
     * package's looks.json has errors).
     */
    public function look(string $handle, string $key): ?array
    {
        if (!preg_match(self::KEY_PATTERN, $handle) || $this->check($handle)) {
            return null;
        }
        foreach ($this->load($handle)['looks']['looks'] as $look) {
            if ($look['key'] === $key) {
                return $look;
            }
        }

        return null;
    }

    /** The block's entry type handle, from its schema.json (null without one). */
    public function entryTypeHandle(string $handle): ?string
    {
        $schema = $this->load($handle)['schema'];
        $item = is_array($schema) ? self::entryTypeItem($schema, (string)($schema['entryType'] ?? '')) : null;

        return $item['handle'] ?? null;
    }

    /** Handles of every block package (manifest type "section" with a schema.json), sorted. */
    public function blockHandles(): array
    {
        $handles = [];
        foreach (glob($this->packagesPath() . '/*/' . SectionSchemaService::FILE) ?: [] as $file) {
            $dir = dirname($file);
            $ignored = [];
            $manifest = self::readJson($dir . '/manifest.json', $ignored);
            if (is_array($manifest) && ($manifest['type'] ?? null) === 'section') {
                $handles[] = basename($dir);
            }
        }
        sort($handles, SORT_STRING);

        return $handles;
    }

    /**
     * The catalogue (blocks/catalog, site7-blocks.json): every block package, sorted
     * by handle, with its looks (none when it has no looks.json). A block whose
     * looks.json has errors is listed without looks and the errors go in $errors.
     *
     * @param string[] $errors
     */
    public function catalog(array &$errors = []): array
    {
        $blocks = [];
        foreach ($this->blockHandles() as $handle) {
            $problems = is_file($this->packagesPath() . "/{$handle}/" . self::FILE) ? $this->check($handle) : [];
            array_push($errors, ...$problems);
            $blocks[] = $this->catalogEntry($handle, !$problems);
        }

        return ['formatVersion' => 1, 'blocks' => $blocks];
    }

    /** One block package's catalogue entry; looks only when $withLooks and it has a looks.json. */
    public function catalogEntry(string $handle, bool $withLooks = true): array
    {
        $dir = $this->packagesPath() . '/' . $handle;
        $loaded = $this->load($handle);
        $schema = $loaded['schema'] ?? [];
        $manifest = (new ManifestReader())->read($dir) ?? [];
        $lookList = $withLooks && is_array($loaded['looks']) ? ($loaded['looks']['looks'] ?? []) : [];

        $styleFields = [];
        $looks = [];
        foreach ($lookList as $look) {
            $values = $look['values'];
            ksort($values, SORT_STRING);
            foreach (array_keys($values) as $path) {
                $styleFields[$path] ??= self::resolveField($schema, $path)['field'];
            }
            $preview = self::PREVIEW_DIR . "/{$look['key']}.png";
            $looks[] = [
                'key' => $look['key'],
                'label' => $look['label'],
                'description' => $look['description'] ?? '',
                'default' => ($look['default'] ?? false) === true,
                'values' => $values,
                'preview' => is_file("{$dir}/{$preview}") ? $preview : null,
            ];
        }
        ksort($styleFields, SORT_STRING);

        return [
            'handle' => $handle,
            'entryType' => self::entryTypeItem($schema, (string)($schema['entryType'] ?? ''))['handle'] ?? null,
            'name' => (string)($manifest['name'] ?? $handle),
            'category' => (string)($manifest['category'] ?? ''),
            'description' => (string)($manifest['description'] ?? ''),
            'preview' => is_file("{$dir}/" . self::BLOCK_PREVIEW) ? self::BLOCK_PREVIEW : null,
            'version' => (string)($manifest['version'] ?? ''),
            'styleFields' => array_values($styleFields),
            'looks' => $looks,
        ];
    }

    /**
     * Checks decoded looks.json data against the block's schema.json.
     *
     * @param mixed $data looks.json, decoded
     * @param array $schema schema.json, decoded (format v2)
     * @return string[] errors, empty when valid
     */
    public static function validateLooks(mixed $data, array $schema, string $handle): array
    {
        if (!is_array($data) || array_is_list($data)) {
            return [self::FILE . ' must be a JSON object with "block" and "looks".'];
        }
        if (self::entryTypeItem($schema, (string)($schema['entryType'] ?? '')) === null) {
            return [SectionSchemaService::FILE . " has no block entry type (format v2 needed)."];
        }

        $errors = [];
        if (($data['block'] ?? null) !== $handle) {
            $errors[] = "\"block\" must be the package handle \"{$handle}\".";
        }
        $looks = $data['looks'] ?? null;
        if (!is_array($looks) || !array_is_list($looks) || !$looks) {
            $errors[] = '"looks" must be a non-empty list.';
            return $errors;
        }

        $keys = [];
        $defaults = 0;
        foreach ($looks as $i => $look) {
            $name = 'look #' . ($i + 1);
            if (!is_array($look) || array_is_list($look)) {
                $errors[] = "{$name} must be an object.";
                continue;
            }
            $key = $look['key'] ?? null;
            if (!is_string($key) || !preg_match(self::KEY_PATTERN, $key)) {
                $errors[] = "{$name}: \"key\" must be a slug (a-z, 0-9, single hyphens).";
            } else {
                $name = "look '{$key}'";
                if (isset($keys[$key])) {
                    $errors[] = "{$name}: the key is used twice.";
                }
                $keys[$key] = true;
            }
            if (!is_string($look['label'] ?? null) || trim($look['label']) === '') {
                $errors[] = "{$name}: \"label\" is required.";
            }
            if (isset($look['description']) && !is_string($look['description'])) {
                $errors[] = "{$name}: \"description\" must be a string.";
            }
            if (isset($look['default']) && !is_bool($look['default'])) {
                $errors[] = "{$name}: \"default\" must be true or false.";
            }
            if (($look['default'] ?? false) === true) {
                $defaults++;
            }
            $values = $look['values'] ?? null;
            if (!is_array($values) || !$values || array_is_list($values)) {
                $errors[] = "{$name}: \"values\" must be an object with at least one field.";
                continue;
            }
            foreach ($values as $path => $value) {
                $error = self::valueError($schema, (string)$path, $value);
                if ($error !== null) {
                    $errors[] = "{$name}: {$error}";
                }
            }
        }
        if ($defaults !== 1) {
            $errors[] = "exactly one look must have \"default\": true ({$defaults} do).";
        }

        return $errors;
    }

    /** Why $value can't go in the field at $path, or null when it can. */
    public static function valueError(array $schema, string $path, mixed $value): ?string
    {
        $resolved = self::resolveField($schema, $path);
        if (isset($resolved['error'])) {
            return $resolved['error'];
        }
        $field = $resolved['field'];
        if ($field['type'] === 'colour') {
            $want = is_array($value) && count($value) === 1 ? ($value['colour'] ?? null) : null;

            return is_string($want) && preg_match(self::KEY_PATTERN, $want)
                ? null
                : "\"{$path}\" is a colour: the value must be {\"colour\": \"darkest\"}, \"lightest\" or a colour's slug.";
        }
        if ($field['type'] === 'lightswitch') {
            return is_bool($value) ? null : "\"{$path}\" is a lightswitch: the value must be true or false.";
        }
        $allowed = array_column($field['options'], 'value');
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            return "\"{$path}\": " . json_encode($value) . ' is not one of its options (' . implode(', ', $allowed) . ').';
        }

        return null;
    }

    /**
     * The style field at $path on the block (see the class comment for paths).
     *
     * @return array{field: array}|array{error: string} field: path, handle, name,
     *   type (dropdown|radioButtons|buttonGroup|lightswitch|colour), options [{value,label}], default
     */
    public static function resolveField(array $schema, string $path): array
    {
        $segments = explode('.', $path);
        $entryTypeUids = [(string)($schema['entryType'] ?? '')];

        foreach ($segments as $i => $segment) {
            $found = null;
            foreach ($entryTypeUids as $uid) {
                $found = self::layoutField($schema, $uid, $segment);
                if ($found) {
                    break;
                }
            }
            $where = $i === 0 ? 'the block' : '"' . implode('.', array_slice($segments, 0, $i)) . '"';
            if (!$found) {
                return ['error' => "\"{$path}\": {$where} has no field \"{$segment}\"."];
            }
            [$element, $item] = $found;
            $class = (string)($item['config']['type'] ?? '');
            $settings = ProjectConfigHelper::unpackAssociativeArray((array)($item['config']['settings'] ?? []));

            if ($i < count($segments) - 1) {
                if ($class !== self::MATRIX) {
                    return ['error' => "\"{$path}\": \"{$segment}\" is not a Matrix field, so it has no \"{$segments[$i + 1]}\"."];
                }
                $entryTypeUids = [];
                foreach ((array)($settings['entryTypes'] ?? []) as $entryType) {
                    $uid = is_array($entryType) ? ($entryType['uid'] ?? null) : $entryType;
                    if (is_string($uid)) {
                        $entryTypeUids[] = $uid;
                    }
                }
                continue;
            }

            $type = self::STYLE_TYPES[$class] ?? ($class === self::ENTRIES ? 'colour' : null);
            if ($type === null) {
                return ['error' => "\"{$path}\" is not a style field (" . ($class ?: 'unknown type') . '); looks set only dropdown, radio, button group, lightswitch and colour fields.'];
            }
            $options = [];
            $default = null;
            if ($type === 'lightswitch') {
                $default = (bool)($settings['default'] ?? false);
            } elseif ($type === 'colour') {
                // options come from the site's colour library, not the schema
            } else {
                foreach ((array)($settings['options'] ?? []) as $option) {
                    if (!is_array($option) || isset($option['optgroup']) || !array_key_exists('value', $option)) {
                        continue;
                    }
                    $options[] = ['value' => (string)$option['value'], 'label' => (string)($option['label'] ?? $option['value'])];
                    if (!empty($option['default'])) {
                        $default = (string)$option['value'];
                    }
                }
            }
            $label = $element['label'] ?? null;

            return ['field' => [
                'path' => $path,
                'handle' => $segment,
                'name' => is_string($label) && $label !== '' ? $label : (string)($item['config']['name'] ?? $segment),
                'type' => $type,
                'options' => $options,
                'default' => $default,
            ]];
        }

        return ['error' => "\"{$path}\": empty path."];
    }

    /**
     * The field layout element of entry type $entryTypeUid whose handle (the
     * layout's override, else the field's own) is $handle, with the field's
     * schema item.
     *
     * @return array{0: array, 1: array}|null
     */
    private static function layoutField(array $schema, string $entryTypeUid, string $handle): ?array
    {
        $entryType = self::entryTypeItem($schema, $entryTypeUid);
        if ($entryType === null) {
            return null;
        }
        $fields = [];
        foreach ($schema['items'] ?? [] as $item) {
            if (($item['kind'] ?? null) === 'fields' && isset($item['uid'])) {
                $fields[$item['uid']] = $item;
            }
        }
        foreach ((array)($entryType['config']['fieldLayouts'] ?? []) as $layout) {
            foreach ((array)($layout['tabs'] ?? []) as $tab) {
                foreach ((array)($tab['elements'] ?? []) as $element) {
                    $field = $fields[$element['fieldUid'] ?? ''] ?? null;
                    if ($field === null) {
                        continue;
                    }
                    $elementHandle = ($element['handle'] ?? null) ?: ($field['handle'] ?? null);
                    if ($elementHandle === $handle) {
                        return [$element, $field];
                    }
                }
            }
        }

        return null;
    }

    /**
     * The colour library entry a look's colour value picks for an Entries field
     * (entries of its sections that have a `colorcode`): the one with that slug,
     * else for "darkest" / "lightest" the lowest / highest luminance. Null when
     * the field isn't a colour library or nothing fits.
     */
    public static function colourId(\craft\fields\Entries $field, string $want, ?int $siteId = null): ?int
    {
        $sections = [];
        foreach (is_array($field->sources) ? $field->sources : [] as $source) {
            if (is_string($source) && str_starts_with($source, 'section:')) {
                $section = Craft::$app->getEntries()->getSectionByUid(substr($source, 8));
                if ($section) {
                    $sections[] = $section->handle;
                }
            }
        }
        $entries = $sections ? \craft\elements\Entry::find()->section($sections)->siteId($siteId)->status(null)->all() : [];
        if (!$entries || !$entries[0]->getFieldLayout()?->getFieldByHandle('colorcode')) {
            return null;
        }
        $best = null;
        $bestLuminance = null;
        foreach ($entries as $entry) {
            if ($entry->slug === $want) {
                return (int)$entry->id;
            }
            $luminance = self::luminance((string)$entry->getFieldValue('colorcode'));
            if ($luminance !== null && in_array($want, ['darkest', 'lightest'], true)
                && ($bestLuminance === null || ($want === 'darkest' ? $luminance < $bestLuminance : $luminance > $bestLuminance))) {
                [$best, $bestLuminance] = [(int)$entry->id, $luminance];
            }
        }

        return $best;
    }

    /** Relative luminance (WCAG) of #rgb / #rrggbb, 0 to 1; null for anything else. */
    public static function luminance(string $hex): ?float
    {
        $hex = ltrim(trim($hex), '#');
        if (preg_match('/^[0-9a-f]{3}$/i', $hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) {
            return null;
        }
        $channel = static function (string $part): float {
            $c = hexdec($part) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));
    }

    private static function entryTypeItem(array $schema, string $uid): ?array
    {
        foreach ($schema['items'] ?? [] as $item) {
            if (($item['kind'] ?? null) === 'entryTypes' && ($item['uid'] ?? null) === $uid) {
                return $item;
            }
        }

        return null;
    }

    /** Decoded JSON file, or null with an error added. */
    private static function readJson(string $file, array &$errors): mixed
    {
        if (!is_file($file)) {
            $errors[] = basename($file) . ' is missing.';
            return null;
        }
        try {
            return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $errors[] = basename($file) . ' is not valid JSON: ' . $e->getMessage();
            return null;
        }
    }
}
