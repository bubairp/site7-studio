<?php

namespace site7\studio\providers;

use site7\studio\Site7Studio;
use site7\studio\services\ConfigService;
use site7\studio\services\LogService;
use site7\studio\services\CacheService;
use site7\studio\services\PackageManagerService;
use site7\studio\services\MarketplaceService;
use site7\studio\services\sitekit\SiteKitContent;
use site7\studio\services\support\CommandJobs;
use site7\studio\services\synchronization\InstalledFileBaselineService;
use site7\studio\services\synchronization\PackageUpdatePlanner;

/**
 * Class CoreServiceProvider
 *
 * Registers the Core Infrastructure (Config, Logging, Cache) and the
 * package services the Theme and designs use.
 */
class CoreServiceProvider implements ServiceProviderInterface
{
    /**
     * @inheritdoc
     */
    public function register(Site7Studio $plugin): void
    {
        $plugin->set('configService', [
            'class' => ConfigService::class,
        ]);

        $plugin->set('log', [
            'class' => LogService::class,
        ]);

        $plugin->set('cache', [
            'class' => CacheService::class,
        ]);

        $plugin->set('packageManager', [
            'class' => PackageManagerService::class,
        ]);

        $plugin->set('marketplace', [
            'class' => MarketplaceService::class,
        ]);

        $plugin->set('siteKitContent', [
            'class' => SiteKitContent::class,
        ]);

        $plugin->set('commandJobs', [
            'class' => CommandJobs::class,
        ]);

        $plugin->set('installedFileBaseline', [
            'class' => InstalledFileBaselineService::class,
        ]);

        $plugin->set('packageUpdatePlanner', [
            'class' => PackageUpdatePlanner::class,
        ]);
    }
}
