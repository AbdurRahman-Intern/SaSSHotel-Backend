<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * AuditLog  -  "who did what, when" inside ONE hotel. Rows are only ever added, never edited.
 * Written automatically by the Auditable trait; AuditLog::record() is for custom events (login, backup, export ...).
 */
class AuditLog extends Model
{
    use HasUlids, BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'user_name', 'event', 'subject_type', 'subject_id', 'label', 'old_values', 'new_values', 'ip'];

    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime'];
    }

    /** Never log these columns (secrets) and ignore bookkeeping columns in the diff. */
    public const HIDDEN = ['password', 'remember_token', 'updated_at', 'created_at'];

    public static function record(string $event, ?string $label = null, ?Model $subject = null, array $old = [], array $new = []): ?self
    {
        $user = Auth::user();
        if (! $user instanceof User || $user->tenant_id === null) {
            return null; // seeders, console commands and the platform admin are not hotel actions
        }

        return static::create([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'event' => $event,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'label' => $label,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'ip' => request()?->ip(),
        ]);
    }
}
