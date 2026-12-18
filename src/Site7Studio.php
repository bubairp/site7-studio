<?php

namespace site7\studio;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\elements\Entry;
use craft\events\DefineAltActionsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use site7\studio\base\PluginTrait;
use site7\studio\models\Settings;
use site7\studio\providers\CommerceServiceProvider;
use site7\studio\providers\CoreServiceProvider;
use site7\studio\providers\CpServiceProvider;
use site7\studio\providers\EventServiceProvider;
use site7\studio\providers\ImportServiceProvider;
use site7\studio\providers\LibraryServiceProvider;
use site7\studio\providers\PublishingServiceProvider;

/**
 * Site7 Studio plugin
 *
 * @method static Site7Studio getInstance()
 * @method Settings getSettings()
 * @property-read \site7\studio\services\PackageManagerService $packageManager
 * @property-read \site7\studio\services\CraftResourceService $craftResourceGenerator
 * @property-read \site7\studio\services\PackageUsageService $packageUsage
 * @property-read \site7\studio\services\MarketplaceService $marketplace
 * @property-read \site7\studio\services\commerce\CommerceClient $commerceClient
 * @property-read \site7\studio\services\commerce\LicenseService $license
 * @property-read \site7\studio\services\commerce\SubscriptionService $subscription
 * @property-read \site7\studio\services\commerce\PlanService $plan
 * @property-read \site7\studio\services\commerce\PackageService $commercePackages
 * @property-read \site7\studio\services\commerce\DownloadService $downloads
 * @property-read \site7\studio\services\commerce\UpdateService $updates
 * @property-read \site7\studio\services\commerce\FeatureGateService $featureGate
 * @property-read \site7\studio\services\publishing\PackageBuilderService $packageBuilder
 * @property-read \site7\studio\services\publishing\PublishValidatorService $publishValidator
 * @property-read \site7\studio\services\publishing\RepositoryManagerService $repositoryManager
 * @property-read \site7\studio\services\publishing\VersionManagerService $versionManager
 * @property-read \site7\studio\services\publishing\PublishHistoryService $publishHistory
 * @property-read \site7\studio\interfaces\PackageSignerInterface $packageSigner
 * @property-read \site7\studio\services\publishing\PackagePublisherService $publisher
 * @property-read \site7\studio\services\publishing\PackageRollbackService $packageRollback
 * @property-read \site7\studio\services\import\ResourceAnalyzerService $resourceAnalyzer
 * @property-read \site7\studio\services\import\ResourceImportValidator $resourceImportValidator
 * @property-read \site7\studio\services\import\MatrixEntryTypeImportService $matrixEntryTypeImporter
 * @property-read \site7\studio\services\import\CraftSectionImportService $craftSectionImporter
 * @property-read \site7\studio\services\import\PageImportService $pageImporter
 * @property-read \site7\studio\services\import\WebsiteImportService $websiteImporter
 * @property-read \site7\studio\services\SharedResourceRegistryService $sharedResourceRegistry
 * @property-read \site7\studio\services\SharedResourceUsageService $sharedResourceUsage
 * @property-read \site7\studio\services\DependencyResolverService $dependencyResolver
 * @property-read \site7\studio\services\import\ResourceClassifierService $resourceClassifier
 * @property-read \site7\studio\services\import\CraftResourceDiscoveryService $craftResourceDiscovery
 * @property-read \site7\studio\services\CraftResourceScanner $craftResourceScanner
 * @property-read \site7\studio\services\CraftResourceRegistry $craftResourceRegistry
 * @property-read \site7\studio\services\PlatformConfigService $platformConfig
 * @property-read \site7\studio\services\FrontendToolingScanner $frontendToolingScanner
 * @property-read \site7\studio\services\ComposerDependencyScanner $composerDependencyScanner
 * @property-read \site7\studio\services\ProjectBuilder $projectBuilder
 * @property-read \site7\studio\services\DependencyAnalyzer $dependencyAnalyzer
 * @property-read \site7\studio\services\BlueprintBuilder $blueprintBuilder
 * @property-read \site7\studio\services\StarterKitBuilder $starterKitBuilder
 * @property-read \site7\studio\services\sitekit\SiteKitBuilder $siteKitBuilder
 * @property-read \site7\studio\services\sitekit\SiteKitContent $siteKitContent
 * @property-read \site7\studio\services\sitekit\SiteKitInstaller $siteKitInstaller
 * @property-read \site7\studio\services\sitekit\SiteKitJobs $siteKitJobs
 * @property-read \site7\studio\services\installation\InstallationPlanner $installationPlanner
 * @property-read \site7\studio\services\installation\InstallationValidator $installationValidator
 * @property-read \site7\studio\services\installation\InstallationExecutor $installationExecutor
 * @property-read \site7\studio\services\installation\InstallationSessionService $installationSessions
 * @property-read \site7\studio\services\installation\InstallationStageRunner $installationStageRunner
 * @property-read \site7\studio\services\installation\InstallationOrchestratorService $installationOrchestrator
 * @property-read \site7\studio\services\installation\StarterKitCatalogService $starterKitCatalog
 * @property-read \site7\studio\services\synchronization\InstalledStarterKitTrackingService $installedStarterKits
 * @property-read \site7\studio\services\synchronization\InstalledFileBaselineService $installedFileBaseline
 * @property-read \site7\studio\services\synchronization\PackageUpdatePlanner $packageUpdatePlanner
 * @property-read \site7\studio\services\synchronization\SynchronizationHistoryService $synchronizationHistory
 * @property-read \site7\studio\services\synchronization\SynchronizationPlanner $synchronizationPlanner
 * @property-read \site7\studio\services\synchronization\SynchronizationValidator $synchronizationValidator
 * @property-read \site7\studio\services\synchronization\SynchronizationOrchestratorService $synchronizationOrchestrator
 * @property-read \site7\studio\services\synchronization\SynchronizationSessionService $synchronizationSessions
 * @property-read \site7\studio\services\synchronization\UpdateCatalogService $updateCatalog
 */
