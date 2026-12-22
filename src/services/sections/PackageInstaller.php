<?php

namespace site7\studio\services\sections;

use Craft;
use craft\base\FieldInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\fields\Assets;
use craft\fields\Entries;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\models\EntryType;
use craft\models\VolumeFolder;
use site7\studio\services\elements\ElementSwitch;

/**
 * Installs a library package (PackageWriter's folder) on this site (Site7 Engine docs/28 §4): a section becomes
 * a Saved Section entry, a card a Custom Card entry, a template an Entry template (switched off). Pictures go to the "Library" folder of the first volume, once
 * each (same file, same asset); related entries are found by section + slug, forms by name. What can't be found
 * is left empty and listed in the result's to-do. Each install makes a new entry; nothing on the site is changed.
 */
final class PackageInstaller
{
    public const FOLDER = 'Library';

    private string $dir = '';
    private int $n = 0;
    /** Links that point nowhere yet ("#") */
    private int $links = 0;
    /** @var string[] */
    private array $todo = [];
    /** @var array<string, int> package picture file => asset id */
    private array $assets = [];
    private ?VolumeFolder $folder = null;

    /** What stops the install: element types this site lacks, and elements switched off. */
    public function check(string $dir): array
    {
        $manifest = $this->manifest($dir);
        $missing = [];
        $off = [];
        $features = [];
        foreach ($manifest['elements'] ?? [] as $handle) {
            if (!Craft::$app->getEntries()->getEntryTypeByHandle($handle)) {
                $missing[] = $handle;
            } elseif (in_array($handle, ElementSwitch::off(), true)) {
                $off[] = $handle;
            } elseif ($feature = \site7\studio\services\features\FeatureElements::missingFeature((string) $handle)) {
                // docs/65 §4: its element needs a site feature this site hasn't installed
                $features[$feature] = ucwords(str_replace('-', ' ', $feature));
            }
        }

        return ['manifest' => $manifest, 'missing' => $missing, 'off' => $off, 'features' => array_values($features)];
    }

