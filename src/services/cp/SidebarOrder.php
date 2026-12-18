<?php

namespace site7\studio\services\cp;

use craft\events\RegisterCpNavItemsEvent;
use craft\web\twig\variables\Cp;
use yii\base\Event;

/**
 * The CP sidebar's order on a Site7 site (Site7 Engine docs/28 §7): Menus sits right
 * under Entries and Assets, where editors look for it, instead of at the very end.
 *
 * Attached from Craft::$app->onInit(), after every plugin's init(): plugins that add
 * their item from this same event (Simple RP Menus, Payments) have done so by then.
 */
final class SidebarOrder
{
    /** Simple RP Menus' sidebar item, moved up to sit after Assets. */
    private const MOVE_UP = 'simplerpmenu';
    private const AFTER = 'assets';

    public static function attach(): void
    {
        Event::on(Cp::class, Cp::EVENT_REGISTER_CP_NAV_ITEMS, function (RegisterCpNavItemsEvent $event) {
            $event->navItems = self::order(array_values($event->navItems));
        });
    }

    /** The items with MOVE_UP right after AFTER (unchanged when either is missing). */
    public static function order(array $items): array
    {
        $from = array_search(self::MOVE_UP, array_column($items, 'url'), true);
        if ($from === false || array_search(self::AFTER, array_column($items, 'url'), true) === false) {
            return $items;
        }
        [$move] = array_splice($items, $from, 1);
        $after = array_search(self::AFTER, array_column($items, 'url'), true);
        array_splice($items, $after + 1, 0, [$move]);

        return $items;
    }
}
