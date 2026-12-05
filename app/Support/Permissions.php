<?php

namespace App\Support;

use Spatie\Permission\Models\Permission;

/**
 * Permissions  -  what a hotel STAFF user may do. Built on spatie/laravel-permission.
 *
 * One pair of permissions per module:
 *     bookings.view     see the pages and data of the module (GET requests)
 *     bookings.manage   create / change / delete in the module (POST, PUT, PATCH, DELETE requests)
 * `manage` always includes `view` (the UI and the middleware both treat it that way).
 *
 * The hotel OWNER has every permission automatically and is the only one who creates staff logins (max 3, see
 * config/hotel.php). Super admins never use these.
 */
class Permissions
{
    public const GUARD = 'web';

    /** module key => modules whose *.view permission also lets the user READ it (e.g. the booking form needs halls + menus) */
    public const MODULES = [
        'dashboard' => [],
        'bookings' => [],
        'halls' => ['bookings'],
        'menus' => ['bookings'],
        'inventory' => ['bookings', 'menus'],
        'employees' => ['salaries'],
        'salaries' => [],
        'partners' => [],
        'loans' => [],
        'income' => [],
        'expenses' => [],
        'reports' => [],
    ];

    /** @return list<string> every permission name, e.g. ['dashboard.view', 'dashboard.manage', 'bookings.view', ...] */
    public static function all(): array
    {
        $names = [];
        foreach (array_keys(self::MODULES) as $module) {
            $names[] = "$module.view";
            $names[] = "$module.manage";
        }

        return $names;
    }

    /** Creates the permission rows when they do not exist yet (safe to call many times). */
    public static function ensureExist(): void
    {
        foreach (self::all() as $name) {
            Permission::findOrCreate($name, self::GUARD);
        }
    }

    /**
     * Keeps only valid names and adds the implied ones: a `x.manage` brings `x.view`.
     *
     * @param  array<int, string>  $names
     * @return list<string>
     */
    public static function normalize(array $names): array
    {
        $valid = array_intersect($names, self::all());
        foreach ($valid as $n) {
            if (str_ends_with($n, '.manage')) {
                $valid[] = substr($n, 0, -7).'.view';
            }
        }

        return array_values(array_unique($valid));
    }
}
