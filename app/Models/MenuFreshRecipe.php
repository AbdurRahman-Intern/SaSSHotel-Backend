<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuFreshRecipe extends Model
{
    protected $fillable = [
        'menu_id',
        'type',
        'name',
        'unit',
        'per_person',
        'default_unit_price',
        'formula_type','fixed_quantity','guest_ranges',
    ];

    protected function casts(): array
    {
        return [
            'per_person' => 'float',
            'default_unit_price' => 'decimal:2',
            'fixed_quantity' => 'float', 'guest_ranges' => 'array',
        ];
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }
}