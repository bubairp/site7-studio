<?php

namespace site7\studio\services\blocks;

use Craft;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\events\EagerLoadElementsEvent;
use craft\fields\Matrix;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\web\View;
use DateTime;
use site7\studio\Site7Studio;
use yii\base\Event;

/**
 * Renders one block with one look applied (docs/62 §5), for screenshots:
 * the first real instance of the block, its look values set IN MEMORY only
 * (nothing is ever saved), through the site's own renderer path
 * (_includes/matrix-container.twig -> _blocks/{handle}.twig, docs/13) inside
 * the site's _layouts/entry (CSS, JS, theme variables), without the header
 * and footer.
 *
 * Where the instance comes from:
 *  - a page builder block: the Block library page (the entry of the
 *    template-standard-pages-blocks package), else any page that has one;
 *  - heroBannerItem: the home page's Hero Banner Slider, rendered the way
 *    home.twig does (_includes/hero-banner/index), since that's where the
 *    item's style fields take effect. The page's Banner Layout is set to
 *    layout 1 unless ?layout= says otherwise (layout 3 is always dark, so
 *    "light" and "dark" would look the same).
 *
 * Nested values ("blockStyle.background.themeDark") go on the nested entries
 * (created in memory when the block has none), which are handed to the block
 * as its eager-loaded field value; matrix-container's own .with() would load
 * them again from the database, so that one eager-load is skipped for the
 * previewed block while it renders.
 */
class LookPreview
{
    /** The Library template package of the Block library page */
    public const BLOCK_LIBRARY_PACKAGE = 'template-standard-pages-blocks';
    public const BLOCK_LIBRARY_SLUG = 'blocks';

    public const HERO_ENTRY_TYPE = 'heroBannerItem';
    public const HERO_SECTION = 'home';
    public const HERO_FIELD = 'heroBannerSlider';
    public const HERO_LAYOUTS = ['sliderLayout1', 'sliderLayout2', 'sliderLayout3'];
    public const HERO_DEFAULT_LAYOUT = 'sliderLayout1';

    /**
     * The page shell: the site's entry layout (so blocks get what it sets up,
     * like generalEntry), no header/footer/extras. CONTENT is replaced by one
     * of the two contents below.
     */
    private const SHELL = <<<'TWIG'
{% extends "_layouts/entry" %}
{% block header %}{% endblock %}
{% block before_content %}{% endblock %}
{% block after_body_tag %}{% endblock %}
{% block footer %}{% endblock %}
{% block content %}CONTENT{% endblock %}
TWIG;

    private const BLOCK_CONTENT = '{% include "_includes/matrix-container" with { matrixContainer: lookBlocks, cache_key: "look-preview" } %}';
    private const HERO_CONTENT = '<div class="header-banner">{% include "_includes/hero-banner/index" with { heroBannerSliders: lookBlocks } %}</div>';

    private BlockLooks $looks;

    public function __construct(?BlockLooks $looks = null)
    {
        $this->looks = $looks ?? new BlockLooks();
    }

    /**
     * The preview's URL (a site action request), always in the /actions/ form:
     * UrlHelper::actionUrl() gives index.php?p= from the console, where Craft
     * can't tell whether the server hides the script name.
     */
    public static function url(string $block, string $look): string
    {
        $trigger = Craft::$app->getConfig()->getGeneral()->actionTrigger;

        return rtrim(UrlHelper::baseSiteUrl(), '/') . "/{$trigger}/site7-studio/look-preview?" . http_build_query(['block' => $block, 'look' => $look]);
    }

    /**
     * The preview page's HTML, or null when the block, the look or a real
     * instance of the block doesn't exist.
     */
    public function render(string $blockHandle, string $lookKey, ?string $heroLayout = null, ?int $instanceId = null): ?string
    {
        $look = $this->looks->look($blockHandle, $lookKey);
        $entryType = $look ? $this->looks->entryTypeHandle($blockHandle) : null;
        $instance = $entryType ? $this->findInstance($entryType, $instanceId) : null;
        if ($instance === null) {
            return null;
        }
        [$owner, $block] = $instance;
        $isHero = $entryType === self::HERO_ENTRY_TYPE;

        $overridden = [];
        foreach ($look['values'] as $path => $value) {
            $this->applyPath($block, explode('.', (string)$path), $value, $overridden);
        }
        if ($isHero) {
            $owner->setFieldValue('bannerLayout', in_array($heroLayout, self::HERO_LAYOUTS, true) ? $heroLayout : self::HERO_DEFAULT_LAYOUT);
        }

        // Never read or write the template caches with in-memory values
        Craft::$app->getConfig()->getGeneral()->enableTemplateCaching = false;

        $guard = function(EagerLoadElementsEvent $event) use ($block, $overridden) {
            if ($overridden && in_array($block, $event->elements, true)) {
                $event->with = array_values(array_filter($event->with, fn($plan) => !in_array($plan->alias ?? $plan->handle, $overridden, true)));
            }
        };
        Event::on(Elements::class, Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, $guard);
        try {
            return $this->renderPage($isHero ? self::HERO_CONTENT : self::BLOCK_CONTENT, [
                'entry' => $owner,
                'lookBlocks' => $isHero ? [$block] : ElementCollection::make([$block]),
            ]);
        } finally {
            Event::off(Elements::class, Elements::EVENT_BEFORE_EAGER_LOAD_ELEMENTS, $guard);
        }
    }

