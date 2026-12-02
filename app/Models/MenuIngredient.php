<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class MenuIngredient extends Model
{
    protected $fillable = [
        'menu_id', 'inventory_item_id', 'per_person',
        'formula_type', 'fixed_quantity', 'guest_ranges',
    ];

    protected function casts(): array
    {
        return [
            'per_person' => 'float',
            'fixed_quantity' => 'float',
            'guest_ranges' => 'array',
        ];
    }

    /** Standard Godam quantity for one booking. Never uses actual_guest_count. */
    public function quantityForGuests(int $guestCount): float
    {
        if ($this->formula_type === 'per_wedding') {
            return round((float) $this->fixed_quantity, 2);
        }

        if ($this->formula_type === 'guest_range') {
            foreach (($this->guest_ranges ?? []) as $range) {
                if ($guestCount >= (int) $range['minGuests'] &&
                    ($range['maxGuests'] === null || $guestCount <= (int) $range['maxGuests'])) {
                    return round($guestCount * (float) $range['perPerson'], 2);
                }
            }
            throw ValidationException::withMessages([
                'guestCount' => 'No standard ingredient range covers this booking.',
            ]);
        }

        return round($guestCount * (float) $this->per_person, 2);
    }
}
