<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\Site7Studio;
use site7\studio\jobs\InstallStarterKitJob;
use site7\studio\models\installation\InstallationSession;
use site7\studio\services\starterkit\KitInstaller;
use site7\studio\services\theme\ThemeInstaller;

/**
 * The Fresh-Install Setup Wizard's CP presentation layer (Website Starter
 * Kit System Phase 7). Every action here only reads or persists an
 * InstallationSession and calls the existing
 * InstallationPlanner/InstallationValidator services, or pushes a queue job -
 * it never runs InstallationExecutor and never contains installation logic
 * of its own. See InstallationStageRunner/InstallationOrchestratorService
 * for where an install actually happens.
 */
class InstallWizardController extends Controller
{
    /**
     * Installing a kit changes the whole site: every step past the index
     * page is for admins. Craft only checks plugin access for CP pages, not
     * for action requests, so each step must check for itself.
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if ($action->id !== 'index') {
            $this->requireAdmin(false);
        }

        return true;
    }

    /** Step 1 - list available Starter Kits. */
    public function actionIndex()
    {
        return $this->renderIndex();
    }

    /** Library Starter Kits (docs/51): check one against this site. */
    public function actionCheckLibraryKit()
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        $handle = (string)Craft::$app->getRequest()->getRequiredBodyParam('handle');

