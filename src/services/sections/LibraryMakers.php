<?php

namespace site7\studio\services\sections;

use Craft;
use craft\elements\User;
use craft\helpers\App;
use yii\web\ForbiddenHttpException;

/**
 * Who may add to the library (docs/64 §2): an admin whose email is on the SITE7_LIBRARY_MAKERS list in the
 * server's .env, comma separated; an entry starting with "@" lets a whole email domain in. Without the list
 * (every client site) nobody may, and the Library box and pages stay hidden. Being an admin is not enough:
 * a client can be an admin of their own site.
 */
final class LibraryMakers
{
    public const ENV = 'SITE7_LIBRARY_MAKERS';

    /** @return string[] the list from .env, lower case */
    public static function list(): array
    {
        $value = App::env(self::ENV);

        return self::parse(is_string($value) ? $value : '');
    }

    /** @return string[] */
    public static function parse(string $value): array
    {
        return array_values(array_filter(array_map(fn ($v) => strtolower(trim($v)), preg_split('/[\s,]+/', $value) ?: [])));
    }

    /** Whether an email is on the list: the same address, or its domain as "@domain". */
    public static function matches(string $email, array $list): bool
    {
        $email = strtolower(trim($email));
        if ($email === '' || !str_contains($email, '@')) {
            return false;
        }
        foreach ($list as $item) {
            if ($item === '') {
                continue;
            }
            if (str_starts_with($item, '@') ? str_ends_with($email, $item) : $email === $item) {
                return true;
            }
        }

        return false;
    }

    public static function allows(?User $user): bool
    {
        return $user !== null && $user->admin && self::matches((string) $user->email, self::list());
    }

    /** The signed-in user (in the control panel) may add to the library. */
    public static function current(): bool
    {
        return self::allows(Craft::$app->getUser()->getIdentity());
    }

    public static function require(): void
    {
        if (!self::current()) {
            throw new ForbiddenHttpException('Only the library team may add to the library.');
        }
    }
}