    /**
     * The first real instance of a block: [owner page, block entry], or null.
     * With $instanceId, that block (when it is of this type), else null.
     *
     * @return array{0: Entry, 1: Entry}|null
     */
    public function findInstance(string $entryTypeHandle, ?int $instanceId = null): ?array
    {
        if ($instanceId !== null) {
            $block = Entry::find()->id($instanceId)->type($entryTypeHandle)->one();
            $owner = $block?->getOwner();

            return $block && $owner instanceof Entry ? [$owner, $block] : null;
        }

        if ($entryTypeHandle === self::HERO_ENTRY_TYPE) {
            $home = Entry::find()->section(self::HERO_SECTION)->one();
            $slides = $home?->getFieldValue(self::HERO_FIELD);
            $item = $slides instanceof ElementQueryInterface ? (clone $slides)->type($entryTypeHandle)->one() : null;
            if ($item) {
                return [$home, $item];
            }
        }

        $fieldId = Site7Studio::getInstance()->getSettings()->getMatrixFieldId()
            ?? Craft::$app->getFields()->getFieldByHandle('matrixContent')?->id;
        if (!$fieldId) {
            return null;
        }

        $library = $this->blockLibraryPage();
        $block = $library ? Entry::find()->ownerId($library->id)->fieldId($fieldId)->type($entryTypeHandle)->one() : null;
        $block ??= Entry::find()->fieldId($fieldId)->type($entryTypeHandle)->one();
        $owner = $block?->getOwner();

        return $block && $owner instanceof Entry ? [$owner, $block] : null;
    }

    /** The Block library page: its Library package's entry UID, else its slug. */
    private function blockLibraryPage(): ?Entry
    {
        $file = $this->looks->packagesPath() . '/' . self::BLOCK_LIBRARY_PACKAGE . '/template.json';
        $uid = is_file($file) ? (json_decode((string)file_get_contents($file), true)['entryUid'] ?? null) : null;
        $page = is_string($uid) ? Entry::find()->uid($uid)->one() : null;

        return $page ?? Entry::find()->slug(self::BLOCK_LIBRARY_SLUG)->one();
    }

    /**
     * Sets $value at $segments on $entry, in memory. Through a nested Matrix
     * field, on each of its entries whose layout has the next field (one is
     * created, unsaved, when there are none).
     *
     * @param string[] $overridden handles of $entry's Matrix fields given in-memory entries
     */
    private function applyPath(Entry $entry, array $segments, mixed $value, array &$overridden): void
    {
        $handle = array_shift($segments);
        if (!$segments) {
            $want = is_array($value) ? ($value['colour'] ?? null) : null;
            if (is_string($want)) {
                // a colour of the colour library, by slug or darkest / lightest
                $field = $entry->getFieldLayout()?->getFieldByHandle($handle);
                $id = $field instanceof \craft\fields\Entries ? BlockLooks::colourId($field, $want, $entry->siteId) : null;
                $value = $id !== null ? [$id] : [];
            }
            $entry->setFieldValue($handle, $value);
            return;
        }

        $nestedOverridden = [];
        foreach ($this->nestedEntries($entry, $handle, $segments[0], $overridden) as $nested) {
            if ($nested->getFieldLayout()?->getFieldByHandle($segments[0])) {
                $this->applyPath($nested, $segments, $value, $nestedOverridden);
            }
        }
    }

    /**
     * $entry's entries in Matrix field $handle, made its eager-loaded value so
     * the template gets these objects (with their in-memory values) back.
     *
     * @return Entry[]
     */
    private function nestedEntries(Entry $entry, string $handle, string $nextHandle, array &$overridden): array
    {
        if (in_array($handle, $overridden, true)) {
            return $entry->getEagerLoadedElements($handle)?->all() ?? [];
        }
        $field = $entry->getFieldLayout()?->getFieldByHandle($handle);
        if (!$field instanceof Matrix) {
            return [];
        }

        $value = $entry->getFieldValue($handle);
        $nested = $value instanceof ElementQueryInterface ? $value->all() : (is_iterable($value) ? [...$value] : []);
        if (!$nested) {
            foreach ($field->getEntryTypes() as $type) {
                if ($type->getFieldLayout()->getFieldByHandle($nextHandle)) {
                    $new = new Entry([
                        'typeId' => $type->id,
                        'fieldId' => $field->id,
                        'siteId' => $entry->siteId,
                        'enabled' => true,
                    ]);
                    $new->setOwner($entry);
                    $new->dateCreated = $new->dateUpdated = new DateTime();
                    $nested = [$new];
                    break;
                }
            }
        }

        $entry->setEagerLoadedElements($handle, $nested, new EagerLoadPlan(['handle' => $handle, 'alias' => $handle, 'all' => true]));
        $overridden[] = $handle;

        return $nested;
    }

    /** $content inside the page shell, as a full page (head/body assets included). */
    private function renderPage(string $content, array $variables): string
    {
        $view = Craft::$app->getView();
        $oldMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

        ob_start();
        ob_implicit_flush(false);
        try {
            $view->beginPage();
            echo $view->renderString(str_replace('CONTENT', $content, self::SHELL), $variables, View::TEMPLATE_MODE_SITE);
            $view->endPage();

            return (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $view->setTemplateMode($oldMode);
        }
    }
}
