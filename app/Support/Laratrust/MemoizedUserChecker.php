<?php

namespace App\Support\Laratrust;

use Laratrust\Checkers\User\UserDefaultChecker;
use WeakMap;

/**
 * Laratrust reads the user's roles from the cache **once per name** in a single check:
 * `role:branch-admin|super-admin|accountant|employee` on one route is four reads, and each is a
 * full query because the cache store here is the database.
 *
 * So the result is kept on **the user instance itself** in a `WeakMap`: the next request creates a
 * new instance and reads again, and the old instance is collected with its value without a leak.
 * Changing roles goes through `flushCache()`, which clears what was kept as well — so no old role
 * lingers after a change.
 *
 * The user's own permissions are kept the same way: a products manager's screens ask for several of
 * them in one request (Task 312).
 */
class MemoizedUserChecker extends UserDefaultChecker
{
    /** @var WeakMap<object, array<array-key, mixed>>|null */
    private static ?WeakMap $roles = null;

    /** @var WeakMap<object, array<array-key, mixed>>|null */
    private static ?WeakMap $permissions = null;

    protected function userCachedRoles(): array
    {
        self::$roles ??= new WeakMap;

        return self::$roles[$this->user] ??= parent::userCachedRoles();
    }

    public function userCachedPermissions(): array
    {
        self::$permissions ??= new WeakMap;

        return self::$permissions[$this->user] ??= parent::userCachedPermissions();
    }

    public function currentUserFlushCache(): void
    {
        self::$roles?->offsetUnset($this->user);
        self::$permissions?->offsetUnset($this->user);

        parent::currentUserFlushCache();
    }
}
