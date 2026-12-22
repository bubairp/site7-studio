<?php

namespace site7\studio\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\UploadedFile;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryMakers;
use site7\studio\services\sections\PackageZip;
use yii\web\Response;

/**
 * Library → Import package (docs/64 §6): a package zip from Add to library on a live site goes into this site's
 * library folder (on a team machine: the library repo, then commit it). Only for the library team.
 */
class LibraryImportController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireAdmin(false);
        LibraryMakers::require();

        return true;
    }

    public function actionIndex(): Response
    {
        return $this->page(null);
    }

    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $file = UploadedFile::getInstanceByName('package');
        if (!$file || $file->getHasError() || strtolower((string) $file->getExtension()) !== 'zip') {
            return $this->page(Craft::t('site7-studio', 'Pick a package .zip.'));
        }
        if (!is_writable(LibraryFolder::path())) {
            return $this->page(Craft::t('site7-studio', 'The library folder cannot be written to: {path}', ['path' => LibraryFolder::path()]));
        }
        try {
            $result = (new PackageZip())->import($file->tempName, LibraryFolder::path());
        } catch (\RuntimeException $e) {
            return $this->page($e->getMessage());
        } catch (\Throwable $e) {
            Craft::error('Library import failed: ' . $e->getMessage(), __METHOD__);

            return $this->page(Craft::t('site7-studio', 'It could not be imported: {message}', ['message' => $e->getMessage()]));
        }

        Craft::$app->getSession()->setNotice(Craft::t('site7-studio', '“{title}” {version} is in the library.', ['title' => $result['title'], 'version' => $result['version']]));

        return $this->redirect(UrlHelper::cpUrl('site7-studio/sections', ['type' => $result['type'], 'q' => $result['title']]));
    }

    private function page(?string $error): Response
    {
        return $this->renderTemplate('site7-studio/library/import', [
            'error' => $error,
            'path' => LibraryFolder::path(),
            'isRepo' => LibraryFolder::isRepo(),
        ], \craft\web\View::TEMPLATE_MODE_CP);
    }
}
