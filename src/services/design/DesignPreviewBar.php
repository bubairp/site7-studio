<?php

namespace site7\studio\services\design;

use Craft;
use craft\events\TemplateEvent;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\web\View;
use site7\studio\assetbundles\DesignPreviewBundle;
use yii\base\Event;

/**
 * The bar on a page shown in a design through a signed preview link (DesignLoader, docs/60 §4c, docs/63):
 * "Previewing <name> · Activate · Exit". Added by the plugin to the rendered page, right after <body>, so no theme
 * template has it. It is a small pill fixed at the bottom left, so a header absolute or fixed at the top can't hide
 * it; on narrow screens it sits above Page Studio's launcher. Activate is for someone who may
 * activate designs and opens Site7 Studio → Appearance; Exit leaves the preview (?site7Design=exit).
 */
final class DesignPreviewBar
{
    private static bool $registered = false;

    public static function register(string $handle): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, function(TemplateEvent $event) {
            if ($event->templateMode === View::TEMPLATE_MODE_SITE) {
                Craft::$app->getView()->registerAssetBundle(DesignPreviewBundle::class);
            }
        });
        Event::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, function(TemplateEvent $event) use ($handle) {
            if ($event->templateMode !== View::TEMPLATE_MODE_SITE || !is_string($event->output)) {
                return;
            }
            $user = Craft::$app->getUser();
            $event->output = self::inject($event->output, self::html(
                self::name($handle),
                !$user->getIsGuest() && $user->checkPermission('manageDesigns') ? UrlHelper::cpUrl('site7-studio/appearance') : null,
                DesignLoader::exitUrl(Craft::$app->getRequest()->getUrl()),
            ));
        });
    }

    /** The design's name from its design.json, else its handle. */
    public static function name(string $handle): string
    {
        $meta = json_decode((string) @file_get_contents(DesignPaths::dir($handle) . '/' . DesignBuilder::META_FILE), true);
        $name = is_array($meta) && is_string($meta['name'] ?? null) ? trim($meta['name']) : '';

        return $name !== '' ? $name : $handle;
    }

    /** The bar's HTML. Pure. $activateUrl null: no Activate link. */
    public static function html(string $name, ?string $activateUrl, string $exitUrl): string
    {
        $t = fn (string $m, array $p = []) => Craft::t('site7-studio', $m, $p);
        $links = [];
        if ($activateUrl !== null) {
            $links[] = Html::a(Html::encode($t('Activate')), $activateUrl, ['class' => 'site7-design-preview__link']);
        }
        $links[] = Html::a(Html::encode($t('Exit')), $exitUrl, ['class' => 'site7-design-preview__link']);

        return '<div class="site7-design-preview" role="region" aria-label="' . Html::encode($t('Design preview')) . '">'
            . '<p class="site7-design-preview__text" role="status">'
            . $t('Previewing {name}', ['name' => '<strong>' . Html::encode($name) . '</strong>'])
            . '</p>'
            . '<p class="site7-design-preview__links">'
            . implode('<span class="site7-design-preview__sep" aria-hidden="true"> · </span>', $links)
            . '</p></div>';
    }

    /** $html put right after the page's <body …> tag (nothing changes without one). Pure. */
    public static function inject(string $page, string $html): string
    {
        if (str_contains($page, 'class="site7-design-preview"')) {
            return $page;
        }

        return preg_replace('/<body\b[^>]*>/i', '$0' . str_replace(['\\', '$'], ['\\\\', '\\$'], $html), $page, 1) ?? $page;
    }
}
