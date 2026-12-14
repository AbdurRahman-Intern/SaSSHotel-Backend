<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Booking { id, reference, clientName, ... payments:[{date, amount}] ... }
 * `total`, `received`, `remaining` are also sent (server = source of truth); the React demo mode calculates the same numbers in src/lib/domain.ts.
 */
class BookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'clientName' => $this->client_name,
            'clientPhone' => $this->client_phone,
            'eventType' => $this->event_type,
            'eventDate' => $this->event_date?->toDateString(),
            'shift' => $this->shift,
            'guestCount' => $this->guest_count,
            'actualGuestCount' => $this->actual_guest_count,
            'hallName' => $this->hall_name,
            'menuId' => $this->menu_id,
            'foodPricePerPerson' => $this->food_price_per_person,
            'photographyPrice' => $this->photography_price,
            'decorationPrice' => $this->decoration_price,
            'serviceCharge' => $this->service_charge,
            'otherCharges' => $this->other_charges,
            'salonTax' => (float) ($this->salon_tax ?? 0),
            'discount' => $this->discount,
            'advancePaid' => $this->advance_paid,
            'payments' => $this->payments->map(fn ($p) => ['date' => $p->paid_on->toDateString(), 'amount' => $p->amount, 'method' => $p->method ?? 'cash', 'note' => $p->note])->values(),
            'status' => $this->status,
            'completedAt' => $this->completed_at?->toIso8601String(),
            'vendorName' => $this->vendor_name,
            'extras' => $this->relationLoaded('extras') ? $this->extras->map(fn ($x) => ['label' => $x->label, 'amount' => $x->amount])->values() : [],
            'total' => round($this->total(), 2),
            'received' => round($this->received(), 2),
            'remaining' => (float) round($this->remaining(), 2),
            'refundAmount' => (float) $this->refund_amount,
            'cancelReason' => $this->cancel_reason,
            'serviceShares' => $this->relationLoaded('serviceShares')
                ? $this->serviceShares->map(fn ($x) => ['employeeId' => $x->employee_id, 'employee' => $x->employee?->full_name ?? '', 'amount' => $x->amount])->values()
                : [],
            'notes' => $this->notes,
            'createdAt' => $this->created_at?->toDateString(),
        ];
    }
}
