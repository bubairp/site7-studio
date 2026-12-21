<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\services\PackageManagerService;
use site7\studio\Site7Studio;

class PackageActionController extends Controller
{
    /**
     * @inheritdoc
     */
    public $defaultAction = 'install';

    /**
     * Installs a package.
     */
    public function actionInstall()
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');

        $handle = Craft::$app->getRequest()->getRequiredBodyParam('handle');

        if (Site7Studio::getInstance()->packageManager->setsUpTheSite($handle)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'A Theme or Starter Kit sets up the whole site: install it from Site7 Studio → Install.'));
            return $this->redirectToPostedUrl();
        }

        if (!Site7Studio::getInstance()->commercePackages->canInstallOrEnable($handle)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'This package is not included in your current plan. Upgrade from Account & License to install it.'));
            return $this->redirectToPostedUrl();
        }
        try {
            Site7Studio::getInstance()->commercePackages->assertWithinPackageLimit($handle);
        } catch (\Exception $e) {
            Craft::$app->getSession()->setError($e->getMessage());
            return $this->redirectToPostedUrl();
        }

        $packageManager = Site7Studio::getInstance()->packageManager;
        $success = $packageManager->installPackage($handle);

        if ($success) {
            $warnings = $packageManager->getLastInstallWarnings();
            if (!empty($warnings)) {
                Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package installed with warnings: ') . implode(' ', $warnings));
            } else {
                Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package installed successfully.'));
            }
        } else {
            $reason = $packageManager->getLastInstallError();
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Could not install package.') . ($reason ? ' ' . $reason : ''));
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Enables a package.
     */
    public function actionEnable()
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');

        $handle = Craft::$app->getRequest()->getRequiredBodyParam('handle');

        if (!Site7Studio::getInstance()->commercePackages->canInstallOrEnable($handle)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'This package is not included in your current plan. Upgrade from Account & License to enable it.'));
            return $this->redirectToPostedUrl();
        }

        $success = Site7Studio::getInstance()->packageManager->enablePackage($handle);

        if ($success) {
            Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package enabled successfully.'));
        } else {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Could not enable package.'));
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Disables a package.
     */
    public function actionDisable()
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');

        $handle = Craft::$app->getRequest()->getRequiredBodyParam('handle');

        if ($this->setUpTheSite($handle)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Cannot disable package. A Starter Kit or Theme set up this site: its pages, structure and files stay either way.'));
            return $this->redirectToPostedUrl();
        }

        // Phase 7.2 Safety Check
        $usage = Site7Studio::getInstance()->packageUsage->getUsage($handle);
        if (!empty($usage)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Cannot disable package. It is currently in use by ' . count($usage) . ' entries.'));
            return $this->redirectToPostedUrl();
        }

        $success = Site7Studio::getInstance()->packageManager->disablePackage($handle);
        
        if ($success) {
            Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package disabled successfully.'));
        } else {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Could not disable package.'));
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Removes a package.
     */
    public function actionRemove()
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');

        $handle = Craft::$app->getRequest()->getRequiredBodyParam('handle');

        if ($this->setUpTheSite($handle)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Cannot remove package. A Starter Kit or Theme set up this site: its pages, structure and files stay either way.'));
            return $this->redirectToPostedUrl();
        }

        // Phase 7.2 Safety Check
        $usage = Site7Studio::getInstance()->packageUsage->getUsage($handle);
        if (!empty($usage)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Cannot remove package. It is currently in use by ' . count($usage) . ' entries.'));
            return $this->redirectToPostedUrl();
        }

        // Deletes what the package generated, keeps it in the Library.
        $success = Site7Studio::getInstance()->packageManager->uninstallPackage($handle);

        if ($success) {
            $warnings = Site7Studio::getInstance()->packageManager->getLastDeleteWarnings();
            Craft::$app->getSession()->setNotice(Craft::t('site7-studio', $warnings
                ? 'Package removed. Some of its Craft resources were left in place because they are still used elsewhere: ' . implode(' ', $warnings)
                : 'Package removed successfully. It stays in the Library - Install it again any time.'));
        } else {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Could not remove package.'));
        }

        return $this->redirectToPostedUrl();
    }

    /**
     * Permanently deletes a package (its DB record and its folder on disk).
     */
    public function actionDelete()
    {
        $this->requirePostRequest();

        $handle = Craft::$app->getRequest()->getRequiredBodyParam('handle');

        // Deleting is normally Dev-Mode-only (Package Authoring), but a user
        // who captured a Template themselves via "Save as Template" (open
        // to everyone) can also delete that specific Template in production.
        if (!Site7Studio::isDevMode()) {
            $record = Site7Studio::getInstance()->packageManager->getPackageByHandle($handle);
            $isOwnTemplate = $record
                && $record->type === 'template'
                && $record->creatorId !== null
                && (int)$record->creatorId === (int)Craft::$app->getUser()->getId();
            if (!$isOwnTemplate) {
                throw new \yii\web\ForbiddenHttpException('You are not permitted to delete this package.');
            }
        }

        $usage = Site7Studio::getInstance()->packageUsage->getUsage($handle);
        if (!empty($usage)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Cannot delete package. It is currently in use by ' . count($usage) . ' entries.'));
            return $this->redirectToPostedUrl();
        }

        $success = Site7Studio::getInstance()->packageManager->deletePackage($handle);

        if ($success) {
            $warnings = Site7Studio::getInstance()->packageManager->getLastDeleteWarnings();
            if (!empty($warnings)) {
                Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package deleted. Some of its Craft resources were left in place because they are still used elsewhere: ') . implode(' ', $warnings));
            } else {
                Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package deleted successfully.'));
            }
            return $this->redirect('site7-studio/sections');
        }

        Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Could not delete package.'));
        return $this->redirectToPostedUrl();
    }

    /**
     * Removes a package from the Library without ever touching the live
     * Craft resources it's linked to - the safe undo for "imported the
     * wrong Section/Entry Type by mistake." Dev-Mode-only, no Template
     * carve-out (unlike actionDelete()) since Templates aren't imported
     * from live Craft resources in the first place.
     */
    public function actionDetach()
    {
        $this->requirePostRequest();
        $this->requirePermission('managePackages');

        if (!Site7Studio::isDevMode()) {
            throw new \yii\web\ForbiddenHttpException('You are not permitted to detach this package.');
        }

        $handle = Craft::$app->getRequest()->getRequiredBodyParam('handle');

        // Detaching a Section takes its block type out of the page builder,
        // which would hide the blocks pages use - same check as Delete.
        $usage = Site7Studio::getInstance()->packageUsage->getUsage($handle);
        if (!empty($usage)) {
            Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Cannot detach package. It is currently in use by ' . count($usage) . ' entries.'));
            return $this->redirectToPostedUrl();
        }

        $success = Site7Studio::getInstance()->packageManager->detachPackage($handle);

        if ($success) {
            Craft::$app->getSession()->setNotice(Craft::t('site7-studio', 'Package detached. Its live Craft Section/Entry Type/Fields were left untouched.'));
            return $this->redirect('site7-studio/sections');
        }

        Craft::$app->getSession()->setError(Craft::t('site7-studio', 'Could not detach package.'));
        return $this->redirectToPostedUrl();
    }

    /**
     * A Starter Kit or Theme, once installed, is how this site was set up:
     * disabling or removing it changes nothing on the site and only makes
     * the Install and Updates screens treat it as not installed.
     */
    private function setUpTheSite(string $handle): bool
    {
        $packageManager = Site7Studio::getInstance()->packageManager;

        return $packageManager->setsUpTheSite($handle)
            && PackageManagerService::hasSetUpTheSite($packageManager->getPackageByHandle($handle));
    }
}
