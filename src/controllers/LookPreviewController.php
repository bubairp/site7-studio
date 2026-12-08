<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\services\blocks\LookPreview;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Block look preview (docs/62 §5), for screenshots:
 *
 *   /actions/site7-studio/look-preview?block=<package handle>&look=<look key>[&layout=sliderLayout1|2|3][&instance=<block id>]
 *
 * `instance` picks which real block of that type is shown (by default the
 * Block library's first one), e.g. a gallery with its own images.
 * One real block with the look's values set in memory (never saved), rendered
 * by the site's own templates. Dev Mode and admins only: anyone else gets a
 * 404 (not a login redirect), as does an unknown block or look.
 */
class LookPreviewController extends Controller
{
    /** Reachable logged out so it can answer 404 instead of redirecting to the login page */
    protected array|bool|int $allowAnonymous = ['index'];

    public function actionIndex(string $block = '', string $look = '', ?string $layout = null, ?int $instance = null): Response
    {
        if (!Craft::$app->getConfig()->getGeneral()->devMode || !Craft::$app->getUser()->getIsAdmin()) {
            throw new NotFoundHttpException();
        }

        $html = (new LookPreview())->render($block, $look, $layout, $instance);
        if ($html === null) {
            throw new NotFoundHttpException("No look '{$look}' for block '{$block}', or no instance of the block on this site.");
        }

        $response = $this->response;
        $response->format = Response::FORMAT_HTML;
        $response->getHeaders()->set('Cache-Control', 'no-store');
        $response->getHeaders()->set('X-Robots-Tag', 'noindex');
        $response->data = $html;

        return $response;
    }
}
