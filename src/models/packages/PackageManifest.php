<?php

namespace site7\studio\models\packages;

use craft\base\Model;

/**
 * Represents the data defined inside a package's manifest.json. Library
 * packages are a Theme or a design (docs/60); section and card packages are
 * a separate system (services/sections).
 */
class PackageManifest extends Model
{
    /** The package types the Library installs. */
    public const TYPES = ['theme', 'design'];

    public string $schemaVersion = '1';
    public string $type = '';
    public string $handle = '';
    public string $name = '';
    public string $version = '1.0.0';
    public string $author = '';
    public string $description = '';
    public ?string $category = null;
    public array $tags = [];
    public array $compatibility = [];
    public array $dependencies = [];

    /** Library packages this one needs, by kind: {themes: string[]} (a design needs its Theme). */
    public array $requires = [];
    public ?string $preview = null;

    // --- Publishing metadata ---

    /** A friendlier name than the internal $name, for catalog display. Falls back to $name when blank. */
    public ?string $displayName = null;
    public ?string $company = null;
    public ?string $website = null;
    public ?string $supportUrl = null;
    public ?string $documentationUrl = null;

    /** e.g. 'MIT', 'GPL-3.0', 'Proprietary' - free text, not validated against an SPDX list. */
    public ?string $license = null;

    /** free, premium, private or enterprise (library/pricing). */
    public string $pricingType = 'free';

    public ?string $minimumCraftVersion = null;
    public ?string $minimumSite7Version = null;

    /** @var string[] Search/discovery keywords, distinct from $tags. */
    public array $keywords = [];

    /**
     * Explicit package-owned files (docs/21), each {sourcePath, targetPath, type}:
     * sourcePath relative to the package's own directory, targetPath relative
     * to the Craft install root (a frontend source file, never PHP - see
     * PackageManagerService::isAllowedOwnedFileTarget()).
     *
     * @var array<int, array{sourcePath: string, targetPath: string, type: string}>
     */
    public array $ownedFiles = [];

    /**
     * Keys this model doesn't have (an older manifest's capture data) are
     * left out instead of failing, so any manifest still reads.
     */
    public function __construct($config = [])
    {
        parent::__construct(array_intersect_key((array)$config, array_flip(array_keys(get_class_vars(static::class)))));
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['type', 'handle', 'name', 'version', 'schemaVersion'], 'required'];
        $rules[] = [['type', 'handle', 'name', 'version', 'schemaVersion', 'author', 'description', 'category', 'preview'], 'string'];
        $rules[] = [['compatibility', 'dependencies', 'tags', 'requires', 'keywords', 'ownedFiles'], 'safe'];
        $rules[] = [['displayName', 'company', 'website', 'supportUrl', 'documentationUrl', 'license', 'pricingType', 'minimumCraftVersion', 'minimumSite7Version'], 'string'];
        return $rules;
    }
}
