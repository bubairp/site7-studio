<?php

namespace site7\studio\assetbundles;

use craft\web\AssetBundle;

/**
 * Library → Add to library: the shared Studio CSS and "Make preview" (docs/64 §5). modern-screenshot
 * (lib/modern-screenshot, MIT) is published with it and loaded into the preview page's iframe, not here.
 */
class LibraryPublishBundle extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = '@site7/studio/resources';

        $this->depends = [
            Site7StudioBundle::class,
        ];

        $this->js = [
            'js/library-preview.js',
        ];

        parent::init();
    }
}