        return $this->renderIndex(['handle' => $handle] + (new KitInstaller())->validateKit($handle));
    }

    /**
     * Library Starter Kits: install one as a background job (it installs
     * the Theme with Composer and npm, far longer than a web request).
     */
    public function actionInstallLibraryKit()
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        $handle = (string)Craft::$app->getRequest()->getRequiredBodyParam('handle');
        $validation = (new KitInstaller())->validateKit($handle);
        if ($validation['errors']) {
            $this->setFailFlash("This Starter Kit can't be installed here: " . $validation['errors'][0]);
            return $this->redirect('site7-studio/install');
        }

        $name = Site7Studio::getInstance()->packageManager->getPackageByHandle($handle)?->name
            ?? ($validation['remote'] ? ((new \site7\studio\services\library\LibraryDistribution())->catalog()[$handle]['name'] ?? $handle) : $handle);
        $id = Site7Studio::getInstance()->siteKitJobs->start("Install {$name}", ['site7-studio/starter-kit/install', $handle], [
            'label' => 'Install',
            'url' => 'site7-studio/install',
        ]);

        return $this->redirect("site7-studio/site-kits/job/{$id}");
    }

    /**
     * Theme only (docs/51 §4): check a Theme against this site - the Library's copy with
     * ThemeInstaller::validateTheme(), one still on Commerce24 with remoteTheme() (its own
     * checks run after the download, when the install starts).
     */
    public function actionCheckTheme()
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        $handle = (string)Craft::$app->getRequest()->getRequiredBodyParam('handle');

        return $this->renderIndex(null, ['handle' => $handle] + $this->checkTheme($handle));
    }

    /**
     * Theme only: install it as a background job, like a Starter Kit - theme/install runs
     * Composer and npm, far longer than a web request.
     */
    public function actionInstallTheme()
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        $handle = (string)Craft::$app->getRequest()->getRequiredBodyParam('handle');
        $check = $this->checkTheme($handle);
        if ($check['errors']) {
            $this->setFailFlash("This Theme can't be installed here: " . $check['errors'][0]);
            return $this->redirect('site7-studio/install');
        }

        $id = Site7Studio::getInstance()->siteKitJobs->start("Install {$check['name']}", ['site7-studio/theme/install', $handle], [
            'label' => 'Install',
            'url' => 'site7-studio/install',
        ]);

        return $this->redirect("site7-studio/site-kits/job/{$id}");
    }

    /** @return array{errors: string[], warnings: string[], name: string, remote: bool, download: string[], downloadSize: int} */
    private function checkTheme(string $handle): array
    {
        $installer = new ThemeInstaller();
        if ($this->installedThemeHandle()) {
            return ['errors' => ['This site already has a Theme.'], 'warnings' => [], 'name' => $handle, 'remote' => false, 'download' => [], 'downloadSize' => 0];
        }
        if ($remote = $installer->remoteTheme($handle)) {
            return ['warnings' => [], 'remote' => true] + $remote;
        }
        $validation = $installer->validateTheme($handle);

        return [
            'errors' => $validation['errors'],
            'warnings' => $validation['warnings'],
            'name' => Site7Studio::getInstance()->packageManager->getPackageByHandle($handle)?->name ?? $handle,
            'remote' => false,
            'download' => [],
            'downloadSize' => 0,
        ];
    }

    /**
     * Themes this site could start from: the Library's and Commerce24's (newest), only while
     * the site has none.
     *
     * @return array[] handle, name, description, version, source ('library'|'commerce24'), pricingType, entitled
     */
    private function themes(): array
    {
        if ($this->installedThemeHandle()) {
            return [];
        }
        $themes = [];
        foreach (Site7Studio::getInstance()->packageManager->getAllPackages() as $record) {
            if ($record->type === 'theme') {
                $themes[$record->handle] = [
                    'handle' => $record->handle,
                    'name' => $record->name,
                    'description' => $record->getManifest()?->description,
                    'version' => $record->version,
                    'source' => 'library',
                    'pricingType' => 'free',
                    'entitled' => true,
                ];
            }
        }
        foreach ((new \site7\studio\services\library\LibraryDistribution())->catalog() as $entry) {
            $handle = (string)($entry['handle'] ?? '');
            if (($entry['type'] ?? null) !== 'theme' || $handle === ''
                || (isset($themes[$handle]) && !version_compare((string)$entry['version'], (string)$themes[$handle]['version'], '>'))) {
                continue;
            }
            $themes[$handle] = [
                'handle' => $handle,
                'name' => $entry['name'] ?? $handle,
                'description' => $entry['description'] ?? ($entry['metadata']['description'] ?? null),
                'version' => (string)$entry['version'],
                'source' => 'commerce24',
                'pricingType' => $entry['pricingType'] ?? 'free',
                'entitled' => !array_key_exists('entitled', $entry) || !empty($entry['entitled']),
            ];
        }

        return array_values($themes);
    }

    private function renderIndex(?array $kitCheck = null, ?array $themeCheck = null)
    {
        // The base kit first: it's where a website starts (docs/51 §2b).
        $libraryKits = $this->libraryKits();
        usort($libraryKits, fn($a, $b) => (int)!empty($b['meta']['base']) <=> (int)!empty($a['meta']['base']));
        $remoteKits = (new \site7\studio\services\library\LibraryDistribution())->remoteKits();
        usort($remoteKits, fn($a, $b) => (int)!empty($b['metadata']['library']['base']) <=> (int)!empty($a['metadata']['library']['base']));

        return $this->renderTemplate('site7-studio/install-wizard/index', [
            'kits' => Site7Studio::getInstance()->starterKitCatalog->listAvailable(),
            'libraryKits' => $libraryKits,
            'remoteKits' => $remoteKits,
            'kitCheck' => $kitCheck,
            'themes' => $this->themes(),
            'themeCheck' => $themeCheck,
            // Whether each kit fits this site, shown before Check: a kit
            // adds its pages to a site with its Theme, and needs a fresh
            // site otherwise (one Theme per site).
            'installedTheme' => $this->installedThemeHandle(),
            'siteHasStructure' => count(Craft::$app->getEntries()->getAllSections()) > 0,
        ]);
    }

    private function installedThemeHandle(): ?string
    {
        foreach (Site7Studio::getInstance()->packageManager->getAllPackages() as $record) {
            if ($record->type === 'theme' && \site7\studio\services\PackageManagerService::hasSetUpTheSite($record)) {
                return $record->handle;
            }
        }

        return null;
    }

    /** @return array[] handle, name, description, version, status, meta (starter-kit.json) */
    private function libraryKits(): array
    {
        $packageManager = Site7Studio::getInstance()->packageManager;
        $kits = [];
        foreach ($packageManager->getAllPackages() as $record) {
            $path = $record->type === 'starter-kit' ? $packageManager->getPackagePath($record->handle) : null;
            if (KitInstaller::isFormatV2($path)) {
                $kits[] = [
                    'handle' => $record->handle,
                    'name' => $record->name,
                    'description' => $record->getManifest()?->description,
                    'version' => $record->version,
                    'status' => $record->status,
                    'meta' => json_decode((string)file_get_contents("{$path}/" . \site7\studio\services\starterkit\KitBuilder::META_FILE), true),
                ];
            }
        }

        return $kits;
    }

    /**
     * Step 2/3 - validate a Starter Kit and build its InstallationPlan for
     * preview, creating the InstallationSession the rest of the wizard will
     * carry forward. Entirely read-only - safe to call any number of times,
     * including as an explicit "Dry Run" before Step 4.
     */
    public function actionValidate()
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $handle = $request->getRequiredBodyParam('handle');
        $dryRun = (bool)$request->getBodyParam('dryRun', false);

        $catalog = Site7Studio::getInstance()->starterKitCatalog;
        $blueprint = $catalog->getBlueprint($handle);

        if ($blueprint === null) {
            return $this->asJson(['success' => false, 'error' => "No blueprint.json found for '{$handle}'."]);
        }

        $packagePath = $catalog->packagePath($handle);
        $plan = Site7Studio::getInstance()->installationPlanner->plan($blueprint, $packagePath);
        $validationResult = Site7Studio::getInstance()->installationValidator->validateInstallation($blueprint, $plan);

        $session = Site7Studio::getInstance()->installationSessions->create($handle, $packagePath, $blueprint, $dryRun);
        $session->plan = $plan->toArray();
        $session->validationResult = $validationResult->toArray();
        $session->status = InstallationSession::STATUS_VALIDATED;
        $session->currentStep = InstallationSession::STEP_PREVIEW;
        Site7Studio::getInstance()->installationSessions->save($session);

        return $this->asJson([
            'success' => true,
            'sessionUid' => $session->uid,
            'validationResult' => $validationResult->toArray(),
            'plan' => $plan->toArray(),
        ]);
    }

    /** Step 3 - re-display an already-built plan/validation for a session (e.g. after a page reload). */
    public function actionPreview(string $sessionUid)
    {
        $session = $this->requireSession($sessionUid);

        return $this->renderTemplate('site7-studio/install-wizard/preview', [
            'session' => $session,
        ]);
    }

    /**
     * Step 4 - queue the install. Never executes anything in this request:
     * only pushes InstallStarterKitJob and returns immediately, so the CP
     * stays responsive regardless of how long the real install takes.
     */
    public function actionExecute()
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $sessionUid = Craft::$app->getRequest()->getRequiredBodyParam('sessionUid');
        $session = $this->requireSession($sessionUid);

        $session->status = InstallationSession::STATUS_QUEUED;
        $session->currentStep = InstallationSession::STEP_EXECUTE;
        Site7Studio::getInstance()->installationSessions->save($session);

        Craft::$app->getQueue()->push(new InstallStarterKitJob(['sessionUid' => $sessionUid]));

        return $this->asJson(['success' => true, 'sessionUid' => $sessionUid]);
    }

    /** Step 4 - polled by the wizard's JS while the queued job runs. */
    public function actionProgress(string $sessionUid)
    {
        $this->requireAcceptsJson();

        $session = $this->requireSession($sessionUid);

        return $this->asJson([
            'success' => true,
            'status' => $session->status,
            'currentStep' => $session->currentStep,
            'stagesCompleted' => $session->stagesCompleted,
            'totalStages' => count(InstallationSession::STAGE_ORDER),
            'progressLog' => $session->progressLog,
            'fatalError' => $session->fatalError,
            'done' => $session->isDone(),
        ]);
    }

    /** Step 5 - final summary once the session is done. */
    public function actionSummary(string $sessionUid)
    {
        $session = $this->requireSession($sessionUid);

        $merged = $session->mergedStageResults();

        return $this->renderTemplate('site7-studio/install-wizard/summary', [
            'session' => $session,
            'report' => $merged,
        ]);
    }

    private function requireSession(string $sessionUid): InstallationSession
    {
        $session = Site7Studio::getInstance()->installationSessions->loadSession($sessionUid);
        if ($session === null) {
            throw new \yii\web\NotFoundHttpException("No installation session found for {$sessionUid}.");
        }
        return $session;
    }
}
