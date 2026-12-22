<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\services\elements\ElementSwitch;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\PackageInstaller;
use site7\studio\services\sections\LibraryInstalls;
use site7\studio\services\sections\PackageUsage;
use site7\studio\services\sections\TemplateSwitch;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Library → Sections / Cards / Templates (Site7 Engine docs/28 §7): the packages of the section library, each with
 * Install, or a link to the Saved Section / Custom Card / Entry template it was installed as.
 */
class SectionLibraryController extends Controller
{
    public function actionIndex(): Response
    {
        $this->view->registerAssetBundle(\site7\studio\assetbundles\LibraryBundle::class);
        $request = Craft::$app->getRequest();
        $type = LibraryFolder::type($request->getQueryParam('type'));
        $q = trim((string) $request->getQueryParam('q', ''));

        $installed = LibraryFolder::installedAll($type);
        $off = ElementSwitch::off();
        $installs = LibraryInstalls::forEntries(array_map(fn ($e) => (int) $e->id, array_values($installed)));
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
                // Site features its elements need and this site hasn't (docs/65 §4)
                'needs' => array_values(array_unique(array_filter(array_map(
                    fn ($h) => is_string($h) && ($f = \site7\studio\services\features\FeatureElements::missingFeature($h)) ? ucwords(str_replace('-', ' ', $f)) : null,
                    $m['elements'] ?? []
                )))),
                'hasImage' => LibraryFolder::picture($package) !== null,
                'entry' => $entry = $installed[$package['handle']] ?? null,
                'installedVersion' => $entry ? (string) ($installs[(int) $entry->id]['version'] ?? '') : '',
                'update' => $entry ? LibraryInstalls::updateFor($installs[(int) $entry->id] ?? null, $package) : null,
                'on' => $entry && $type === 'template' && $entry->getStatus() === \craft\elements\Entry::STATUS_LIVE,
                'for' => $type === 'template' ? (string) ($this->templateFor($package['dir']) ?? '') : '',
            ];
        }

        return $this->renderTemplate('site7-studio/sections/index', [
            'type' => $type,
            'q' => $q,
            'packages' => $rows,
            'path' => LibraryFolder::path(),
            'canInstall' => Craft::$app->getUser()->checkPermission('managePackages'),
            'canImport' => \site7\studio\services\sections\LibraryMakers::current(),
        ]);
    }

    public function actionInstall(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');
        $request = Craft::$app->getRequest();
        $type = LibraryFolder::type($request->getRequiredBodyParam('type'));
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

    /**
     * Removes an installed package: its Saved Section / Custom Card / Entry template goes to Craft's trash (it can
     * be restored from there), unless something uses it (PackageUsage), when nothing changes and the flash says
     * where. The same permission as Install.
     */
    public function actionRemove(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');
        $request = Craft::$app->getRequest();
        $type = LibraryFolder::type($request->getRequiredBodyParam('type'));
        $handle = (string) $request->getRequiredBodyParam('handle');
        if (!LibraryFolder::validHandle($handle)) {
            throw new NotFoundHttpException('No such package.');
        }
        $entry = LibraryFolder::installed($type, $handle);
        if (!$entry) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'It isn’t installed.'));

            return $this->redirectToPostedUrl();
        }

        $usedOn = (new PackageUsage())->usedOn($type, $entry);
        if ($usedOn) {
            Craft::$app->getSession()->setError(PackageUsage::refusal($usedOn));

            return $this->redirectToPostedUrl();
        }
        if (!Craft::$app->getElements()->deleteElement($entry)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', '“{title}” couldn’t be removed.', ['title' => $entry->title]));

            return $this->redirectToPostedUrl();
        }
        Craft::$app->getSession()->setNotice(Craft::t('site7-studio', '“{title}” removed. It’s in the trash, where it can be restored.', ['title' => $entry->title]));

        return $this->redirectToPostedUrl();
    }

    /**
     * An installed package's page (docs/64 §7): the installed and the library version, Update (with what it
     * replaces and where it shows), and for an Entry template Turn on / Turn off. No dialogs: the warnings are here.
     */
    public function actionPackage(string $type, string $handle): Response
    {
        $this->requirePermission('managePackages');
        [$type, $package, $entry] = $this->installedPackage($type, $handle);
        $row = LibraryInstalls::of((int) $entry->id);
        $isTemplate = $type === 'template';

        return $this->renderTemplate('site7-studio/sections/package', [
            'type' => $type,
            'handle' => $handle,
            'package' => $package,
            'entry' => $entry,
            'install' => $row,
            'update' => LibraryInstalls::updateFor($row, $package),
            'changed' => LibraryInstalls::changed($entry, $row),
            'usedOn' => (new PackageUsage())->usedOn($type, $entry),
            'isOn' => $isTemplate && $entry->getStatus() === \craft\elements\Entry::STATUS_LIVE,
            'forSection' => $isTemplate ? Craft::$app->getEntries()->getSectionByHandle(TemplateSwitch::sectionOf($entry)) : null,
            'othersOn' => $isTemplate ? TemplateSwitch::othersOn($entry) : [],
        ], \craft\web\View::TEMPLATE_MODE_CP);
    }

    /** Update: the installed entry gets the library's newer version (its own changes are replaced). */
    public function actionUpdate(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');
        $request = Craft::$app->getRequest();
        [$type, $package, $entry] = $this->installedPackage((string) $request->getRequiredBodyParam('type'), (string) $request->getRequiredBodyParam('handle'));
        $version = LibraryInstalls::updateFor(LibraryInstalls::of((int) $entry->id), $package);
        if ($version === null) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'There is no newer version to update to.'));

            return $this->redirect($this->packageUrl($type, $package['handle']));
        }
        try {
            $result = (new PackageInstaller())->install($package['dir'], $entry);
        } catch (\Throwable $e) {
            Craft::error('Library update failed: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getSession()->setError($e->getMessage());

            return $this->redirect($this->packageUrl($type, $package['handle']));
        }
        $message = Craft::t('site7-studio', '“{title}” updated to {version}.', ['title' => $result['entry']->title, 'version' => $version]);
        if ($result['todo']) {
            $message .= ' ' . Craft::t('site7-studio', 'To check: {list}', ['list' => implode(' ', $result['todo'])]);
        }
        Craft::$app->getSession()->setNotice($message);

        return $this->redirect($this->packageUrl($type, $package['handle']));
    }

    /** Entry templates: on (the others for its section off) or off. */
    public function actionSwitch(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');
        $request = Craft::$app->getRequest();
        [$type, $package, $entry] = $this->installedPackage('template', (string) $request->getRequiredBodyParam('handle'));
        try {
            if ($request->getBodyParam('on')) {
                $off = TemplateSwitch::turnOn($entry);
                $message = Craft::t('site7-studio', '“{title}” is on.', ['title' => $entry->title]);
                if ($off) {
                    $message .= ' ' . Craft::t('site7-studio', 'Switched off: {list}.', ['list' => implode(', ', array_map(fn ($e) => $e->title, $off))]);
                }
            } else {
                TemplateSwitch::turnOff($entry);
                $message = Craft::t('site7-studio', '“{title}” is off.', ['title' => $entry->title]);
            }
        } catch (\Throwable $e) {
            Craft::$app->getSession()->setError($e->getMessage());

            return $this->redirect($this->packageUrl($type, $package['handle']));
        }
        Craft::$app->getSession()->setNotice($message);

        return $this->redirect($this->packageUrl($type, $package['handle']));
    }

    /** @return array{0: string, 1: array, 2: \craft\elements\Entry} */
    private function installedPackage(string $type, string $handle): array
    {
        $type = LibraryFolder::type($type);
        $package = LibraryFolder::validHandle($handle) ? LibraryFolder::find($type, $handle) : null;
        $entry = $package ? LibraryFolder::installed($type, $handle) : null;
        if (!$package || !$entry) {
            throw new NotFoundHttpException('No such installed package.');
        }

        return [$type, $package, $entry];
    }

    private function packageUrl(string $type, string $handle): string
    {
        return \craft\helpers\UrlHelper::cpUrl("site7-studio/sections/$type/$handle");
    }

    /** The picker in the builder field ("Add from library"): every section, as JSON. */
    public function actionList(): Response
    {
        $this->requireAcceptsJson();
        $type = Craft::$app->getRequest()->getQueryParam('type') === 'card' ? 'card' : 'section';
        $installed = LibraryFolder::installedAll($type);
        $off = ElementSwitch::off();
        $out = [];
        foreach (LibraryFolder::packages($type) as $package) {
            $m = $package['manifest'];
            $out[] = [
                'handle' => $package['handle'],
                'title' => (string) ($m['title'] ?? $package['handle']),
                'category' => (string) ($m['category'] ?? ''),
                'image' => LibraryFolder::picture($package) === null ? null : \craft\helpers\UrlHelper::cpUrl("site7-studio/sections/$type/{$package['handle']}/image"),
                'installed' => isset($installed[$package['handle']]),
                // Off, or waiting for its site feature (docs/65 §4): not offered
                'off' => (bool) array_intersect($m['elements'] ?? [], ElementSwitch::hidden()),
            ];
        }

        return $this->asJson([
            'packages' => $out,
            'canInstall' => Craft::$app->getUser()->checkPermission('managePackages'),
        ]);
    }

    /**
     * Before a section goes on a page: installs it when it isn't yet, and returns its Containers (the Saved
     * Section's rows), which the builder field then duplicates into the page the way Craft's Paste does, so the
     * page gets its own copy.
     */
    public function actionPrepare(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $request = Craft::$app->getRequest();
        $type = 'section';
        $handle = (string) $request->getRequiredBodyParam('handle');
        $package = LibraryFolder::find($type, $handle) ?? throw new NotFoundHttpException('No such section in the library.');

        $todo = [];
        $entry = LibraryFolder::installed($type, $handle);
        if (!$entry) {
            if (!Craft::$app->getUser()->checkPermission('managePackages')) {
                return $this->asFailure(Craft::t('site7-studio', 'This section is not installed yet. Ask an admin to install it in Site7 Studio → Library.'));
            }
            try {
                $result = (new PackageInstaller())->install($package['dir']);
            } catch (\Throwable $e) {
                return $this->asFailure($e->getMessage());
            }
            $entry = $result['entry'];
            $todo = $result['todo'];
        }
        // What Craft's own Paste sends to elements/bulk-duplicate: the Containers where they live now
        $field = Craft::$app->getFields()->getFieldByHandle('builderSavedRow');
        $elements = [];
        foreach ($entry->getFieldValue('builderSavedRow')->status(null)->all() as $row) {
            $elements[] = [
                'type' => \craft\elements\Entry::class,
                'id' => $row->id,
                'fieldId' => $field?->id,
                'ownerId' => $entry->id,
                'siteId' => $row->siteId,
            ];
        }
        if (!$elements) {
            return $this->asFailure(Craft::t('site7-studio', 'This section has nothing in it.'));
        }

        // savedId: the Saved Section itself, for Page Studio, which copies a Saved Section's row its own way
        return $this->asJson(['elements' => $elements, 'savedId' => (int) $entry->id, 'title' => (string) $entry->title, 'todo' => $todo]);
    }

    /** An Entry template package's "Template for" section handle. */
    private function templateFor(string $dir): ?string
    {
        try {
            $content = \craft\helpers\Json::decode((string) @file_get_contents($dir . '/content.json'));
        } catch (\Throwable) {
            return null;
        }
        $for = $content['fields']['templateFor'] ?? null;

        return is_string($for) ? $for : null;
    }

    /** The package's first picture, as its thumbnail. */
    public function actionImage(string $type, string $handle): Response
    {
        $package = LibraryFolder::find(LibraryFolder::type($type), $handle) ?? throw new NotFoundHttpException();
        $file = (string) LibraryFolder::picture($package);
        $path = realpath($package['dir'] . '/' . $file);
        if ($file === '' || !$path || !str_starts_with($path, realpath($package['dir']) . DIRECTORY_SEPARATOR) || !is_file($path)) {
            throw new NotFoundHttpException();
        }

        return $this->response->sendFile($path, basename($path), ['inline' => true])
            ->setCacheHeaders(3600);
    }
}
