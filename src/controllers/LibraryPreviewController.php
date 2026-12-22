<?php

namespace site7\studio\controllers;

use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use craft\web\View;
use site7\studio\services\sections\LibraryLink;
use site7\studio\services\sections\LibraryMakers;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The page a library preview picture is taken from (docs/64 §5), on the site, for the library team only:
 * a Custom Card's or Entry template's own page, or a Saved Section on an empty page. Disabled ones show too (Entry
 * templates are switched off). It doesn't set the matched element, so Page Studio's editing bar stays away.
 */
class LibraryPreviewController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    public function actionShow(int $entryId): Response
    {
        $this->requireLogin();
        LibraryMakers::require();
        $entry = Entry::find()->id($entryId)->status(null)->one();
        $type = $entry ? LibraryLink::typeOf($entry) : null;
        if (!$type) {
            throw new NotFoundHttpException();
        }
        $this->response->getHeaders()->set('X-Robots-Tag', 'none');
        $this->response->getHeaders()->set('Cache-Control', 'no-store');

        if ($type === 'section') {
            return $this->renderTemplate('site7-studio-site/section-preview', ['entry' => $entry, 'saved' => $entry], View::TEMPLATE_MODE_SITE);
        }
        $template = $entry->getSection()?->getSiteSettings()[$entry->siteId]?->template ?? null;
        if (!$template) {
            throw new NotFoundHttpException();
        }

        return $this->renderTemplate($template, ['entry' => $entry], View::TEMPLATE_MODE_SITE);
    }
}
