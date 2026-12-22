<?php

namespace site7\studio\services\commerce;

use Craft;
use craft\base\Component;
use site7\studio\interfaces\CommerceClientInterface;
use site7\studio\models\commerce\CommerceApiException;
use site7\studio\Site7Studio;

/**
 * Backs the Packages tab's downloads part: Commerce24's own download/purchase
 * history, plus (on the site the Theme is built on) this site's local
 * .s7pkg export history, read straight off disk.
 */
class DownloadService extends Component
{
    public CommerceClientInterface $client;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        if (!isset($this->client)) {
            $this->client = Site7Studio::getInstance()->commerceClient;
        }
    }

    /**
     * Purchased packages available to download again from Commerce24 - real
     * installable SITE7 Studio packages only ('type' => 'package'). See
     * getPurchasedAddOns() for the other half of the same /downloads/purchased
     * response: Commerce24 is documented (Phase 24) as the source of truth
     * for "Purchased Packages" and "Purchased Add-ons" as two distinct
     * things, but until now this only ever exposed one flattened list with
     * no way to tell them apart.
     */
    public function getPurchasedPackages(): array
    {
        return $this->filterPurchasedByType('package');
    }

    /**
     * Purchased add-ons from Commerce24 - not installable SITE7 Studio
     * packages (no manifest, nothing the Package Engine can install), e.g.
     * a support tier or a service entitlement. Kept separate from
     * getPurchasedPackages() rather than merged, since "download and
     * install" never applies to these the way it does a package.
     */
    public function getPurchasedAddOns(): array
    {
        return $this->filterPurchasedByType('addon');
    }

    private function filterPurchasedByType(string $type): array
    {
        $items = $this->fetch('/downloads/purchased')['packages'] ?? [];
        return array_values(array_filter($items, fn($item) => ($item['type'] ?? 'package') === $type));
    }

    /**
     * Commerce24's record of past downloads for this account, only for
     * packages this site still has (the Theme and designs in its Library):
     * downloads of removed package types are left out. Newest first, at most
     * $limit rows.
     */
    public function getDownloadHistory(int $limit = 20): array
    {
        $handles = array_flip(array_map(
            fn($record) => $record->handle,
            Site7Studio::getInstance()->packageManager->getAllPackages()
        ));
        $downloads = array_values(array_filter(
            $this->fetch('/downloads/history')['downloads'] ?? [],
            fn($item) => is_array($item) && isset($handles[$item['handle'] ?? ''])
        ));
        usort($downloads, fn($a, $b) => (strtotime((string)($b['date'] ?? '')) ?: 0) <=> (strtotime((string)($a['date'] ?? '')) ?: 0));

        return array_slice($downloads, 0, $limit);
    }

    /**
     * This site's local .s7pkg export history: the files in
     * storage/site7-studio/exports/ of packages this site still has (the
     * Theme and designs), newest first, at most $limit. Local-only; never
     * calls Commerce24.
     */
    public function getExportHistory(int $limit = 20): array
    {
        $handles = array_flip(array_map(
            fn($record) => $record->handle,
            Site7Studio::getInstance()->packageManager->getAllPackages()
        ));
        $exports = array_values(array_filter(
            $this->listLocalArchives(Craft::getAlias('@storage') . '/site7-studio/exports'),
            fn($item) => isset($handles[self::exportHandle($item['fileName'])])
        ));

        return array_slice($exports, 0, $limit);
    }

    /** The package handle of an export file name: <handle>-<version>-<YmdHis>.s7pkg */
    public static function exportHandle(string $fileName): string
    {
        return (string)preg_replace('/-\d+\.\d+\.\d+(?:[-+][\w.]+)?-\d{14}\.s7pkg$/', '', $fileName);
    }

    private function listLocalArchives(string $directory): array
    {
        $files = glob($directory . '/*.s7pkg') ?: [];
        usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));

        return array_map(fn($file) => [
            'fileName' => basename($file),
            'size' => filesize($file) ?: 0,
            'date' => date('Y-m-d H:i:s', filemtime($file)),
        ], $files);
    }

    private function fetch(string $endpoint): array
    {
        if (!$this->client->isConfigured()) {
            return [];
        }

        try {
            return $this->client->request('GET', $endpoint);
        } catch (CommerceApiException $e) {
            Craft::warning("Could not fetch {$endpoint} from Commerce24: " . $e->getMessage(), 'site7-studio');
            return [];
        }
    }
}
