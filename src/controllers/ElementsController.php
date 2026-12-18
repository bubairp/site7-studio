<?php

namespace site7\studio\controllers;

use Craft;
use craft\web\Controller;
use site7\studio\models\Settings;
use site7\studio\services\elements\ElementSwitch;
use site7\studio\Site7Studio;
use yii\web\Response;

/**
 * Site7 Studio → Elements (Site7 Engine docs/28 §3): every builder element with an on/off switch.
 * Off leaves it out of the Add lists (CP and Page Studio) and Agent 7; pages that have it keep it.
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

        $rows = [];
        foreach ($types as $type) {
            $rows[] = [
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
            // Project config: read-only where admin changes are off, and when config/site7-studio.php sets it
            'canChange' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges
                && !in_array('elementsOff', Settings::overriddenKeys(), true),
        ]);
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
