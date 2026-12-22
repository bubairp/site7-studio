<?php

namespace site7\studio\services\sections;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\fields\Link;
use craft\fields\Matrix;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * Exports a builder section (a Container, or a Saved Section / Custom Card / Entry template entry) as a library package
 * (Site7 Engine docs/28 §4): a folder with manifest.json, content.json and images/.
 *
 * content.json is the entry tree with every value made portable, so it can be installed on any site:
 * pictures are copied into the package (at most 1600 px wide, WebP where the server can), related entries
 * become section + slug, links to this site become "#", forms become their name, and CKEditor's
 * {entry:…}/{asset:…} references are taken out.
 */
final class PackageWriter
{
    public const FORMAT = 1;
    private const MAX_WIDTH = 1600;
    /** Files other than pictures (videos) bigger than this stay out of the package. */
    private const MAX_FILE = 2 * 1024 * 1024;

    /** @var array<string, array{file: string, title: string, alt: string}> picture file => info */
    private array $images = [];
    /** @var array<string, true> element types used */
    private array $elements = [];
    /** @var array<string, true> packages this one needs (a Custom Card or Saved Section it points to) */
    private array $requires = [];
    /** @var array<string, true> big files left out (the editor adds their own) */
    private array $leftOut = [];
    private string $dir = '';
    /** Fingerprint mode: nothing is written or copied, a picture is its asset and when it last changed */
    private bool $dry = false;

    /**
     * What the entry holds now, as a short hash (docs/64 §4): its rows and own fields as the package would have
     * them, pictures as asset + last change. Written in manifest.json ("fingerprint"), so the Library box can say
     * when the entry changed after it went to the library. Its title is not in it (the package may have its own).
     */
    public function fingerprint(Entry $root): string
    {
        $this->dry = true;
        $this->images = $this->elements = $this->requires = $this->leftOut = [];
        try {
            $content = $this->content($root, null);
        } finally {
            $this->dry = false;
        }
        unset($content['title']);

        return substr(sha1(Json::encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * @param Entry $root a Container (builderContainer) or an entry of the builderSaved / customCards / entryTemplates sections
     * @return array the manifest written
     */
    public function write(Entry $root, string $dir, string $handle, array $meta = []): array
    {
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $handle)) {
            throw new \InvalidArgumentException("Package handle \"$handle\" must be kebab-case.");
        }
        $fingerprint = (new self())->fingerprint($root);
        $this->dir = rtrim($dir, '/') . '/' . $handle;
        // Where Agent 7 may use it (fits: written by the library repo's tools/fits.php, or by hand): kept on a new export
        $fits = null;
        if (is_file($this->dir . '/manifest.json')) {
            try {
                $fits = Json::decode((string) file_get_contents($this->dir . '/manifest.json'))['fits'] ?? null;
            } catch (\Throwable) {
            }
        }
        // The preview screenshot is kept too: make it again when the package looks different
        $preview = $this->dir . '/' . LibraryFolder::PREVIEW;
        $previewData = is_file($preview) ? file_get_contents($preview) : null;
        FileHelper::removeDirectory($this->dir);
        FileHelper::createDirectory($this->dir . '/images');
        if ($previewData !== null && $previewData !== false) {
            file_put_contents($preview, $previewData);
        }
        $this->images = $this->elements = $this->requires = $this->leftOut = [];

        $type = self::typeOf($root);
        $content = $this->content($root, $meta['title'] ?? null);

        $manifest = [
            'format' => self::FORMAT,
            'handle' => $handle,
            'type' => $type,
            'version' => $meta['version'] ?? '1.0.0',
            'title' => $content['title'],
            'description' => $meta['description'] ?? '',
            'category' => $meta['category'] ?? '',
            'elements' => array_values(array_keys($this->elements)),
            'requires' => array_values(array_keys($this->requires)),
            'images' => array_values($this->images),
            'leftOut' => array_values(array_keys($this->leftOut)),
            'source' => ['uid' => (string) $root->getCanonicalUid(), 'site' => Craft::$app->getSites()->getPrimarySite()->getBaseUrl()],
            'fingerprint' => $fingerprint,
        ];
        $fits = $meta['fits'] ?? $fits;
        if (is_array($fits)) {
            $manifest['fits'] = $fits;
        }
        sort($manifest['elements']);
        file_put_contents($this->dir . '/content.json', Json::encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        file_put_contents($this->dir . '/manifest.json', Json::encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return $manifest;
    }

    /** The package type of an entry: by its section (a Container on a page: a section). */
    public static function typeOf(Entry $root): string
    {
        return array_search($root->getSection()?->handle, LibraryFolder::INSTALL_SECTIONS, true) ?: 'section';
    }

    /** content.json: the title, the root's own fields (a card's, a template's) and its rows. */
    private function content(Entry $root, ?string $title): array
    {
        $section = $root->getSection()?->handle;
        $type = self::typeOf($root);
        $rowField = LibraryFolder::ROW_FIELDS[$type];
        // A Saved Section / Custom Card / Entry template: its rows; a Container on a page: itself
        $rows = $section ? $this->children($root, $rowField) : [$root];

        return [
            'format' => self::FORMAT,
            'title' => $title ?? (string) $root->title,
            // A card's own fields, an Entry template's "Template for"
            'fields' => $section && $type !== 'section' ? $this->fields($root, [$rowField]) : [],
            'rows' => array_map(fn (Entry $row) => $this->node($row, 0), $rows),
        ];
    }

    /** One entry of the tree: its type, title, portable field values and nested entries. */
    private function node(Entry $entry, int $depth): array
    {
        $type = $entry->getType();
        if (str_starts_with($type->handle, 'el')) {
            $this->elements[$type->handle] = true;
        }
        $node = ['type' => $type->handle, 'enabled' => (bool) $entry->enabled];
        if ($type->hasTitleField) {
            $node['title'] = (string) $entry->title;
        }
        $node['fields'] = $this->fields($entry, []);
        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof Matrix && $depth < 6) {
                $kids = array_map(fn (Entry $c) => $this->node($c, $depth + 1), $this->children($entry, $field->handle));
                if ($kids) {
                    $node['children'][$field->handle] = $kids;
                }
            }
        }

        return $node;
    }

    /** The entry's non-Matrix field values, made portable. */
    private function fields(Entry $entry, array $skip): array
    {
        $out = [];
        foreach ($entry->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof Matrix || in_array($field->handle, $skip, true)) {
                continue;
            }
            try {
                $value = $this->value($field, $entry);
            } catch (\Throwable $e) {
                Craft::warning("Library export: field {$field->handle} skipped: " . $e->getMessage(), __METHOD__);
                continue;
            }
            if ($value !== null && $value !== [] && $value !== '') {
                $out[$field->handle] = $value;
            }
        }

        return $out;
    }

