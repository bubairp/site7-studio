<?php

namespace site7\studio\models\commerce;

use craft\base\Model;

/**
 * A plan definition as reported by Commerce24 (Starter/Professional/Business/
 * Enterprise or any future plan Commerce24 introduces). Nothing in
 * SITE7 Studio hardcodes plan names or their entitlements - everything
 * shown comes from what Commerce24 returned (PlanService).
 */
class PlanInfo extends Model
{
    /**
     * Feature handles Commerce24 may still send for things Site7 Studio no
     * longer has (page templates, Starter Kits, the Marketplace screen).
     * Kept in $features as sent, but never shown.
     */
    public const REMOVED_FEATURES = ['templates', 'starterKits', 'marketplace'];

    public string $handle = '';
    public string $name = '';

    /** @var string[] Feature flag handles this plan grants, as Commerce24 sends them. */
    public array $features = [];

    /** @var string[] Package handles included with this plan at no extra cost. */
    public array $includedPackages = [];

    public ?int $websiteLimit = null;
    public ?int $userLimit = null;
    public ?int $storageLimit = null;
    /** Packages a site may install beyond its Theme (the Theme doesn't count); null = unlimited. */
    public ?int $packageLimit = null;
    public bool $apiAccess = false;
    /** Still sent by Commerce24; not shown (the Marketplace screen is gone). */
    public bool $marketplaceAccess = false;
    public ?string $supportLevel = null;
    public ?string $updateChannel = null;

    /**
     * Keys Commerce24 adds later are ignored, so an older plugin keeps
     * reading plans instead of failing on an unknown property.
     */
    public function __construct($config = [])
    {
        parent::__construct(array_intersect_key($config, array_flip(array_keys(get_class_vars(static::class)))));
    }

    /**
     * @inheritdoc
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['handle', 'name'], 'required'];
        $rules[] = [['handle', 'name', 'supportLevel', 'updateChannel'], 'string'];
        $rules[] = [['features', 'includedPackages'], 'safe'];
        $rules[] = [['websiteLimit', 'userLimit', 'storageLimit', 'packageLimit'], 'integer'];
        $rules[] = [['apiAccess', 'marketplaceAccess'], 'boolean'];
        return $rules;
    }

    /**
     * The features to show for this plan: $features without the ones for
     * removed parts of Site7 Studio (REMOVED_FEATURES).
     *
     * @return string[]
     */
    public function getShownFeatures(): array
    {
        return array_values(array_diff($this->features, self::REMOVED_FEATURES));
    }
}
