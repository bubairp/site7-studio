<?php

namespace site7\studio\controllers;

use Craft;
use craft\elements\Entry;
use craft\web\Controller;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryLink;
use site7\studio\services\sections\LibraryMakers;
use site7\studio\services\sections\PackageCheck;
use site7\studio\services\sections\PackageVersion;
use site7\studio\services\sections\PackageWriter;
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

        $check = (new PackageCheck())->check($entry, $values['handle'], $values['version'], $package);
        if ($request->getBodyParam('intent') !== 'save' || $check['errors']) {
            return $this->page($entry, $state, $values, $check);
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

        Craft::$app->getSession()->setNotice(Craft::t('site7-studio', '“{title}” {version} is in the library.', ['title' => $manifest['title'], 'version' => $manifest['version']]));

        return $this->redirect($entry->getCpEditUrl());
    }

    private function page(Entry $entry, array $state, array $values, ?array $check): Response
    {
        return $this->renderTemplate('site7-studio/library/publish', [
            'entry' => $entry,
            'state' => $state,
            'values' => $values,
            'check' => $check,
            'path' => LibraryFolder::path(),
            // Drafts of it: the library gets the published version
            'hasDrafts' => Entry::find()->draftOf($entry)->status(null)->exists(),
        ]);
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
