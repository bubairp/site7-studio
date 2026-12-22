<?php

namespace site7\studio\controllers;

use Craft;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\UploadedFile;
use site7\studio\services\features\FeatureBuilder;
use site7\studio\services\features\FeatureCatalog;
use site7\studio\services\features\FeatureStatus;
use site7\studio\services\sections\LibraryFolder;
use site7\studio\services\sections\LibraryMakers;
use site7\studio\services\sections\PackageVersion;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Library → Features → New feature / Update in library (docs/65 §2): a library maker makes a feature package from
 * this site's sections. Check shows what would go; Add / Update writes it to the library folder (the repo), else
 * Download gives a zip. Only for the library team (LibraryMakers).
 */
class FeatureLibraryController extends Controller
{
    private const MAX_PREVIEW = 8 * 1024 * 1024;
    private const PREVIEW_WIDTH = 800;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireAdmin(false);
        LibraryMakers::require();

        return true;
    }

    /** New feature (no handle), or a library feature to update */
    public function actionEdit(?string $handle = null): Response
    {
        $feature = $handle ? (FeatureCatalog::find($handle) ?? throw new NotFoundHttpException('No such feature.')) : null;
        $m = $feature['manifest'] ?? [];

        return $this->page($feature, [
            'handle' => $handle ?? '',
            'title' => (string) ($m['title'] ?? ''),
            'description' => (string) ($m['description'] ?? ''),
            'version' => $feature ? PackageVersion::next($m['version'] ?? null) : '1.0.0',
            'sections' => array_column(array_filter($m['sections'] ?? [], 'is_array'), 'heading', 'handle'),
            'uses' => $m['uses'] ?? [],
            'listPage' => (string) ($m['listPage']['slug'] ?? ''),
            'menuLabel' => (string) ($m['menu']['label'] ?? ''),
            'entryTemplates' => $m['entryTemplates'] ?? [],
            'elements' => $m['elements'] ?? [],
        ], null, []);
    }

    /** Check (intent=check), Add / Update in library (intent=save) or Download package (intent=download) */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $existing = FeatureCatalog::find((string) $request->getBodyParam('existing', '')) ?: null;
        $values = $this->values($existing);
        $manifest = $this->manifest($values, $existing);
        $errors = $this->errors($manifest, $existing);
        $intent = (string) $request->getBodyParam('intent', 'check');
        if ($intent === 'save' && !LibraryFolder::isRepo()) {
            $intent = 'check';
            $errors[] = Craft::t('site7-studio', 'The library folder here is not the library repo: download the package instead.');
        }

        $report = null;
        if (!$errors) {
            try {
                if ($intent === 'download') {
                    $zip = (new FeatureBuilder())->zip($manifest, $this->previewFile($manifest['handle'], $existing));

                    return $this->response->sendFile($zip, basename($zip), ['mimeType' => 'application/zip'])
                        ->on(\yii\web\Response::EVENT_AFTER_SEND, fn () => @unlink($zip));
                }
                if ($intent === 'save') {
                    $built = (new FeatureBuilder())->write($manifest, $this->pendingPreview($manifest['handle']));
                    @unlink($this->pendingFile($manifest['handle']));
                    Craft::$app->getSession()->setNotice(Craft::t('site7-studio', '“{title}” {version} is in the library.', [
                        'title' => $manifest['title'], 'version' => $manifest['version'],
                    ]));

                    return $this->redirect(UrlHelper::cpUrl('site7-studio/features/' . $manifest['handle']));
                }
                $report = (new FeatureBuilder())->check($manifest);
            } catch (\Throwable $e) {
                Craft::error('Feature package: ' . $e->getMessage(), __METHOD__);
                $errors[] = $e->getMessage();
            }
        }

        return $this->page($existing, $values, $report, $errors);
    }

    /** The preview picture: a screenshot of the list page (Make preview) or an uploaded one, at most 800 px wide */
    public function actionPreview(): ?Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $handle = (string) $request->getRequiredBodyParam('handle');
        if (!LibraryFolder::validHandle($handle)) {
            return $this->asFailure(Craft::t('site7-studio', 'Give the feature a handle first.'));
        }
        $file = UploadedFile::getInstanceByName('preview');
        $error = null;
        if (!$file || $file->getHasError()) {
            $error = Craft::t('site7-studio', 'No picture came.');
        } elseif ($file->size > self::MAX_PREVIEW || !in_array(strtolower((string) $file->getExtension()), ['webp', 'png', 'jpg', 'jpeg'], true)
            || !@getimagesize($file->tempName)) {
            $error = Craft::t('site7-studio', 'Pick a WebP, PNG or JPEG picture under 8 MB.');
        }
        if (!$error) {
            try {
                $target = $this->pendingFile($handle);
                FileHelper::createDirectory(dirname($target));
                $image = Craft::$app->getImages()->loadImage($file->tempName);
                if ($image->getWidth() > self::PREVIEW_WIDTH) {
                    $image->scaleToFit(self::PREVIEW_WIDTH, null, false);
                }
                $image->setQuality(80);
                $image->saveAs($target);
            } catch (\Throwable $e) {
                Craft::error('Feature preview: ' . $e->getMessage(), __METHOD__);
                $error = Craft::t('site7-studio', 'The picture couldn’t be saved: {message}', ['message' => $e->getMessage()]);
            }
        }

        if ($request->getAcceptsJson()) {
            return $error ? $this->asFailure($error) : $this->asSuccess(
                Craft::t('site7-studio', 'Preview made. It goes with the package on Add / Update or Download.'),
                ['image' => UrlHelper::cpUrl('site7-studio/features/pending-image/' . $handle, ['v' => time()])],
            );
        }
        $error ? Craft::$app->getSession()->setError($error) : Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Preview made.'));

        return $this->redirect(Craft::$app->getRequest()->getReferrer() ?? UrlHelper::cpUrl('site7-studio/features'));
    }

    /** A preview made here, waiting for Add / Update or Download */
    public function actionPendingImage(string $handle): Response
    {
        $file = LibraryFolder::validHandle($handle) ? $this->pendingFile($handle) : '';
        if (!is_file($file)) {
            throw new NotFoundHttpException();
        }

        return $this->response->sendFile($file, 'preview.webp', ['inline' => true, 'mimeType' => 'image/webp']);
    }

    // ------------------------------------------------------------------

    private function values(?array $existing): array
    {
        $r = Craft::$app->getRequest();
        $sections = [];
        foreach ((array) $r->getBodyParam('sections', []) as $handle => $row) {
            if (is_array($row) && !empty($row['on'])) {
                $sections[(string) $handle] = (string) ($row['heading'] ?? '');
            }
        }

        return [
            'handle' => $existing ? $existing['handle'] : trim((string) $r->getBodyParam('handle', '')),
            'title' => trim((string) $r->getBodyParam('title', '')),
            'description' => trim((string) $r->getBodyParam('description', '')),
            'version' => trim((string) $r->getBodyParam('version', '')),
            'sections' => $sections,
            // A checkbox group sends an empty value too (so none ticked still comes)
            'uses' => self::handles($r->getBodyParam('uses', [])),
            'listPage' => trim((string) $r->getBodyParam('listPage', '')),
            'menuLabel' => trim((string) $r->getBodyParam('menuLabel', '')),
            'entryTemplates' => self::handles($r->getBodyParam('entryTemplates', [])),
            'elements' => $existing['manifest']['elements'] ?? [],
        ];
    }

    /** The ticked values of a checkbox group: non-empty strings */
    private static function handles(mixed $value): array
    {
        return array_values(array_filter((array) $value, fn ($v) => is_string($v) && $v !== ''));
    }

    private function manifest(array $v, ?array $existing): array
    {
        $page = $v['listPage'] !== '' ? Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($v['listPage'])->status(null)->one() : null;

        return [
            'format' => FeatureCatalog::FORMAT,
            'type' => 'feature',
            'handle' => $v['handle'],
            'version' => $v['version'],
            'title' => $v['title'],
            'description' => $v['description'],
            'sections' => array_map(fn ($h, $heading) => ['handle' => (string) $h, 'heading' => $heading], array_keys($v['sections']), $v['sections']),
            'uses' => $v['uses'],
            'listPage' => $page ? ['slug' => $page->slug, 'title' => (string) $page->title] : null,
            'menu' => $page && $v['menuLabel'] !== '' ? ['label' => $v['menuLabel'], 'url' => $page->slug] : null,
            'entryTemplates' => $v['entryTemplates'],
            'elements' => $v['elements'],
        ];
    }

    /** What stops the package: the manifest's own errors, sections this site lacks or another feature has, the version */
    private function errors(array $manifest, ?array $existing): array
    {
        $errors = FeatureCatalog::check($manifest, (string) $manifest['handle']);
        if (!$existing && FeatureCatalog::find((string) $manifest['handle'])) {
            $errors[] = Craft::t('site7-studio', 'A feature “{handle}” is in the library already: update it from its page.', ['handle' => $manifest['handle']]);
        }
        $owners = $this->sectionOwners($existing['handle'] ?? null);
        foreach (FeatureCatalog::sectionHandles($manifest) as $section) {
            if (!Craft::$app->getEntries()->getSectionByHandle($section)) {
                $errors[] = Craft::t('site7-studio', 'Section “{handle}” is not on this site.', ['handle' => $section]);
            } elseif (isset($owners[$section])) {
                $errors[] = Craft::t('site7-studio', 'Section “{handle}” is in the feature “{feature}”.', ['handle' => $section, 'feature' => $owners[$section]]);
            }
        }
        $old = $existing['manifest']['version'] ?? null;
        if (is_string($old) && PackageVersion::valid($old) && PackageVersion::valid((string) $manifest['version'])
            && !PackageVersion::newer((string) $manifest['version'], $old)) {
            $errors[] = Craft::t('site7-studio', 'The version must be after the library’s {version}.', ['version' => $old]);
        }

        return $errors;
    }

    /** Sections other features have: handle => feature title */
    private function sectionOwners(?string $except): array
    {
        $owners = [];
        foreach (FeatureCatalog::all() as $f) {
            if ($f['handle'] !== $except) {
                foreach (FeatureCatalog::sectionHandles($f['manifest']) as $s) {
                    $owners[$s] = (string) ($f['manifest']['title'] ?? $f['handle']);
                }
            }
        }

        return $owners;
    }

    private function page(?array $existing, array $values, ?array $report, array $errors): Response
    {
        $this->view->registerAssetBundle(\site7\studio\assetbundles\LibraryPublishBundle::class);
        $owners = $this->sectionOwners($existing['handle'] ?? null);
        $sections = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if ($section->type !== \craft\models\Section::TYPE_SINGLE) {
                $sections[] = ['section' => $section, 'owner' => $owners[$section->handle] ?? null];
            }
        }
        usort($sections, fn ($a, $b) => strnatcasecmp($a['section']->name, $b['section']->name));
        $handle = $values['handle'];
        $preview = LibraryFolder::validHandle($handle) ? $this->previewFile($handle, $existing) : null;
        $page = $values['listPage'] !== '' ? Entry::find()->section(FeatureStatus::PAGES_SECTION)->slug($values['listPage'])->status(null)->one() : null;

        return $this->renderTemplate('site7-studio/features/edit', [
            'existing' => $existing,
            'values' => $values,
            'report' => $report,
            'errors' => $errors,
            'sections' => $sections,
            'headings' => FeatureCatalog::HEADINGS,
            'features' => array_values(array_filter(FeatureCatalog::all(), fn ($f) => $f['handle'] !== $handle)),
            'pages' => Entry::find()->section(FeatureStatus::PAGES_SECTION)->status(null)->orderBy('title')->all(),
            'templates' => LibraryFolder::packages('template'),
            'isRepo' => LibraryFolder::isRepo(),
            'previewImage' => $preview ? ($preview === $this->pendingFile($handle)
                ? UrlHelper::cpUrl('site7-studio/features/pending-image/' . $handle, ['v' => filemtime($preview)])
                : UrlHelper::cpUrl('site7-studio/features/' . $handle . '/image', ['v' => filemtime($preview)])) : null,
            'previewPage' => $page?->getUrl(),
        ]);
    }

    /** Where a preview made here waits */
    private function pendingFile(string $handle): string
    {
        return Craft::$app->getPath()->getStoragePath() . '/site7-studio/feature-previews/' . $handle . '.webp';
    }

    private function pendingPreview(string $handle): ?string
    {
        return is_file($this->pendingFile($handle)) ? $this->pendingFile($handle) : null;
    }

    /** The preview that goes with the package: one made here, else the library's */
    private function previewFile(string $handle, ?array $existing): ?string
    {
        if ($pending = $this->pendingPreview($handle)) {
            return $pending;
        }
        $library = $existing ? $existing['dir'] . '/' . LibraryFolder::PREVIEW : null;

        return $library && is_file($library) ? $library : null;
    }
}
