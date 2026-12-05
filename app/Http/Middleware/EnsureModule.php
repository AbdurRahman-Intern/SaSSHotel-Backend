<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * EnsureModule  -  "does this user have the permission for this part of the app?"  (alias `module`)
 *
 *     Route::middleware('module:bookings')->group(...)        GET needs bookings.view, anything else bookings.manage
 *     Route::middleware('module:halls')->...                  uses Permissions::MODULES['halls'] for extra READ access
 *
 * - The hotel owner always passes (they have every permission).
 * - A staff user needs the Spatie permission (`manage` includes `view`).
 * - Reading `halls`, `menus` ... is also allowed with the view permission of the modules listed in Permissions::MODULES
 *   (a receptionist who may create bookings must be able to read the hall and menu lists).
 * Runs after `auth:sanctum` and `role:hotel_owner,hotel_staff`.
 */
class EnsureModule
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.', 'code' => 'unauthenticated'], 401);
        }

        $reading = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        $allowed = $reading
            ? $user->canModule($module, 'view') || collect(Permissions::MODULES[$module] ?? [])->contains(fn ($m) => $user->canModule($m, 'view'))
            : $user->canModule($module, 'manage');

        if (! $allowed) {
            return response()->json([
                'message' => 'You do not have permission for this action.',
                'code' => 'permission_denied',
                'permission' => $module.($reading ? '.view' : '.manage'),
            ], 403);
        }

        return $next($request);
    }
}
