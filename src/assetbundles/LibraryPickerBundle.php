<?php

namespace site7\studio\assetbundles;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\assets\matrix\MatrixAsset;

/** "Add from library" in the builder field (Site7 Engine docs/28 §7). */
class LibraryPickerBundle extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = '@site7/studio/resources';
        $this->depends = [CpAsset::class, MatrixAsset::class];
        $this->js = ['js/library-picker.js'];
        $this->css = ['css/library-picker.css'];

        parent::init();
    }

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);
        if ($view instanceof \craft\web\View) {
            $view->registerTranslations('site7-studio', [
                'Add from library', 'Search', 'Loading…', 'Cancel', 'No sections in the library yet.', 'Uses an element that is switched off',
                'Installs first', 'Not installed', 'The library couldn’t be loaded.', 'Adding “{title}”…', 'It couldn’t be added.', '“{title}” added.',
            ]);
        }
    }
}
