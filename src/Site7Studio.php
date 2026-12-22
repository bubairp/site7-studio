<?php

namespace site7\studio;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\events\RegisterUrlRulesEvent;
use craft\web\UrlManager;
use site7\studio\base\PluginTrait;
use site7\studio\models\Settings;
use site7\studio\providers\CommerceServiceProvider;
use site7\studio\providers\CoreServiceProvider;
use site7\studio\providers\CpServiceProvider;
use site7\studio\providers\EventServiceProvider;
use site7\studio\providers\PublishingServiceProvider;

/**
 * Site7 Studio plugin
 *
 * @method static Site7Studio getInstance()
 * @method Settings getSettings()
 * @property-read \site7\studio\services\PackageManagerService $packageManager
 * @property-read \site7\studio\services\MarketplaceService $marketplace
 * @property-read \site7\studio\services\commerce\CommerceClient $commerceClient
 * @property-read \site7\studio\services\commerce\LicenseService $license
 * @property-read \site7\studio\services\commerce\SubscriptionService $subscription
 * @property-read \site7\studio\services\commerce\PlanService $plan
 * @property-read \site7\studio\services\commerce\PackageService $commercePackages
 * @property-read \site7\studio\services\commerce\DownloadService $downloads
 * @property-read \site7\studio\services\publishing\VersionManagerService $versionManager
 * @property-read \site7\studio\services\publishing\PublishHistoryService $publishHistory
 * @property-read \site7\studio\interfaces\PackageSignerInterface $packageSigner
 * @property-read \site7\studio\services\support\CommandJobs $commandJobs
 * @property-read \site7\studio\services\synchronization\InstalledFileBaselineService $installedFileBaseline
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

    public string $schemaVersion = '1.0.10';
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
            // Site features (docs/65 §4): the Content List's Section dropdown offers the sections this site has
            \site7\studio\services\features\FeatureElements::attach();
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
     * Craft's own Dev Mode (shown on the Settings screen).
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
            new CommerceServiceProvider(),
            new PublishingServiceProvider(),
        ];

        foreach ($providers as $provider) {
            $provider->register($this);
        }
    }

    private function attachEventHandlers(): void
    {
        if (Craft::$app->getRequest()->getIsCpRequest() && !Craft::$app->getRequest()->getIsConsoleRequest()) {
            // "Add from library" next to the builder field's own add buttons (docs/28 §7)
            \yii\base\Event::on(
                \craft\web\View::class,
                \craft\web\View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
                function (\craft\events\TemplateEvent $event) {
                    Craft::$app->getView()->registerAssetBundle(\site7\studio\assetbundles\LibraryPickerBundle::class);
                }
            );

            // The Library box in a Saved Section's, Custom Card's or Entry template's sidebar: Add / Update in
            // library, for the library team only (docs/64)
            \yii\base\Event::on(
                \craft\elements\Entry::class,
                \craft\base\Element::EVENT_DEFINE_SIDEBAR_HTML,
                function (\craft\events\DefineHtmlEvent $event) {
                    /** @var \craft\elements\Entry $entry */
                    $entry = $event->sender;
                    if (\site7\studio\services\sections\LibraryLink::typeOf($entry) === null
                        || !$entry->getCanonicalId() || $entry->getIsUnpublishedDraft()
                        || !\site7\studio\services\sections\LibraryMakers::current()) {
                        return;
                    }
                    $canonical = $entry->getIsCanonical() ? $entry : $entry->getCanonical(true);
                    try {
                        $event->html .= Craft::$app->getView()->renderTemplate('site7-studio/library/_sidebar', [
                            'state' => \site7\studio\services\sections\LibraryLink::state($canonical),
                            'entryId' => $canonical->id,
                        ], \craft\web\View::TEMPLATE_MODE_CP);
                    } catch (\Throwable $e) {
                        Craft::warning('Library box: ' . $e->getMessage(), __METHOD__);
                    }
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

        // The page a library preview picture is taken from, on the site, for the library team (docs/64 §5)
        \yii\base\Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules['site7-studio-preview/<entryId:\d+>'] = 'site7-studio/library-preview/show';
            }
        );
        \yii\base\Event::on(
            \craft\web\View::class,
            \craft\web\View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS,
            function (\craft\events\RegisterTemplateRootsEvent $event) {
                $event->roots['site7-studio-site'] = __DIR__ . '/templates/_site';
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
                $event->rules['site7-studio/sections/<type:section|card|template>/<handle:[a-z0-9\-]+>/image'] = 'site7-studio/section-library/image';
                // An installed package: Update, Turn on / off (docs/64 §7)
                $event->rules['site7-studio/sections/<type:section|card|template>/<handle:[a-z0-9\-]+>'] = 'site7-studio/section-library/package';
                // Add / Update in library from an entry's Library box (docs/64), for the library team
                $event->rules['site7-studio/library/add/<entryId:\d+>'] = 'site7-studio/library-publish/index';
                $event->rules['site7-studio/library/preview-image/<entryId:\d+>'] = 'site7-studio/library-publish/preview-image';
                $event->rules['site7-studio/library/import'] = 'site7-studio/library-import/index';
                // Library → Features: site features a site installs (docs/65)
                $event->rules['site7-studio/features'] = 'site7-studio/features/index';
                // New feature / Update in library, for the library team (docs/65 §2)
                $event->rules['site7-studio/features/new'] = 'site7-studio/feature-library/edit';
                $event->rules['site7-studio/features/<handle:[a-z0-9\-]+>/edit'] = 'site7-studio/feature-library/edit';
                $event->rules['site7-studio/features/pending-image/<handle:[a-z0-9\-]+>'] = 'site7-studio/feature-library/pending-image';
                // Install on this site (docs/65 §3)
                $event->rules['site7-studio/features/<handle:[a-z0-9\-]+>/install'] = 'site7-studio/features/install';
                $event->rules['site7-studio/features/<handle:[a-z0-9\-]+>/update'] = 'site7-studio/features/update';
                $event->rules['site7-studio/features/<handle:[a-z0-9\-]+>/uninstall'] = 'site7-studio/features/uninstall';
                $event->rules['site7-studio/features/<handle:[a-z0-9\-]+>/image'] = 'site7-studio/features/image';
                $event->rules['site7-studio/features/<handle:[a-z0-9\-]+>'] = 'site7-studio/features/view';
                // Without this explicit rule, Craft's CP falls back to
                // rendering templates/settings.twig directly (since a matching
                // template file exists), bypassing SettingsController
                // entirely - a pre-existing gap that only mattered once this
                // template needed controller-supplied data (the Commerce tab).
                $event->rules['site7-studio/settings'] = 'site7-studio/settings/index';
                // The Library's address opens Sections (the old package browser is gone)
                $event->rules['site7-studio/library'] = 'site7-studio/section-library/index';
                $event->rules['site7-studio/elements'] = 'site7-studio/elements/index';
                // Elements → In use: the entries that have one element (?handle=elX)
                $event->rules['site7-studio/elements/usage'] = 'site7-studio/elements/usage';
                $event->rules['site7-studio/commerce'] = 'site7-studio/commerce/index';
                // Library updates: the Theme and designs (docs/53)
                $event->rules['site7-studio/update'] = 'site7-studio/updates/index';
                // Switchable designs (docs/60 §4c); POST actions use the action param.
                $event->rules['site7-studio/appearance'] = 'site7-studio/appearance/index';
                // A background command's live log (Design and Library updates)
                $event->rules['site7-studio/jobs/<id:[\w\-]+>'] = 'site7-studio/jobs/view';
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
