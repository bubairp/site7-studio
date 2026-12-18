<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\services\elements\ElementSwitch;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\PackageInstaller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Library → Sections / Cards (Site7 Engine docs/28 §7): the packages of the section library, each with
 * Install, or a link to the Saved Section / Custom Card it was installed as.
 */
class SectionLibraryController extends Controller
{
    public function actionIndex(): Response
    {
        $this->view->registerAssetBundle(\site7\studio\assetbundles\LibraryBundle::class);
        $request = Craft::$app->getRequest();
        $type = $request->getQueryParam('type') === 'card' ? 'card' : 'section';
        $q = trim((string) $request->getQueryParam('q', ''));

        $installed = LibraryFolder::installedAll($type);
        $off = ElementSwitch::off();
        $rows = [];
        foreach (LibraryFolder::packages($type) as $package) {
            $m = $package['manifest'];
            $title = (string) ($m['title'] ?? $package['handle']);
            if ($q !== '' && !str_contains(mb_strtolower($title . ' ' . ($m['description'] ?? '') . ' ' . ($m['category'] ?? '')), mb_strtolower($q))) {
                continue;
            }
            $rows[] = [
                'handle' => $package['handle'],
                'title' => $title,
                'description' => (string) ($m['description'] ?? ''),
                'category' => (string) ($m['category'] ?? ''),
                'version' => (string) ($m['version'] ?? ''),
                'elements' => $m['elements'] ?? [],
                'off' => array_values(array_intersect($m['elements'] ?? [], $off)),
                'hasImage' => !empty($m['images']),
                'entry' => $installed[$package['handle']] ?? null,
            ];
        }

        return $this->renderTemplate('site7-studio/sections/index', [
            'type' => $type,
            'q' => $q,
            'packages' => $rows,
            'path' => LibraryFolder::path(),
            'canInstall' => Craft::$app->getUser()->checkPermission('managePackages'),
        ]);
    }

    public function actionInstall(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');
        $request = Craft::$app->getRequest();
        $type = $request->getRequiredBodyParam('type') === 'card' ? 'card' : 'section';
        $package = LibraryFolder::find($type, (string) $request->getRequiredBodyParam('handle'))
            ?? throw new NotFoundHttpException('No such package.');

        try {
            $result = (new PackageInstaller())->install($package['dir']);
        } catch (\Throwable $e) {
            Craft::$app->getSession()->setError($e->getMessage());

            return $this->redirectToPostedUrl();
        }
        $message = Craft::t('site7-studio', '“{title}” installed.', ['title' => $result['entry']->title]);
        if ($result['todo']) {
            $message .= ' ' . Craft::t('site7-studio', 'To check: {list}', ['list' => implode(' ', $result['todo'])]);
        }
        Craft::$app->getSession()->setNotice($message);

        return $this->redirectToPostedUrl();
    }

    /** The package's first picture, as its thumbnail. */
    public function actionImage(string $type, string $handle): Response
    {
        $package = LibraryFolder::find($type === 'card' ? 'card' : 'section', $handle) ?? throw new NotFoundHttpException();
        $file = (string) ($package['manifest']['images'][0]['file'] ?? '');
        $path = realpath($package['dir'] . '/' . $file);
        if ($file === '' || !$path || !str_starts_with($path, realpath($package['dir']) . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new NotFoundHttpException();
        }

        return $this->response->sendFile($path, basename($path), ['inline' => true])
            ->setCacheHeaders(3600);
    }
}