    private function value(FieldInterface $field, Entry $entry): mixed
    {
        $raw = $entry->getFieldValue($field->handle);

        if ($field instanceof Assets) {
            return array_values(array_filter(array_map(fn (Asset $a) => $this->image($a), $raw->status(null)->all())));
        }
        if ($field instanceof Entries) {
            $refs = [];
            foreach ($raw->status(null)->all() as $related) {
                $section = $related->getSection()?->handle;
                $refs[] = ['section' => $section, 'slug' => $related->slug, 'title' => (string) $related->title];
                if (in_array($section, ['customCards', 'builderSaved'], true) && $related->slug) {
                    $this->requires[$related->slug] = true;
                }
            }

            return $refs;
        }
        if ($field instanceof Link) {
            $data = $field->serializeValue($raw, $entry);
            if (!is_array($data)) {
                return null;
            }
            $external = ($data['type'] ?? '') === 'url' && preg_match('#^https?://#', (string) ($data['value'] ?? ''))
                && !str_starts_with((string) $data['value'], rtrim((string) Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/'));
            if (!$external && !in_array($data['type'] ?? '', ['email', 'tel', 'phone'], true)) {
                // A page, asset or address on this site means nothing elsewhere: the link waits to be pointed
                $data = array_intersect_key($data, array_flip(['label', 'target'])) + ['type' => 'url', 'value' => '#'];
            }

            return $data;
        }
        if ($field instanceof \wheelform\fields\FormField) {
            return $raw && isset($raw->id) ? ['form' => (string) (\wheelform\db\Form::findOne($raw->id)?->name ?? '')] : null;
        }

        $value = $field->serializeValue($raw, $entry);
        if ($field instanceof \craft\ckeditor\Field && is_string($value)) {
            // {entry:12@1:url||https://…} → #, an <img> of {asset:…} goes
            $value = preg_replace('/<img[^>]*\{asset:[^>]*>/i', '', $value);
            $value = preg_replace('/\{(entry|asset|category):[^}]*\}/', '#', $value);
        }

        return $value;
    }

    /** Copies a picture into images/ (once per file) and returns its reference. */
    private function image(Asset $asset): ?array
    {
        if ($this->dry) {
            return ['asset' => (string) $asset->uid, 'changed' => $asset->dateModified?->getTimestamp(), 'alt' => (string) ($asset->alt ?? '')];
        }
        if ($asset->kind !== Asset::KIND_IMAGE && (int) $asset->size > self::MAX_FILE) {
            // A big video is not shipped: the editor adds their own
            $this->leftOut[(string) $asset->filename] = true;

            return null;
        }
        $source = $asset->getCopyOfFile();
        $hash = sha1_file($source) ?: StringHelper::randomString(12);
        $name = substr($hash, 0, 16);
        if (!isset($this->images[$name])) {
            $file = $this->shrink($source, $name, strtolower((string) $asset->getExtension()), $asset->kind === Asset::KIND_IMAGE);
            $this->images[$name] = ['file' => $file, 'title' => (string) $asset->title, 'alt' => (string) ($asset->alt ?? ''), 'credit' => ''];
        }
        @unlink($source);

        return ['file' => $this->images[$name]['file'], 'alt' => $this->images[$name]['alt'], 'title' => $this->images[$name]['title']];
    }

    /** At most MAX_WIDTH wide, WebP when the image library can; anything else is copied as it is. */
    private function shrink(string $source, string $name, string $ext, bool $isImage): string
    {
        if ($isImage && !in_array($ext, ['svg', 'gif'], true)) {
            try {
                $image = Craft::$app->getImages()->loadImage($source);
                if ($image->getWidth() > self::MAX_WIDTH) {
                    $image->scaleToFit(self::MAX_WIDTH, null, false);
                }
                $file = "images/$name.webp";
                $image->setQuality(80);
                $image->saveAs($this->dir . '/' . $file);
                if (is_file($this->dir . '/' . $file) && filesize($this->dir . '/' . $file) > 0) {
                    return $file;
                }
            } catch (\Throwable $e) {
                Craft::warning("Library export: picture kept as it was: " . $e->getMessage(), __METHOD__);
            }
        }
        $file = "images/$name.$ext";
        copy($source, $this->dir . '/' . $file);

        return $file;
    }

    /** @return Entry[] the entry's nested entries in a Matrix field, in order, disabled ones too */
    private function children(Entry $entry, string $fieldHandle): array
    {
        $value = $entry->getFieldValue($fieldHandle);

        return $value instanceof \craft\elements\db\EntryQuery ? $value->status(null)->all() : (is_iterable($value) ? iterator_to_array($value) : []);
    }
}
