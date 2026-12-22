<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\models\Settings;
use site7\studio\services\elements\ElementSwitch;
use site7\studio\services\elements\ElementSync;
use site7\studio\Site7Studio;
use yii\web\Response;

/**
 * Site7 Studio → Elements (Site7 Engine docs/28 §3): every builder element with an on/off switch.
 * Off leaves it out of the Add lists (CP and Page Studio) and Agent 7; pages that have it keep it.
 * Elements the Theme package has new or changed are offered as Add / Update (ElementSync).
 */
class ElementsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission('manageElements');

        return true;
    }

    public function actionIndex(): Response
    {
        $types = ElementSwitch::elements();
        $usage = ElementSwitch::usage(array_map(fn ($t) => (int) $t->id, $types));
        $off = ElementSwitch::off();
        $sync = ElementSync::compare();

        $rows = [];
        foreach ($types as $type) {
            $rows[] = [
                'sync' => $sync[$type->handle]['status'] ?? null,
                'changes' => $sync[$type->handle]['changes'] ?? [],
                'handle' => $type->handle,
                'name' => Craft::t('site', $type->name),
                'icon' => $type->icon,
                'color' => $type->color?->value,
                'on' => !in_array($type->handle, $off, true),
                'used' => $usage[(int) $type->id] ?? 0,
            ];
        }
        $system = array_values(array_filter($rows, fn ($r) => in_array($r['handle'], ElementSwitch::SYSTEM, true)));
        $optional = array_values(array_filter($rows, fn ($r) => !in_array($r['handle'], ElementSwitch::SYSTEM, true)));

        return $this->renderTemplate('site7-studio/elements/index', [
            'system' => $system,
            'optional' => $optional,
            'offCount' => count(array_filter($optional, fn ($r) => !$r['on'])),
            // In the Theme, not on this site yet (or blocked by a handle taken here)
            'fresh' => array_values(array_filter($sync, fn ($r) => in_array($r['status'], [ElementSync::NEW, ElementSync::CONFLICT], true))),
            'theme' => ElementSync::package() ? ['name' => ElementSync::package()['name'], 'version' => ElementSync::package()['version']] : null,
            // Project config: read-only where admin changes are off, and when config/site7-studio.php sets it
            'canChange' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges
                && !in_array('elementsOff', Settings::overriddenKeys(), true),
        ]);
    }

    /** Adds a new element from the Theme, or updates a changed one. */
    public function actionApply(): ?Response
    {
        $this->requirePostRequest();
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new \yii\web\ForbiddenHttpException('Elements can only be added or updated where admin changes are allowed.');
        }
        $handle = (string) $this->request->getRequiredBodyParam('handle');
        try {
            $this->setSuccessFlash(ElementSync::apply($handle));
        } catch (\Throwable $e) {
            Craft::error("Element {$handle} from the Theme: {$e->getMessage()}", 'site7-studio');
            $this->setFailFlash($e->getMessage());
        }

        return $this->redirect('site7-studio/elements');
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges || in_array('elementsOff', Settings::overriddenKeys(), true)) {
            throw new \yii\web\ForbiddenHttpException('Elements can only be switched where admin changes are allowed.');
        }

        // Every element has a switch; an off switch sends an empty value
        $sent = (array) $this->request->getBodyParam('elements', []);
        // System elements have no switch and are never off
        $known = array_diff(array_map(fn ($t) => $t->handle, ElementSwitch::elements()), ElementSwitch::SYSTEM);
        $off = array_values(array_filter($known, fn ($h) => array_key_exists($h, $sent) && !$sent[$h]));

        $plugin = Site7Studio::getInstance();
        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, Settings::mergeWithStored(['elementsOff' => $off]))) {
            $this->setFailFlash(Craft::t('site7-studio', 'Couldn’t save the elements.'));

            return null;
        }
        $this->setSuccessFlash(Craft::t('site7-studio', 'Elements saved.'));

        return $this->redirectToPostedUrl();
    }
}