    /**
     * @param Entry|null $into Update (docs/64 §7): the installed entry gets the package's content in place of its
     *                         own (same entry, so pages that use it show the new one; on/off is kept)
     * @return array{entry: Entry, todo: string[]}
     * @throws \RuntimeException when an element is missing or off, or the entry can't be saved
     */
    public function install(string $dir, ?Entry $into = null): array
    {
        $check = $this->check($dir);
        if ($check['missing']) {
            throw new \RuntimeException('This site’s theme has no ' . implode(', ', $check['missing']) . ': update the theme first.');
        }
        if ($check['off']) {
            throw new \RuntimeException('Switched off in Elements: ' . implode(', ', $check['off']) . '. Switch them on to install this package.');
        }
        if ($check['features']) {
            throw new \RuntimeException('It needs ' . implode(', ', $check['features']) . ': install it first (Library → Features).');
        }
        $manifest = $check['manifest'];
        $this->dir = rtrim($dir, '/');
        $this->n = $this->links = 0;
        $this->todo = [];
        $this->assets = [];
        $content = Json::decode((string) file_get_contents($this->dir . '/content.json'));

        $kind = (string) ($manifest['type'] ?? 'section');
        if (!isset(LibraryFolder::INSTALL_SECTIONS[$kind])) {
            throw new \RuntimeException("Unknown package type “{$kind}”.");
        }
        $sectionHandle = LibraryFolder::INSTALL_SECTIONS[$kind];
        $section = Craft::$app->getEntries()->getSectionByHandle($sectionHandle)
            ?? throw new \RuntimeException("This site has no $sectionHandle section.");
        $type = $section->getEntryTypes()[0];
        $handle = (string) ($manifest['handle'] ?? '');

        if ($into !== null) {
            if ((int) $into->sectionId !== (int) $section->id || $into->getIsDraft() || $into->getIsRevision()) {
                throw new \RuntimeException('That entry is not where this package installs.');
            }
            $entry = $into;
            $type = $entry->getType();
        } else {
            $entry = new Entry();
            $entry->sectionId = $section->id;
            $entry->typeId = $type->id;
            $entry->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        }
        $entry->title = (string) ($content['title'] ?? $manifest['title'] ?? $manifest['handle']);
        // The slug is the package handle: that is how the Library knows it is installed
        if ($into === null && LibraryFolder::validHandle($handle)) {
            if (LibraryFolder::installed($kind, $handle)) {
                throw new \RuntimeException("“{$entry->title}” is installed already.");
            }
            $entry->slug = $handle;
        }
        $values = $this->values($type, $content['fields'] ?? []);
        $values[LibraryFolder::ROW_FIELDS[$kind]] = $this->list($content['rows'] ?? []);
        $entry->setFieldValues($values);
        if ($kind === 'template' && $into !== null) {
            // An update keeps it on or off
            $for = (string) ($content['fields']['templateFor'] ?? '');
            if ($for !== '' && !Craft::$app->getEntries()->getSectionByHandle($for)) {
                $this->todo[] = "This site has no “{$for}” section yet: the template waits for it.";
            }
        } elseif ($kind === 'template') {
            // Off until someone checks it: an Entry template that is on is used for every entry of its kind
            $entry->enabled = false;
            $for = (string) ($content['fields']['templateFor'] ?? '');
            if ($for !== '' && !Craft::$app->getEntries()->getSectionByHandle($for)) {
                $this->todo[] = "This site has no “{$for}” section yet: the template waits for it.";
            }
            $this->todo[] = 'It is installed switched off: check it, then switch it on.';
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            if (!Craft::$app->getElements()->saveElement($entry)) {
                throw new \RuntimeException('Couldn’t save the entry: ' . implode(' ', $entry->getFirstErrors()));
            }
            // docs/64 §7: which package and version it is now, and how it looks now (to tell later changes)
            if (LibraryFolder::validHandle($handle) && PackageVersion::valid((string) ($manifest['version'] ?? ''))) {
                $saved = Entry::find()->id($entry->id)->status(null)->one() ?? $entry;
                LibraryInstalls::record($saved, $kind, $handle, (string) $manifest['version'], (new PackageWriter())->fingerprint($saved));
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        }

        if ($this->links) {
            $this->todo[] = $this->links === 1 ? '1 link points nowhere yet: set where it goes.' : "{$this->links} links point nowhere yet: set where they go.";
        }

        return ['entry' => $entry, 'todo' => array_values(array_unique($this->todo))];
    }

    /**
     * A package's rows as the value of a page's builder field (Containers), without saving
     * anything but its pictures (in the Library folder, as install does). For previews:
     * a scratch page shows the package the way a page would.
     */
    public function rowValues(string $dir): array
    {
        $this->dir = rtrim($dir, '/');
        $this->n = $this->links = 0;
        $this->todo = [];
        $this->assets = [];
        $content = Json::decode((string) file_get_contents($this->dir . '/content.json'));

        return $this->list($content['rows'] ?? []);
    }

    private function manifest(string $dir): array
    {
        $file = rtrim($dir, '/') . '/manifest.json';
        if (!is_file($file)) {
            throw new \RuntimeException("No manifest.json in $dir.");
        }

        return Json::decode((string) file_get_contents($file));
    }

    /** Nodes as a Matrix field's value: new entries in order. */
    private function list(array $nodes): array
    {
        $order = [];
        $entries = [];
        foreach ($nodes as $node) {
            $key = 'new' . (++$this->n);
            $order[] = $key;
            $entries[$key] = $this->entryData($node);
        }

        return ['sortOrder' => $order, 'entries' => $entries];
    }

    private function entryData(array $node): array
    {
        $type = Craft::$app->getEntries()->getEntryTypeByHandle((string) ($node['type'] ?? ''))
            ?? throw new \RuntimeException('Unknown entry type ' . ($node['type'] ?? '?'));
        $data = ['type' => $type->handle, 'enabled' => (bool) ($node['enabled'] ?? true), 'fields' => $this->values($type, $node['fields'] ?? [])];
        if (isset($node['title'])) {
            $data['title'] = (string) $node['title'];
        }
        foreach ($node['children'] ?? [] as $fieldHandle => $kids) {
            $data['fields'][$fieldHandle] = $this->list($kids);
        }

        return $data;
    }

    /** The package's portable values as this site's field values. */
    private function values(EntryType $type, array $values): array
    {
        $fields = [];
        foreach ($type->getFieldLayout()->getCustomFields() as $field) {
            $fields[$field->handle] = $field;
        }
        $out = [];
        foreach ($values as $handle => $value) {
            $field = $fields[$handle] ?? null;
            if (!$field) {
                continue;
            }
            $out[$handle] = $this->value($field, $value);
        }

        return $out;
    }

    private function value(FieldInterface $field, mixed $value): mixed
    {
        if ($field instanceof Assets) {
            return array_values(array_filter(array_map(fn ($ref) => $this->asset((array) $ref), (array) $value)));
        }
        if ($field instanceof Entries) {
            $ids = [];
            foreach ((array) $value as $ref) {
                $found = Entry::find()->section($ref['section'] ?? null)->slug($ref['slug'] ?? null)->status(null)->one();
                if ($found) {
                    $ids[] = $found->id;
                } else {
                    $this->todo[] = sprintf('“%s” (%s) is not on this site: pick one in %s.', $ref['title'] ?? $ref['slug'] ?? '?', $ref['section'] ?? '?', $field->name);
                }
            }

            return $ids;
        }
        if ($field instanceof \wheelform\fields\FormField) {
            $name = is_array($value) ? (string) ($value['form'] ?? '') : '';
            $form = $name !== '' ? \wheelform\db\Form::find()->where(['name' => $name])->one() : null;
            if (!$form) {
                $form = \wheelform\db\Form::find()->orderBy(['id' => SORT_ASC])->one();
                $this->todo[] = $form
                    ? sprintf('The form “%s” is not on this site: “%s” is used; check it.', $name, $form->name)
                    : sprintf('The form “%s” is not on this site: pick a form.', $name);
            }

            return $form?->id;
        }
        if ($field instanceof \craft\fields\Link && is_array($value) && ($value['value'] ?? '') === '#') {
            $this->links++;
        }

        return $value;
    }

    /** The asset for a package picture: the Library folder's copy when there is one, else a new one. */
    private function asset(array $ref): ?int
    {
        $file = (string) ($ref['file'] ?? '');
        if ($file === '' || !is_file($this->dir . '/' . $file)) {
            return null;
        }
        if (isset($this->assets[$file])) {
            return $this->assets[$file];
        }
        $folder = $this->folder();
        $name = basename($file);
        $existing = Asset::find()->folderId($folder->id)->filename($name)->one();
        if ($existing) {
            return $this->assets[$file] = $existing->id;
        }

        $temp = Craft::$app->getPath()->getTempPath() . '/' . uniqid('lib', true) . '-' . $name;
        copy($this->dir . '/' . $file, $temp);
        $asset = new Asset();
        $asset->tempFilePath = $temp;
        $asset->setFilename($name);
        $asset->newFolderId = $folder->id;
        $asset->setVolumeId($folder->volumeId);
        $asset->avoidFilenameConflicts = true;
        $asset->title = ($ref['title'] ?? '') !== '' ? $ref['title'] : null;
        if (($ref['alt'] ?? '') !== '') {
            $asset->alt = $ref['alt'];
        }
        $asset->setScenario(Asset::SCENARIO_CREATE);
        if (!Craft::$app->getElements()->saveElement($asset)) {
            $this->todo[] = "A picture ($name) couldn’t be added: " . implode(' ', $asset->getFirstErrors());
            FileHelper::unlink($temp);

            return null;
        }

        return $this->assets[$file] = $asset->id;
    }

    private function folder(): VolumeFolder
    {
        if ($this->folder) {
            return $this->folder;
        }
        $volume = Craft::$app->getVolumes()->getAllVolumes()[0] ?? throw new \RuntimeException('This site has no asset volume.');

        return $this->folder = Craft::$app->getAssets()->ensureFolderByFullPathAndVolume(self::FOLDER, $volume);
    }
}
