<?php

namespace site7\studio\services\sections;

use Craft;
use craft\elements\Entry;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;

/**
 * "Check" before a package goes to the library (docs/64 §3): the package is made in a scratch folder and looked
 * at. Errors stop "Add to library" (nothing in it, a bad handle, a version not after the library's); warnings are
 * shown and it may still go (links that point nowhere, pictures that go with it, files left out, no preview).
 */
final class PackageCheck
{
    /**
     * @return array{errors: string[], warnings: string[], elements: string[], images: int, size: int, leftOut: string[], links: int}
     */
    public function check(Entry $root, string $handle, string $version, ?array $package, ?bool $hasPreview = null): array
    {
        $out = ['errors' => [], 'warnings' => [], 'elements' => [], 'images' => 0, 'size' => 0, 'leftOut' => [], 'links' => 0];
        if (!LibraryFolder::validHandle($handle)) {
            $out['errors'][] = Craft::t('site7-studio', 'The handle must be lower case words joined by dashes, like “service-card”.');
        }
        if (!PackageVersion::valid($version)) {
            $out['errors'][] = Craft::t('site7-studio', 'The version must look like 1.0.0.');
        } elseif ($package && !PackageVersion::newer($version, (string) ($package['manifest']['version'] ?? '0.0.0'))) {
            $out['errors'][] = Craft::t('site7-studio', 'The version must be after the library’s {version}.', ['version' => $package['manifest']['version'] ?? '0.0.0']);
        }
        if ($out['errors']) {
            return $out;
        }

        $scratch = Craft::$app->getPath()->getRuntimePath() . '/site7-studio/library-check/' . StringHelper::randomString(10);
        try {
            $manifest = (new PackageWriter())->write($root, $scratch, $handle, ['version' => $version]);
            $content = Json::decode((string) file_get_contents("$scratch/$handle/content.json"));
            $out['size'] = self::folderSize("$scratch/$handle");
        } catch (\Throwable $e) {
            $out['errors'][] = Craft::t('site7-studio', 'It couldn’t be made: {message}', ['message' => $e->getMessage()]);

            return $out;
        } finally {
            FileHelper::removeDirectory($scratch);
        }

        $out['elements'] = $manifest['elements'] ?? [];
        $out['images'] = count($manifest['images'] ?? []);
        $out['leftOut'] = $manifest['leftOut'] ?? [];
        $out['links'] = self::nowhereLinks($content);

        if (!($content['rows'] ?? [])) {
            $out['errors'][] = Craft::t('site7-studio', 'There is nothing in it yet.');
        } elseif (!$out['elements']) {
            $out['errors'][] = Craft::t('site7-studio', 'It has no elements yet.');
        }
        if ($out['links']) {
            $out['warnings'][] = Craft::t('site7-studio', '{count, plural, =1{1 link points} other{# links point}} nowhere (#): pages of this site mean nothing on another one. Fine for a button the site points later.', ['count' => $out['links']]);
        }
        if ($out['images']) {
            $out['warnings'][] = Craft::t('site7-studio', '{count, plural, =1{1 picture goes} other{# pictures go}} with it. Only ours, or ones under a free licence, may be handed on.', ['count' => $out['images']]);
        }
        if ($out['leftOut']) {
            $out['warnings'][] = Craft::t('site7-studio', 'Left out (over 2 MB, the site adds its own): {list}.', ['list' => implode(', ', $out['leftOut'])]);
        }
        $dir = $package['dir'] ?? null;
        if (!($hasPreview ?? ($dir && is_file($dir . '/' . LibraryFolder::PREVIEW)))) {
            $out['warnings'][] = Craft::t('site7-studio', 'It has no preview picture yet.');
        }

        return $out;
    }

    /**
     * Links that point nowhere: a Link field set to "#" (a page of this site, made portable), or an href="#" in
     * rich text.
     */
    public static function nowhereLinks(array $content): int
    {
        $count = 0;
        array_walk_recursive($content, function ($value, $key) use (&$count) {
            if (is_string($value)) {
                $count += preg_match_all('/href=(["\'])#\1/i', $value);
            }
        });
        $walk = function (array $node) use (&$walk, &$count): void {
            if (($node['type'] ?? null) === 'url' && ($node['value'] ?? null) === '#') {
                $count++;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($content);

        return $count;
    }

    private static function folderSize(string $dir): int
    {
        $size = 0;
        foreach (FileHelper::findFiles($dir) as $file) {
            $size += (int) filesize($file);
        }

        return $size;
    }
}
