<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureInstaller;
use site7\studio\services\features\FeatureUninstaller;
use site7\studio\services\features\FeatureUpdater;
use site7\studio\services\library\LibraryUpdater;
use site7\studio\Site7Studio;
use site7\studio\services\features\FeatureStatus;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryMakers;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Library → Features (docs/65): the site features in the library, whether this site has them, Install (§3),
 * Update (§5) and Uninstall (§6).
 */
class FeaturesController extends Controller
{
    public function actionIndex(): Response
    {
        $this->view->registerAssetBundle(\site7\studio\assetbundles\LibraryBundle::class);
        $q = trim((string) Craft::$app->getRequest()->getQueryParam('q', ''));
        $features = FeatureCatalog::all();
        $titles = array_column(array_map(fn ($f) => ['h' => $f['handle'], 't' => (string) ($f['manifest']['title'] ?? $f['handle'])], $features), 't', 'h');

        $rows = [];
        foreach ($features as $feature) {
            $m = $feature['manifest'];
            $title = $titles[$feature['handle']];
            if ($q !== '' && !str_contains(mb_strtolower($title . ' ' . ($m['description'] ?? '')), mb_strtolower($q))) {
                continue;
            }
            $rows[] = [
                'handle' => $feature['handle'],
                'title' => $title,
                'description' => (string) ($m['description'] ?? ''),
                'version' => (string) ($m['version'] ?? ''),
                'errors' => $feature['errors'],
                'uses' => array_map(fn ($h) => $titles[$h] ?? $h, array_filter($m['uses'] ?? [], 'is_string')),
                'hasImage' => is_file($feature['dir'] . '/' . LibraryFolder::PREVIEW),
                'status' => FeatureStatus::of($feature),
            ];
        }

        return $this->renderTemplate('site7-studio/features/index', [
            'q' => $q,
            'features' => $rows,
            'path' => LibraryFolder::path() . '/' . FeatureCatalog::FOLDER,
            'canMake' => LibraryMakers::current(),
        ]);
    }

    public function actionView(string $handle): Response
    {
        $feature = FeatureCatalog::find($handle) ?? throw new NotFoundHttpException('No such feature.');
        $titles = [];
        foreach (FeatureCatalog::all() as $f) {
            $titles[$f['handle']] = (string) ($f['manifest']['title'] ?? $f['handle']);
        }

        return $this->renderTemplate('site7-studio/features/view', [
            'feature' => $feature,
            'title' => $titles[$handle] ?? $handle,
            'titles' => $titles,
            'status' => FeatureStatus::of($feature),
            'hasImage' => is_file($feature['dir'] . '/' . LibraryFolder::PREVIEW),
            'canMake' => LibraryMakers::current(),
            'authorSite' => LibraryUpdater::isAuthorSite(),
        ]);
    }

    /**
     * Install (docs/65 §3), admins only. GET: what it would add and what stops it, with "With sample entries".
     * POST: runs site7-studio/features/install in the background (the job page shows its lines).
     */
    public function actionInstall(string $handle): Response
    {
        $this->requireAdmin();
        $feature = FeatureCatalog::find($handle) ?? throw new NotFoundHttpException('No such feature.');
        $check = (new FeatureInstaller())->check($feature);
        $title = (string) ($feature['manifest']['title'] ?? $handle);

        if ($this->request->getIsPost()) {
            if ($check['errors']) {
                $this->setFailFlash(implode(' ', $check['errors']));

                return $this->redirect("site7-studio/features/{$handle}/install");
            }
            $samples = (bool) $this->request->getBodyParam('samples');
            $restore = (bool) $this->request->getBodyParam('restore');
            $id = Site7Studio::getInstance()->commandJobs->start(
                "Install {$title}",
                ['site7-studio/features/install', $handle, '--samples=' . ($samples ? 1 : 0), '--restore=' . ($restore ? 1 : 0), '--interactive=0'],
                ['label' => $title, 'url' => "site7-studio/features/{$handle}"]
            );

            return $this->redirect("site7-studio/jobs/{$id}");
        }

        return $this->renderTemplate('site7-studio/features/install', [
            'feature' => $feature,
            'title' => $title,
            'check' => $check,
        ]);
    }

    /**
     * Update (docs/65 §5), admins only. GET: what it would add, the settings kept as they are here, and the layouts
     * this site changed (Use the new layout). POST: runs site7-studio/features/update in the background.
     */
    public function actionUpdate(string $handle): Response
    {
        $this->requireAdmin();
        $feature = FeatureCatalog::find($handle) ?? throw new NotFoundHttpException('No such feature.');
        $check = (new FeatureUpdater())->check($feature);
        $title = (string) ($feature['manifest']['title'] ?? $handle);

        if ($this->request->getIsPost()) {
            if ($check['errors']) {
                $this->setFailFlash(implode(' ', $check['errors']));

                return $this->redirect("site7-studio/features/{$handle}/update");
            }
            $newLayouts = (bool) $this->request->getBodyParam('newLayouts');
            $dropOwn = $newLayouts && $this->request->getBodyParam('dropOwn');
            $id = Site7Studio::getInstance()->commandJobs->start(
                "Update {$title}",
                ['site7-studio/features/update', $handle, '--new-layouts=' . ($newLayouts ? 1 : 0), '--drop-own=' . ($dropOwn ? 1 : 0), '--interactive=0'],
                ['label' => $title, 'url' => "site7-studio/features/{$handle}"]
            );

            return $this->redirect("site7-studio/jobs/{$id}");
        }

        return $this->renderTemplate('site7-studio/features/update', [
            'feature' => $feature,
            'title' => $title,
            'check' => $check,
        ]);
    }

    /**
     * Uninstall (docs/65 §6), admins only. GET: what goes, what stays, the pages that will show nothing of it, and
     * "Move its entries to the trash". POST: runs site7-studio/features/uninstall in the background.
     */
    public function actionUninstall(string $handle): Response
    {
        $this->requireAdmin();
        $feature = FeatureCatalog::find($handle) ?? throw new NotFoundHttpException('No such feature.');
        $check = (new FeatureUninstaller())->check($feature);
        $title = (string) ($feature['manifest']['title'] ?? $handle);

        if ($this->request->getIsPost()) {
            $trash = (bool) $this->request->getBodyParam('trash');
            if ($check['errors'] || ($check['entries'] > 0 && !$trash)) {
                $this->setFailFlash($check['errors'] ? implode(' ', $check['errors']) : Craft::t('site7-studio', 'Its entries are still here: tick “Move its entries to the trash”, or delete them first.'));

                return $this->redirect("site7-studio/features/{$handle}/uninstall");
            }
            $id = Site7Studio::getInstance()->commandJobs->start(
                "Uninstall {$title}",
                ['site7-studio/features/uninstall', $handle, '--trash=' . ($trash ? 1 : 0), '--interactive=0'],
                ['label' => $title, 'url' => "site7-studio/features/{$handle}"]
            );

            return $this->redirect("site7-studio/jobs/{$id}");
        }

        return $this->renderTemplate('site7-studio/features/uninstall', [
            'feature' => $feature,
            'title' => $title,
            'check' => $check,
        ]);
    }

    /** A feature's preview picture */
    public function actionImage(string $handle): Response
    {
        $feature = FeatureCatalog::find($handle);
        $file = $feature ? $feature['dir'] . '/' . LibraryFolder::PREVIEW : null;
        if (!$file || !is_file($file)) {
            throw new NotFoundHttpException('No preview.');
        }

        return Craft::$app->getResponse()->sendFile($file, null, ['inline' => true, 'mimeType' => 'image/webp']);
    }
}
