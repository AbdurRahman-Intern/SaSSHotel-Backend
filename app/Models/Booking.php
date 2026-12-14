<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Booking  -  an event reservation.
 *
 * FORMULAS (must match src/lib/domain.ts in the React app):
 *   total     = max(0, guest_count x food_price_per_person + photography + decoration + service_charge + other_charges - discount)
 *   received  = advance_paid + SUM(payments)
 *   remaining = max(0, total - received)
 */
class Booking extends Model
{
    use HasUlids, BelongsToTenant, \App\Models\Concerns\Auditable;

    public function auditLabel(): string { return trim(($this->reference ?? '') . ' - ' . $this->client_name, ' -'); }

    // `reference` is NOT fillable: the server generates it (BookingController / BookingService).
    protected $fillable = [
        'client_name', 'client_phone', 'event_type', 'event_date', 'shift', 'guest_count', 'hall_name',
        'menu_id', 'food_price_per_person', 'photography_price', 'decoration_price', 'service_charge',
        'other_charges', 'salon_tax', 'discount', 'advance_paid', 'status', 'notes','actual_guest_count', 'vendor_name', 'refund_amount', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'completed_at' => 'datetime',
            'guest_count' => 'integer',
            'actual_guest_count' => 'integer',
            'food_price_per_person' => 'float', 'photography_price' => 'float', 'decoration_price' => 'float',
            'service_charge' => 'float', 'other_charges' => 'float', 'salon_tax' => 'float', 'discount' => 'float', 'advance_paid' => 'float', 'refund_amount' => 'float',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(BookingPayment::class);
    }

    /** The "Extra exchanges" of the event (hall rent, other charges ...). Money in. */
    public function extras(): HasMany
    {
        return $this->hasMany(BookingExtra::class)->orderBy('position');
    }

    public function serviceShares(): HasMany
    {
        return $this->hasMany(ServiceChargeShare::class);
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    /** Estimated total of the event. Never below 0, even if the discount is bigger than the price. */
  
public function total(): float
    {
    // Use actual guests if recorded.
    // Otherwise, use the original booked guest count.
    $billingGuests = $this->actual_guest_count
        ?? $this->guest_count;

    // Calculate food amount using billing guests.
    $foodTotal = $billingGuests * $this->food_price_per_person;

    // Add all additional charges.
    $subtotal = $foodTotal
        + $this->photography_price
        + $this->decoration_price
        + $this->service_charge
        + $this->other_charges
        + $this->salon_tax;

    // Deduct discount and prevent negative totals.
    return max(0, $subtotal - $this->discount);
 }

    /** Cash actually received so far. Needs the `payments` relation (eager-load it to avoid N+1 queries). */
    public function received(): float
    {
        return $this->advance_paid + (float) $this->payments->sum('amount');
    }

    /** What the client still owes. Never below 0 (an overpayment does not become a negative balance). */
    public function remaining(): float
    {
        return max(0, $this->total() - $this->received());
    }
    
    public function hawalas(): HasMany
  {
    return $this->hasMany(Hawala::class);
  }
}