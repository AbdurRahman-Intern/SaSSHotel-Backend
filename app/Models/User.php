<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * User  -  a person who can log in (Super Admin or Hotel Owner).
 *
 * This REPLACES the default app/Models/User.php that ships with Laravel.
 * `HasApiTokens` (Sanctum) gives us $user->createToken('name') for the login endpoint.
 *
 * NOTE: User deliberately does NOT use BelongsToTenant. The login lookup must find users
 * before anyone is authenticated, and the super admin has no tenant.
 */
class User extends Authenticatable
{
    use HasApiTokens, HasRoles, Notifiable;

    /** Spatie guard the permissions are stored under (API tokens are checked through Sanctum, permissions are guard 'web'). */
    protected string $guard_name = 'web';

    /** @var list<string>|null */
    private ?array $permissionCache = null;

    /** Columns that may be mass-assigned (User::create([...])). */
    protected $fillable = ['name', 'email', 'password', 'role', 'tenant_id'];

    /** Never include these when the model is turned into JSON. */
    protected $hidden = ['password', 'remember_token'];

    /** E-mails are always stored trimmed and in lower case ("Ali@Mail.com" == "ali@mail.com"). */
    protected function email(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            set: fn ($v) => is_string($v) ? mb_strtolower(trim($v)) : $v,
        );
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed', // automatically bcrypt-hashes when you assign a plain password
        ];
    }

    /** $user->hotel : the hotel this owner runs (null for the super admin). */
    public function hotel(): BelongsTo
    {
        return $this->belongsTo(Hotel::class, 'tenant_id');
    }

    public function isOwner(): bool
    {
        return $this->role === 'hotel_owner';
    }

    public function isStaff(): bool
    {
        return $this->role === 'hotel_staff';
    }

    /** Owner: always yes. Staff: needs the Spatie permission ("bookings.view" / "bookings.manage"; manage includes view). */
    public function canModule(string $module, string $level): bool
    {
        if ($this->isOwner()) {
            return true;
        }
        if (! $this->isStaff()) {
            return false;
        }
        $names = $level === 'view' ? ["$module.view", "$module.manage"] : ["$module.manage"];

        return count(array_intersect($names, $this->permissionNames())) > 0;
    }

    /** @return list<string> permission names for the UI (the owner gets all of them) */
    public function permissionNames(): array
    {
        if ($this->isOwner()) {
            return \App\Support\Permissions::all();
        }

        // Cached per request: it is asked on every guarded route.
        return $this->isStaff() ? ($this->permissionCache ??= $this->getAllPermissions()->pluck('name')->values()->all()) : [];
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }
}
