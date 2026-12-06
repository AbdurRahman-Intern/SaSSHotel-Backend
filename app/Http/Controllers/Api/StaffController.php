<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * StaffController  -  the hotel owner creates logins for his team, with permissions.   (owner only)
 *
 *   GET    /api/staff               the staff users + how many more may be created
 *   GET    /api/staff/permissions   every permission the owner can give (module.view / module.manage)
 *   POST   /api/staff               create a staff user  { name, email, password, permissions: [...] }
 *   PATCH  /api/staff/{id}          change name / e-mail / password / permissions
 *   DELETE /api/staff/{id}          remove the login (its tokens are revoked)
 *
 * At most config('hotel.max_staff_users') = 3 staff users per hotel. Permissions come from spatie/laravel-permission.
 * The tenant comes from the logged-in owner, never from the request.
 */
class StaffController extends Controller
{
    public function index()
    {
        $staff = $this->staffQuery()->orderBy('name')->get();

        return response()->json([
            'data' => $staff->map(fn (User $u) => $this->present($u))->values(),
            'limit' => $this->limit(),
            'used' => $staff->count(),
            'remaining' => max(0, $this->limit() - $staff->count()),
        ]);
    }

    public function permissions()
    {
        return response()->json(['modules' => array_keys(Permissions::MODULES), 'permissions' => Permissions::all()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', \App\Support\PasswordRule::make(), 'max:100'],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        if ($this->staffQuery()->count() >= $this->limit()) {
            throw ValidationException::withMessages(['limit' => "You can create at most {$this->limit()} staff users."]);
        }

        Permissions::ensureExist();
        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->role = 'hotel_staff';
        $user->tenant_id = Tenancy::id();
        $user->save();
        $user->syncPermissions(Permissions::normalize($data['permissions']));
        \App\Models\AuditLog::record('created', "Staff user {$user->name} ({$user->email})", null, [], ['permissions' => Permissions::normalize($data['permissions'])]);

        return response()->json($this->present($user->fresh()), 201);
    }

    public function update(Request $request, string $id)
    {
        $user = $this->staffQuery()->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['sometimes', 'nullable', 'string', \App\Support\PasswordRule::make(), 'max:100'],
            'permissions' => ['sometimes', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        $user->fill(collect($data)->only(['name', 'email'])->all());
        if (! empty($data['password'])) {
            $user->password = $data['password'];
            $user->tokens()->delete(); // a new password logs the person out everywhere
        }
        $user->save();
        if (isset($data['permissions'])) {
            Permissions::ensureExist();
            $user->syncPermissions(Permissions::normalize($data['permissions']));
        }

        \App\Models\AuditLog::record('updated', "Staff user {$user->name} ({$user->email})", null, [], collect($data)->except('password')->all() + (isset($data['password']) ? ['password' => 'changed'] : []));

        return response()->json($this->present($user->fresh()));
    }

    public function destroy(string $id): JsonResponse
    {
        $user = $this->staffQuery()->findOrFail($id);
        $user->tokens()->delete();
        $user->delete();
        \App\Models\AuditLog::record('deleted', "Staff user {$user->name} ({$user->email})");

        return response()->json(null, 204);
    }

    /** Staff users of MY hotel only. (User has no tenant scope, so the condition is written here.) */
    private function staffQuery()
    {
        return User::where('tenant_id', Tenancy::id())->where('role', 'hotel_staff');
    }

    /**
     * How many staff users this hotel may have: the global maximum (3) but never more than the plan allows.
     * Plan `max_users` counts ALL users of the hotel including the owner, so Starter (3 users) = owner + 2 staff.
     */
    private function limit(): int
    {
        $max = (int) config('hotel.max_staff_users', 3);
        $plan = \App\Models\Hotel::find(Tenancy::id())?->plan;

        return $plan ? max(0, min($max, (int) $plan->max_users - 1)) : $max;
    }

    private function present(User $u): array
    {
        return ['id' => (string) $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'permissions' => $u->permissionNames(), 'createdAt' => $u->created_at?->toDateString()];
    }
}
