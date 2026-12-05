<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** BookingPayment  -  an extra payment received after the advance. */
class BookingPayment extends Model
{
    use HasUlids, BelongsToTenant, \App\Models\Concerns\Auditable;

    public function auditLabel(): string { return 'Cash payment ' . number_format((float) $this->amount, 2); }

    protected $fillable = ['booking_id', 'paid_on', 'amount', 'method', 'received_by', 'note'];

    protected function casts(): array
    {
        return ['paid_on' => 'date', 'amount' => 'float'];
    }
}