class Site7Studio extends Plugin
{
    use PluginTrait;

    /**
     * This plugin's release, sent to Commerce24 and compared with packages'
     * minimumSite7Version (services/support/StudioVersion, docs/52 §5).
     * Craft's own version for it is the Git branch (dev-main), and
     * composer.json's "version" is not used. Raise it when packages start
     * needing something new.
     * 1.1.0: the base theme from the site7/theme package (docs/60 §3).
     * 1.2.0: designs name the lowest Theme they build with (docs/60 §4b).
     * 1.3.0: craft.site7Reviews.get() for the Reviews block (Google, Trustpilot, Facebook, docs/61).
     */
    public const RELEASE = '1.3.0';

    public string $schemaVersion = '1.0.8';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    public function __construct($id, $parent = null, $config = [])
    {
        parent::__construct($id, $parent, $config);
        $this->registerServiceProviders();
    }

    public function init(): void
    {
        parent::init();

        Craft::setAlias('@packages', $this->getLibraryPath());
        $this->moveLibraryOutOfVendor();

        // Defer most setup tasks until Craft is fully initialized
        Craft::$app->onInit(function() {
            // Starts the plugin's own log file (storage/logs/site7-studio-<date>.log).
            // Not earlier: Craft's log targets are rebuilt after plugins init.
            $this->get('log');
            $this->attachEventHandlers();
            // Builder elements switched off in Elements: out of the Add lists (CP and Page Studio)
            \site7\studio\services\elements\ElementSwitch::attach();
            // The CP sidebar's order: Menus under Entries and Assets
            \site7\studio\services\cp\SidebarOrder::attach();
            // The theme package's templates on every request; page requests render the active design (docs/60)
            \site7\studio\services\design\DesignLoader::register();
            // A site that requires the base theme without it: a Control Panel alert with the fix
            \yii\base\Event::on(
                \craft\helpers\Cp::class,
                \craft\helpers\Cp::EVENT_REGISTER_ALERTS,
                function(\craft\events\RegisterCpAlertsEvent $event) {
                    $alert = \site7\studio\services\design\DesignPaths::baseMissingAlert(
                        \site7\studio\services\design\DesignPaths::siteRequiresBase(),
                        \site7\studio\services\design\DesignLoader::themeTemplatesPath(),
                    );
                    if ($alert !== null) {
                        $event->alerts[] = \craft\helpers\Html::encode($alert);
                    }
                }
            );
            // A deploy that changes the active design clears template caches
            \site7\studio\services\design\DesignService::registerProjectConfigListener();
            // craft.site7Reviews: platform reviews for the Reviews block (docs/61)
            \yii\base\Event::on(
                \craft\web\twig\variables\CraftVariable::class,
                \craft\web\twig\variables\CraftVariable::EVENT_INIT,
                fn(\yii\base\Event $event) => $event->sender->set('site7Reviews', \site7\studio\variables\ReviewsVariable::class)
            );
        });
    }

