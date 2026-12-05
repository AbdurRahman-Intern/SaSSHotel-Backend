<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Auditable  -  add `use Auditable;` to a model and every create / update / delete is written to the audit log
 * (who, what, old -> new values). Only changed columns are stored on update.
 * A model may define `auditLabel(): string` to describe the row in words (otherwise "Booking #id").
 */
trait Auditable
{
    protected static function bootAuditable(): void
    {
        static::created(fn (Model $m) => static::audit('created', $m, [], $m->getAttributes()));
        static::updated(function (Model $m) {
            $new = $m->getChanges();
            $old = array_intersect_key($m->getOriginal(), $new);
            static::audit('updated', $m, $old, $new);
        });
        static::deleted(fn (Model $m) => static::audit('deleted', $m, $m->getOriginal(), []));
    }

    private static function audit(string $event, Model $m, array $old, array $new): void
    {
        $hide = array_flip(AuditLog::HIDDEN);
        $old = array_diff_key($old, $hide);
        $new = array_diff_key($new, $hide);
        if ($event === 'updated' && $new === []) {
            return; // only timestamps changed
        }
        $label = method_exists($m, 'auditLabel') ? $m->auditLabel() : null;
        AuditLog::record($event, $label, $m, $old, $new);
    }
}
