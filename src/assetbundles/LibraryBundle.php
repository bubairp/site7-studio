<?php

namespace site7\studio\assetbundles;

use craft\web\AssetBundle;

/**
 * Library page asset bundle: the shared Studio CSS.
 */
class LibraryBundle extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = '@site7/studio/resources';

        $this->depends = [
            Site7StudioBundle::class,
        ];

        parent::init();
    }
}