    /**
     * The Library's folder - package sources, downloaded or built (docs/06).
     * The libraryPath setting wins; otherwise a plugin Composer installed in
     * vendor/ keeps it in storage/site7-studio/packages, where a Composer
     * update can't replace or refuse it, and a plugin in a folder of its own
     * (an author site: plugins/site7-studio) keeps it in its packages/.
     */
    public function getLibraryPath(): string
    {
        $configured = $this->getSettings()->libraryPath;
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(str_replace('\\', '/', Craft::getAlias(\craft\helpers\App::parseEnv(trim($configured)))), '/');
        }

        return self::defaultLibraryPath(dirname($this->getBasePath()), (string)Craft::getAlias('@vendor'), (string)Craft::getAlias('@storage'));
    }

    /**
     * storage/site7-studio/packages for a plugin inside vendor/ (resolving
     * symlinks: a path repository links vendor/ to the plugin's own folder),
     * otherwise the plugin folder's packages/.
     */
    public static function defaultLibraryPath(string $pluginRoot, string $vendorPath, string $storagePath): string
    {
        $real = static fn(string $path) => rtrim(str_replace('\\', '/', realpath($path) ?: $path), '/');
        $inVendor = $vendorPath !== '' && str_starts_with($real($pluginRoot) . '/', $real($vendorPath) . '/');

        return $inVendor ? rtrim(str_replace('\\', '/', $storagePath), '/') . '/site7-studio/packages' : $real($pluginRoot) . '/packages';
    }

    /**
     * Once: packages still in the plugin's own folder inside vendor/ (a
     * Library from before getLibraryPath()) are copied to the Library.
     * Packages already there are left alone.
     */
    private function moveLibraryOutOfVendor(): void
    {
        $library = (string)Craft::getAlias('@packages');
        $old = dirname($this->getBasePath()) . '/packages';
        $marker = "{$library}/.site7-library";
        // The same folder (also through a symlinked vendor/ path): nothing to copy.
        if (is_file($marker) || !is_dir($old) || realpath($old) === realpath($library)) {
            return;
        }
        try {
            \craft\helpers\FileHelper::createDirectory($library);
            foreach (glob("{$old}/*", GLOB_ONLYDIR) ?: [] as $dir) {
                if (!str_ends_with($dir, '.building') && !is_dir("{$library}/" . basename($dir))) {
                    \craft\helpers\FileHelper::copyDirectory($dir, "{$library}/" . basename($dir));
                }
            }
            file_put_contents($marker, "Site7 Studio Library (docs/06). Copied from {$old} on " . date('c') . "\n");
        } catch (\Throwable $e) {
            Craft::warning('Could not copy the Library out of vendor/: ' . $e->getMessage(), 'site7-studio');
        }
    }

    /**
     * Gates Package Authoring (the New Package wizard and Package Editor -
     * create/edit/delete for Sections, Templates, and Starter Kits) to
     * Craft's own Dev Mode. "Save as Template" and managing a
     * Template you personally captured that way stay available regardless
     * - see PackageAuthoringController and PackageActionController::actionDelete().
     */
    public static function isDevMode(): bool
    {
        return (bool)Craft::$app->getConfig()->getGeneral()->devMode;
    }

    /**
     * Registers all Service Providers for the plugin infrastructure.
     */
    private function registerServiceProviders(): void
    {
        $providers = [
            new CoreServiceProvider(),
            new EventServiceProvider(),
            new CpServiceProvider(),
            new LibraryServiceProvider(),
            new ImportServiceProvider(),
            new CommerceServiceProvider(),
            new PublishingServiceProvider(),
        ];

        foreach ($providers as $provider) {
            $provider->register($this);
        }
    }

    private function attachEventHandlers(): void
    {
        // Event listeners will be registered in future sprints
        
        // Inject the page builder's Add Section button and Content Browser JS into the CP
        if (Craft::$app->getRequest()->getIsCpRequest() && !Craft::$app->getRequest()->getIsConsoleRequest()) {
            \yii\base\Event::on(
                \craft\web\View::class,
                \craft\web\View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
                function (\craft\events\TemplateEvent $event) {
                    $settings = \site7\studio\Site7Studio::getInstance()->getSettings();
                    $matrixHandle = '';
                    if ($settings->matrixFieldId) {
                        $matrixField = Craft::$app->getFields()->getFieldById($settings->matrixFieldId);
                        if ($matrixField) {
                            $matrixHandle = $matrixField->handle;
                        }
                    }

                    Craft::$app->getView()->registerJs(
                        'window.site7Studio = ' . json_encode([
                            'matrixFieldHandle' => $matrixHandle
                        ]) . ';',
                        \craft\web\View::POS_HEAD
                    );
                    Craft::$app->getView()->registerAssetBundle(\site7\studio\assetbundles\PatternMatrixBundle::class);
                    // "Add from library" next to the builder field's own add buttons (docs/28 §7)
                    Craft::$app->getView()->registerAssetBundle(\site7\studio\assetbundles\LibraryPickerBundle::class);
                }
            );

            // Settings → Plugins: Craft's Uninstall confirmation says all of
            // the plugin's data is lost. Say what really happens (docs/58)
            // under the plugin's own row.
            \yii\base\Event::on(
                \craft\web\View::class,
                \craft\web\View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
                function (\craft\events\TemplateEvent $event) {
                    if (!in_array(trim($event->template, '/'), ['settings/plugins', 'settings/plugins/index'], true)) {
                        return;
                    }
                    $note = Craft::t('site7-studio', 'Uninstalling keeps your site and content. What Site7 Studio tracks is saved to storage/site7-studio and restored when you install it again; licences come back from Commerce24.');
                    Craft::$app->getView()->registerJs(
                        '(function(){var row=document.getElementById("plugin-site7-studio");var details=row&&row.querySelector(".plugin-details");'
                        . 'if(!details){return;}var p=document.createElement("p");p.className="light smalltext";p.textContent=' . json_encode($note) . ';details.appendChild(p);})();'
                    );
                }
            );
        }

        // Add "Save as Template" to the entry edit screen's existing Save dropdown.
        // Uses no custom 'action' key, so it reuses the default save action exactly
        // like Craft's own "Save and continue editing" item - the entry is persisted
        // normally, then the redirect (with a marker query param) brings the editor
        // back to this same page, where template-wizard.js opens the wizard modal.
        \yii\base\Event::on(
            Entry::class,
            Entry::EVENT_DEFINE_ALT_ACTIONS,
            function (DefineAltActionsEvent $event) {
                /** @var Entry $entry */
                $entry = $event->sender;
                if (!$entry->id) {
                    return;
                }

                $settings = Site7Studio::getInstance()->getSettings();
                if (!$settings->matrixFieldId) {
                    return;
                }
                $matrixField = Craft::$app->getFields()->getFieldById($settings->matrixFieldId);
                if (!$matrixField || !$entry->getFieldLayout()?->getFieldByHandle($matrixField->handle)) {
                    return;
                }

                // Blocks inserted via this plugin's own Section/Template insert
                // flow can remain provisional drafts on the owner until a subsequent
                // native full-page save merges them, so the default (canonical-only)
                // field-value query can under-report; check inclusively of drafts here.
                $fv = $entry->getFieldValue($matrixField->handle);
                if (!$fv || $fv->status(null)->drafts(null)->savedDraftsOnly(false)->count() === 0) {
                    return;
                }

                $editUrl = $entry->getCpEditUrl();
                if (!$editUrl) {
                    return;
                }
                $separator = str_contains($editUrl, '?') ? '&' : '?';

                // The CP edit screen normally hands us a provisional draft here, whose
                // own element id differs from the real (canonical) entry's id. The
                // "Save" that runs before this redirect merges that draft into the
                // canonical entry, so a draft id baked into the redirect URL can point
                // to an element that's gone by the time the page reloads - the
                // intermittent "Entry not found" error. Always use the canonical id.
                $canonicalId = $entry->getCanonicalId() ?? $entry->id;

                $event->altActions[] = [
                    'label' => Craft::t('site7-studio', 'Save as Template'),
                    'redirect' => $editUrl . $separator . 'site7SaveAsTemplate=1&site7EntryId=' . $canonicalId,
                    'eventData' => ['autosave' => false],
                ];
            }
        );

        // Register CP routes to point to our controllers instead of rendering templates directly
        \yii\base\Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                // Site7 Studio opens on the Library (the old Dashboard only repeated its numbers)
                $event->rules['site7-studio'] = 'site7-studio/section-library/index';
                // The section library (docs/28): sections and cards built with elements
                $event->rules['site7-studio/sections'] = 'site7-studio/section-library/index';
                $event->rules['site7-studio/sections/<type:section|card>/<handle:[a-z0-9\-]+>/image'] = 'site7-studio/section-library/image';
                // Without this explicit rule, Craft's CP falls back to
                // rendering templates/settings.twig directly (since a matching
                // template file exists), bypassing SettingsController
                // entirely - a pre-existing gap that only mattered once this
                // template needed controller-supplied data (the Commerce tab).
                $event->rules['site7-studio/settings'] = 'site7-studio/settings/index';
                // The Setup screen is gone: the page builder is a setting
                // (Settings > General), which a Starter Kit fills in.
                $event->rules['site7-studio/setup'] = 'site7-studio/settings/index';
                $event->rules['site7-studio/library'] = 'site7-studio/library/index';
                $event->rules['site7-studio/elements'] = 'site7-studio/elements/index';
                $event->rules['site7-studio/library/shared-resources'] = 'site7-studio/shared-resource/index';
                $event->rules['site7-studio/library/shared-resource/<handle:[\w\-]+>'] = 'site7-studio/shared-resource/preview';
                $event->rules['site7-studio/library/package/<handle:[\w\-]+>'] = 'site7-studio/library/package';
                $event->rules['site7-studio/library/package/<handle:[\w\-]+>/preview'] = 'site7-studio/library/preview';
                $event->rules['site7-studio/library/package/<handle:[\w\-]+>/render-preview'] = 'site7-studio/library/render-preview';
                $event->rules['site7-studio/library/package/<handle:[\w\-]+>/preview-image'] = 'site7-studio/library/preview-image';
                $event->rules['site7-studio/packages/new'] = 'site7-studio/package-authoring/new';
                $event->rules['site7-studio/packages/<handle:[\w\-]+>/edit'] = 'site7-studio/package-authoring/edit';
                $event->rules['site7-studio/packages/<handle:[\w\-]+>/publish'] = 'site7-studio/package-publisher/wizard';
                $event->rules['site7-studio/publishing'] = 'site7-studio/package-publisher/index';
                // Only the Marketplace's own navigational GET route needs an explicit
                // rule here - actionExport/actionImportUpload/etc. are reached via the
                // "action" hidden form field like every other package-lifecycle POST
                // action in this plugin (see PackageActionController), which Craft
                // resolves independently of these URL rules.
                $event->rules['site7-studio/marketplace'] = 'site7-studio/marketplace/index';
                $event->rules['site7-studio/commerce'] = 'site7-studio/commerce/index';
                // Fresh-Install Setup Wizard (Phase 7) - only Step 1's own
                // navigational GET route needs an explicit rule; every other
                // wizard action is POST/AJAX reached via the "action" hidden
                // form field or fetch() body param, same convention as
                // PackageActionController.
                $event->rules['site7-studio/install'] = 'site7-studio/install-wizard/index';
                $event->rules['site7-studio/install/preview/<sessionUid:[\w-]+>'] = 'site7-studio/install-wizard/preview';
                $event->rules['site7-studio/install/summary/<sessionUid:[\w-]+>'] = 'site7-studio/install-wizard/summary';
                // Synchronization & Update Engine (Phase 8) - same convention as Phase 7's wizard above.
                $event->rules['site7-studio/update'] = 'site7-studio/update-wizard/index';
                // Switchable designs (docs/60 §4c); POST actions use the action param.
                $event->rules['site7-studio/appearance'] = 'site7-studio/appearance/index';
                $event->rules['site7-studio/update/summary/<sessionUid:[\w-]+>'] = 'site7-studio/update-wizard/summary';
                // Full Site Kit (docs/48 §11) - POST actions use the action param.
                $event->rules['site7-studio/site-kits'] = 'site7-studio/site-kits/index';
                $event->rules['site7-studio/site-kits/job/<id:[\w\-]+>'] = 'site7-studio/site-kits/job';
            }
        );
    }

    /**
     * Uninstalling drops every plugin table; the site keeps its fields,
     * blocks and content. Keep what the plugin tracked in storage first, so
     * a reinstall restores it (docs/58). Never blocks the uninstall.
     */
    protected function beforeUninstall(): void
    {
        parent::beforeUninstall();
        (new \site7\studio\services\library\TrackingSnapshot())->writeBeforeUninstall();
    }

    /**
     * Restores the uninstall snapshot - or, without one, reconciles the
     * Library with the site - once Craft has finished installing the
     * plugin: after its install transaction and after it has written the
     * plugin's project config, which would otherwise replace restored
     * settings (docs/58).
     */
    protected function afterInstall(): void
    {
        parent::afterInstall();
        \yii\base\Event::on(
            \craft\services\Plugins::class,
            \craft\services\Plugins::EVENT_AFTER_INSTALL_PLUGIN,
            function (\craft\events\PluginEvent $event) {
                if ($event->plugin === $this) {
                    (new \site7\studio\services\library\TrackingSnapshot())->restoreAfterInstall();
                }
            }
        );
    }

    /**
     * @inheritdoc
     */
    public function getCpNavItem(): ?array
    {
        $items = $this->getNavigation()->getNavItems();
        return $items[0] ?? parent::getCpNavItem();
    }

    /**
     * @inheritdoc
     */
    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * @inheritdoc
     */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(
            \craft\helpers\UrlHelper::cpUrl('site7-studio/settings')
        );
    }
}
