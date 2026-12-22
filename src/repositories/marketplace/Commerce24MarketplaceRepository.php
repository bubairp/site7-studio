<?php

namespace site7\studio\repositories\marketplace;

use Craft;
use craft\helpers\FileHelper;
use site7\studio\interfaces\MarketplaceRepositoryInterface;
use site7\studio\models\commerce\CommerceApiException;
use site7\studio\services\commerce\CommerceClient;
use site7\studio\Site7Studio;

/**
 * Downloads packages (the Theme and designs) from Commerce24 into a local
 * cache directory, so everything downstream (validation, checksum
 * verification, import) works on an ordinary .s7pkg file. Used by
 * LibraryDistribution (first download) and LibraryUpdater (updates); the
 * catalog itself is read by LibraryDistribution::catalog().
 */
class Commerce24MarketplaceRepository implements MarketplaceRepositoryInterface
{
    public CommerceClient $client;

    public function __construct(?CommerceClient $client = null)
    {
        $this->client = $client ?? Site7Studio::getInstance()->commerceClient;
    }

    /**
     * @inheritdoc
     */
    public function getHandle(): string
    {
        return 'commerce24';
    }

    /**
     * @inheritdoc
     */
    public function getName(): string
    {
        return 'Commerce24 Repository';
    }

    /**
     * @inheritdoc
     */
    public function fetchPackage(string $handle, ?string $version = null): string
    {
        if (!$this->client->isConfigured()) {
            throw new \Exception('Commerce24 is not configured.');
        }

        $cacheDir = Craft::getAlias('@storage') . '/site7-studio/commerce24-cache';
        FileHelper::createDirectory($cacheDir);
        $destination = $cacheDir . '/' . $handle . ($version ? "-{$version}" : '') . '.s7pkg';

        // download(), not request(): request() caches GET responses, which
        // put whole archives into Craft's cache and could serve a stale one.
        try {
            $this->client->download("/marketplace/download/{$handle}" . ($version ? "?version={$version}" : ''), $destination);
        } catch (CommerceApiException $e) {
            throw new \Exception("Could not download '{$handle}' from the Commerce24 Repository: " . $e->getMessage(), 0, $e);
        }

        return $destination;
    }
}
