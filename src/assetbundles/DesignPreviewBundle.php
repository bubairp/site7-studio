<?php

namespace site7\studio\assetbundles;

use craft\web\AssetBundle;

/** The front-end bar of a design preview (services/design/DesignPreviewBar). Its own CSS only; no CP assets. */
class DesignPreviewBundle extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = '@site7/studio/resources';
        $this->css = ['css/design-preview.css'];

        parent::init();
    }
}
