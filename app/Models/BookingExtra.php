<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** BookingExtra  -  one line of an event's "Extra exchanges" (hall rent, other miscellaneous charges ...). Money IN. */
class BookingExtra extends Model
{
    use HasUlids, BelongsToTenant;

    protected $fillable = ['booking_id', 'label', 'amount', 'position'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'position' => 'integer'];
    }
}
