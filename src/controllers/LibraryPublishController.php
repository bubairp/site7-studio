<?php

namespace site7\studio\controllers;

use Craft;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\UploadedFile;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryLink;
use site7\studio\services\sections\LibraryMakers;
use site7\studio\services\sections\PackageCheck;
use site7\studio\services\sections\PackageVersion;
use site7\studio\services\sections\PackageWriter;
use site7\studio\services\sections\PackageZip;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Library → Add to library (docs/64): a Saved Section, Custom Card or Entry template goes to the library as a
 * package, from its Library box in the entry's sidebar. Only for the library team (LibraryMakers): an admin on the
 * .env list. The published entry goes, not a draft.
 */
class LibraryPublishController extends Controller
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

    /** The page: the package's handle, title, version, description and category. */
    public function actionIndex(int $entryId): Response
    {
        $entry = $this->entry($entryId);
        $state = LibraryLink::state($entry);
        $manifest = $state['package']['manifest'] ?? [];

        return $this->page($entry, $state, [
            'handle' => $state['handle'],
            'title' => (string) ($manifest['title'] ?? $entry->title),
            'version' => $state['package'] ? PackageVersion::next($state['version']) : '1.0.0',
            'description' => (string) ($manifest['description'] ?? ''),
            'category' => (string) ($manifest['category'] ?? ''),
        ], null);
    }

    /** Check (intent=check) shows what would go; Add (intent=save) checks, then writes it to the library folder. */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $entry = $this->entry((int) $request->getRequiredBodyParam('entryId'));
        $state = LibraryLink::state($entry);
        $values = [
            // A package already in the library keeps its handle
            'handle' => $state['package'] ? $state['handle'] : trim((string) $request->getBodyParam('handle', '')),
            'title' => trim((string) $request->getBodyParam('title', '')) ?: (string) $entry->title,
            'version' => trim((string) $request->getBodyParam('version', '')),
            'description' => trim((string) $request->getBodyParam('description', '')),
            'category' => trim((string) $request->getBodyParam('category', '')),
        ];
        $package = $state['package'] ?? LibraryFolder::find($state['type'], $values['handle']);
        if (!$state['package'] && $package) {
            // A new handle that another package has
            $check = ['errors' => [Craft::t('site7-studio', 'The library has a package “{handle}” already. Pick another handle.', ['handle' => $values['handle']])], 'warnings' => []];

            return $this->page($entry, $state, $values, $check);
        }

        $preview = $this->previewFile($entry, $state);
        $check = (new PackageCheck())->check($entry, $values['handle'], $values['version'], $package, $preview !== null);
        $intent = (string) $request->getBodyParam('intent');
        if ($intent === 'save' && !LibraryFolder::isRepo()) {
            $check['errors'][] = Craft::t('site7-studio', 'This site’s library folder is not the library repo. Download the package and import it on a team machine.');
        }
        if (!in_array($intent, ['save', 'download'], true) || $check['errors']) {
            return $this->page($entry, $state, $values, $check);
        }

        if ($intent === 'download') {
            // docs/64 §6: the package as a zip, for Library → Import package on a team machine
            try {
                $zipFile = (new PackageZip())->build($entry, $values['handle'], [
                    'title' => $values['title'],
                    'version' => $values['version'],
                    'description' => $values['description'],
                    'category' => $values['category'],
                ], $preview);
            } catch (\Throwable $e) {
                Craft::error('Library zip failed: ' . $e->getMessage(), __METHOD__);
                $check['errors'][] = Craft::t('site7-studio', 'The zip couldn’t be made: {message}', ['message' => $e->getMessage()]);

                return $this->page($entry, $state, $values, $check);
            }
            $data = (string) file_get_contents($zipFile);
            @unlink($zipFile);

            return $this->response->sendContentAsFile($data, $values['handle'] . '-' . $values['version'] . '.zip', ['mimeType' => 'application/zip']);
        }

        $dir = LibraryFolder::path() . '/' . LibraryFolder::TYPES[$state['type']];
        try {
            $manifest = (new PackageWriter())->write($entry, $dir, $values['handle'], [
                'title' => $values['title'],
                'version' => $values['version'],
                'description' => $values['description'],
                'category' => $values['category'],
            ]);
        } catch (\Throwable $e) {
            Craft::error('Add to library failed: ' . $e->getMessage(), __METHOD__);
            $check['errors'][] = Craft::t('site7-studio', 'It couldn’t be written to the library: {message}', ['message' => $e->getMessage()]);

            return $this->page($entry, $state, $values, $check);
        }
        // A preview made before it was in the library goes with it now
        $pending = $this->pendingFile($entry);
        if (is_file($pending)) {
            @rename($pending, $dir . '/' . $values['handle'] . '/' . LibraryFolder::PREVIEW);
        }

        Craft::$app->getSession()->setNotice(Craft::t('site7-studio', '“{title}” {version} is in the library.', ['title' => $manifest['title'], 'version' => $manifest['version']]));

        return $this->redirect($entry->getCpEditUrl());
    }

    /**
     * The preview picture (docs/64 §5): a screenshot the page made (Make preview) or one picked (Upload picture),
     * as an image file "preview". Made at most 800 px wide, WebP. In the library it is the package's preview.webp;
     * before that it waits in storage and goes with the package on Add.
     */
    public function actionPreview(): ?Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $entry = $this->entry((int) $request->getRequiredBodyParam('entryId'));
        $state = LibraryLink::state($entry);
        $file = UploadedFile::getInstanceByName('preview');
        $error = null;
        if (!$file || $file->getHasError()) {
            $error = Craft::t('site7-studio', 'No picture came.');
        } elseif ($file->size > self::MAX_PREVIEW || !in_array(strtolower((string) $file->getExtension()), ['webp', 'png', 'jpg', 'jpeg'], true)
            || !@getimagesize($file->tempName)) {
            $error = Craft::t('site7-studio', 'Pick a WebP, PNG or JPEG picture under 8 MB.');
        }
        if (!$error) {
            // Not into a library folder that is not the repo (a live site's copy): it waits for the zip
            $target = $state['package'] && LibraryFolder::isRepo() ? $state['package']['dir'] . '/' . LibraryFolder::PREVIEW : $this->pendingFile($entry);
            try {
                FileHelper::createDirectory(dirname($target));
                $image = Craft::$app->getImages()->loadImage($file->tempName);
                if ($image->getWidth() > self::PREVIEW_WIDTH) {
                    $image->scaleToFit(self::PREVIEW_WIDTH, null, false);
                }
                $image->setQuality(80);
                $image->saveAs($target);
            } catch (\Throwable $e) {
                Craft::error('Library preview: ' . $e->getMessage(), __METHOD__);
                $error = Craft::t('site7-studio', 'The picture couldn’t be saved: {message}', ['message' => $e->getMessage()]);
            }
        }

        if ($request->getAcceptsJson()) {
            return $error ? $this->asFailure($error) : $this->asSuccess(Craft::t('site7-studio', 'Preview saved.'), ['image' => $this->previewImageUrl($entry)]);
        }
        $error ? Craft::$app->getSession()->setError($error) : Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Preview saved.'));

        return $this->redirect(UrlHelper::cpUrl('site7-studio/library/add/' . $entry->id));
    }

    /** The preview picture: the package's, or the one waiting for Add. */
    public function actionPreviewImage(int $entryId): Response
    {
        $entry = $this->entry($entryId);
        $file = $this->previewFile($entry, LibraryLink::state($entry)) ?? throw new NotFoundHttpException();

        return $this->response->sendFile($file, 'preview.webp', ['inline' => true, 'mimeType' => 'image/webp'])
            ->setCacheHeaders(0);
    }

    private const PREVIEW_WIDTH = 800;
    private const MAX_PREVIEW = 8 * 1024 * 1024;

    /** Where a preview waits before the package is in the library. */
    private function pendingFile(Entry $entry): string
    {
        return Craft::$app->getPath()->getStoragePath() . '/site7-studio/library-previews/' . $entry->id . '.webp';
    }

    private function previewFile(Entry $entry, array $state): ?string
    {
        $pending = $this->pendingFile($entry);
        if (!$state['package'] || (!LibraryFolder::isRepo() && is_file($pending))) {
            return is_file($pending) ? $pending : null;
        }
        $file = $state['package']['dir'] . '/' . LibraryFolder::PREVIEW;

        return is_file($file) ? $file : null;
    }

    private function previewImageUrl(Entry $entry): ?string
    {
        $file = $this->previewFile($entry, LibraryLink::state($entry));

        return $file ? UrlHelper::cpUrl('site7-studio/library/preview-image/' . $entry->id, ['v' => filemtime($file)]) : null;
    }

    private function page(Entry $entry, array $state, array $values, ?array $check): Response
    {
        $this->view->registerAssetBundle(\site7\studio\assetbundles\LibraryPublishBundle::class);

        return $this->renderTemplate('site7-studio/library/publish', [
            'entry' => $entry,
            'state' => $state,
            'values' => $values,
            'check' => $check,
            'path' => LibraryFolder::path(),
            'isRepo' => LibraryFolder::isRepo(),
            'previewImage' => $this->previewImageUrl($entry),
            'previewPage' => UrlHelper::siteUrl('site7-studio-preview/' . $entry->id),
            // Drafts of it: the library gets the published version
            'hasDrafts' => Entry::find()->draftOf($entry)->status(null)->exists(),
        ], \craft\web\View::TEMPLATE_MODE_CP);
    }

    /** The published entry of one of the library's sections. */
    private function entry(int $id): Entry
    {
        $entry = Entry::find()->id($id)->status(null)->one();
        if (!$entry || LibraryLink::typeOf($entry) === null) {
            throw new NotFoundHttpException('No Saved Section, Custom Card or Entry template with that ID.');
        }

        return $entry;
    }
}
