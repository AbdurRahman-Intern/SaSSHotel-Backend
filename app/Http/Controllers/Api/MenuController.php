<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\MenuResource;
use App\Models\Menu;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * MenuController  -  /api/menus. A menu has a recipe (`ingredients`).
 * Example of the saved() hook: after the menu row is saved, we replace its child rows.
 */
class MenuController extends TenantCrudController
{
    protected function modelClass(): string { return Menu::class; }
    protected function resourceClass(): string { return MenuResource::class; }
    protected function with(): array { return ['ingredients']; }
    protected function orderBy(): array { return ['name', 'asc']; }

    protected function rules(?string $id): array
    {
        return [
            'name' => ['required', 'string', 'max:255',
                Rule::unique('menus', 'name')->where('tenant_id', Tenancy::id())->ignore($id)],
            'pricePerPerson' => ['required', 'numeric', 'min:0'],
            'ingredients' => ['array'],
            'ingredients.*.inventoryItemId' => ['required', Tenancy::exists('inventory_items')],
            'ingredients.*.formulaType' => ['sometimes', Rule::in(['per_guest', 'per_wedding', 'guest_range'])],
            'ingredients.*.perPerson' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'ingredients.*.fixedQuantity' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'ingredients.*.ranges' => ['sometimes', 'array'],
            'ingredients.*.ranges.*.minGuests' => ['required', 'integer', 'min:1'],
            'ingredients.*.ranges.*.maxGuests' => ['nullable', 'integer', 'min:1'],
            'ingredients.*.ranges.*.perPerson' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
        ];
    }

    /** Replace the recipe lines with what the form sent (simple and safe for small lists). */
    protected function saved(Model $model, array $validated): void
    {
        if (! array_key_exists('ingredients', $validated)) {
            return; // PATCH without ingredients: leave the recipe alone
        }

        // Validate ALL rows before deleting the old recipe.
        $ids = array_column($validated['ingredients'], 'inventoryItemId');
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ingredients' => 'A stock item can appear only once.']);
        }
        foreach ($validated['ingredients'] as $line) {
            $formula = $line['formulaType'] ?? 'per_guest';
            if ($formula === 'per_guest' && (float) ($line['perPerson'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['ingredients' => 'Per-guest quantity must be greater than zero.']);
            }
            if ($formula === 'per_wedding' && (float) ($line['fixedQuantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['ingredients' => 'Per-wedding quantity must be greater than zero.']);
            }
            if ($formula === 'guest_range') {
                $ranges = $line['ranges'] ?? [];
                if (!count($ranges)) {
                    throw ValidationException::withMessages(['ingredients' => 'At least one guest range is required.']);
                }
                usort($ranges, fn ($a, $b) => $a['minGuests'] <=> $b['minGuests']);
                $next = 1;
                foreach ($ranges as $i => $range) {
                    if ($range['minGuests'] !== $next ||
                        ($range['maxGuests'] !== null && $range['maxGuests'] < $range['minGuests']) ||
                        ($range['maxGuests'] === null && $i !== count($ranges) - 1)) {
                        throw ValidationException::withMessages(['ingredients' => 'Guest ranges must start at 1, have no gaps/overlaps, and end with no upper limit.']);
                    }
                    $next = $range['maxGuests'] === null ? 0 : $range['maxGuests'] + 1;
                }
                if ($next !== 0) {
                    throw ValidationException::withMessages(['ingredients' => 'Last guest range must have no upper limit.']);
                }
            }
        }

        $model->ingredients()->delete();
        foreach ($validated['ingredients'] as $line) {
            $model->ingredients()->create([
                'inventory_item_id' => $line['inventoryItemId'],
                'formula_type' => $line['formulaType'] ?? 'per_guest',
                'per_person' => ($line['formulaType'] ?? 'per_guest') === 'per_guest' ? $line['perPerson'] : 0,
                'fixed_quantity' => ($line['formulaType'] ?? 'per_guest') === 'per_wedding' ? $line['fixedQuantity'] : null,
                'guest_ranges' => ($line['formulaType'] ?? 'per_guest') === 'guest_range' ? $line['ranges'] : null,
            ]);
        }
    }
}
