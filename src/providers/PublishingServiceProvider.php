<?php

namespace site7\studio\providers;

use site7\studio\services\publishing\Ed25519PackageSigner;
use site7\studio\services\publishing\PublishHistoryService;
use site7\studio\services\publishing\VersionManagerService;
use site7\studio\Site7Studio;

/**
 * Registers what library/publish and signing/* use: package versions,
 * publish history and the package signer.
 */
class PublishingServiceProvider implements ServiceProviderInterface
{
    /**
     * @inheritdoc
     */
    public function register(Site7Studio $plugin): void
    {
        $plugin->set('versionManager', ['class' => VersionManagerService::class]);
        $plugin->set('publishHistory', ['class' => PublishHistoryService::class]);
        $plugin->set('packageSigner', ['class' => Ed25519PackageSigner::class]);
    }
}
