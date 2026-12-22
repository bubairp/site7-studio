<?php

namespace site7\studio\controllers;

use craft\web\Controller;
use site7\studio\services\library\LibraryUpdater;
use site7\studio\services\theme\ThemeOverrides;
use site7\studio\Site7Studio;
use yii\web\Response;

/**
 * Library updates (docs/53): newer versions of the Theme and designs from
 * Commerce24, and the base theme templates this site overrides that a
 * Theme update changed. Updating runs library/update as a background job
 * (CommandJobs) with the live job page.
 */
class UpdatesController extends Controller
{
    public function actionIndex(): Response
    {
        $updater = new LibraryUpdater();

        return $this->renderTemplate('site7-studio/updates/index', [
            // Every skipped version's release notes, not only the newest one's
            'libraryUpdates' => $updater->withReleaseNotes($updater->availableUpdates(true)),
            'authorSite' => LibraryUpdater::isAuthorSite(),
            // Overrides of base theme templates a theme update changed (docs/60 §3)
            'themeOverrides' => ThemeOverrides::forSite()->needsReview(),
        ]);
    }

    public function actionUpdateLibrary(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        $handles = array_values(array_filter((array)$this->request->getBodyParam('handles', [])));
        if (!$handles) {
            $this->setFailFlash('Select the packages to update.');
            return $this->redirect('site7-studio/update');
        }
        $id = Site7Studio::getInstance()->commandJobs->start(
            'Update ' . count($handles) . ' Library package' . (count($handles) === 1 ? '' : 's'),
            ['site7-studio/library/update', implode(',', $handles)],
            ['label' => 'Updates', 'url' => 'site7-studio/update']
        );

        return $this->redirect("site7-studio/jobs/{$id}");
    }
}
