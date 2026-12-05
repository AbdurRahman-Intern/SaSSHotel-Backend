<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** ServiceChargeShare  -  what one eligible employee gets from the service charge of one completed event. */
class ServiceChargeShare extends Model
{
    use HasUlids, BelongsToTenant;

    protected $fillable = ['booking_id', 'employee_id', 'month', 'percent', 'amount'];

    protected function casts(): array
    {
        return ['percent' => 'float', 'amount' => 'float'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
