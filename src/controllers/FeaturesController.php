<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureStatus;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryMakers;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Library → Features (docs/65): the site features in the library and whether this site has them. Read-only for
 * now; Install, Update and Uninstall come in later steps.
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
