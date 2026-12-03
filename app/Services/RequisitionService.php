<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\InventoryItem;
use App\Models\Menu;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * RequisitionService  -  the warehouse "hawala" (requisition) for one booking.
 *
 *   required quantity of an ingredient = perPerson x guestCount
 *
 * preview() only calculates. issue() really takes the goods out of stock (through StockService).
 */
class RequisitionService
{
    public function __construct(private StockService $stock) {}

    /**
     * Calculate the lines for a booking. Used by the hawala page before the user confirms.
     *
     * @return array<int, array{itemId:string, name:string, unit:string, required:float, available:float, enough:bool}>
     */
    public function preview(Booking $booking): array
    {
        if (! $booking->menu_id) {
            return []; // no menu chosen -> nothing to issue
        }

        $menu = Menu::with('ingredients')->find($booking->menu_id);
        if (! $menu) {
            return [];
        }

        $items = \App\Models\InventoryItem::whereIn('id', $menu->ingredients->pluck('inventory_item_id'))->get()->keyBy('id');

        return $menu->ingredients->map(function ($ing) use ($booking, $items) {
            $item = $items[$ing->inventory_item_id] ?? null;
            $required = $ing->quantityForGuests((int) $booking->guest_count);

            return [
                'itemId' => $ing->inventory_item_id,
                'name' => $item?->name ?? 'Unknown',
                'unit' => $item?->unit ?? '',
                'required' => $required,
                'available' => $item?->quantity ?? 0,
                'enough' => $item !== null && $item->quantity >= $required,
            ];
        })->values()->all();
    }

    /**
     * Makes the warehouse match the booking, in ONE all-or-nothing step. Safe to call many times.
     *
     *   - draft / cancelled / no menu  -> nothing is held for it (anything issued before is put back)
     *   - pending / confirmed / completed with a menu
     *        items needed = menu recipe x guest count
     *        already exactly issued       -> nothing to do
     *        otherwise                    -> put back what was issued, then take out the new amounts
     *        not enough stock for a line  -> nothing is taken; the shortages are returned so the owner can buy stock
     *
     * Called automatically when a booking is created, edited or cancelled.
     *
     * @return array{status: string, shortages: array<int, array{name: string, unit: string, required: float, available: float}>}
     *         status: issued | shortage | draft | none
     */
    public function sync(Booking $booking): array
    {
        return DB::transaction(function () use ($booking) {
            $wanted = in_array($booking->status, ['pending', 'confirmed', 'completed'], true) && $booking->menu_id;
            $lines = $wanted ? $this->preview($booking) : [];

            if (! $wanted || $lines === []) {
                $this->release($booking);

                return ['status' => $booking->status === 'draft' ? 'draft' : 'none', 'shortages' => []];
            }

            // Already issued exactly as needed? Then there is nothing to change.
            $issued = StockMovement::where('type', 'out')->where('booking_id', $booking->id)->get()
                ->groupBy('item_id')->map(fn ($rows) => round($rows->sum('quantity'), 2));
            $same = $issued->count() === count($lines)
                && collect($lines)->every(fn ($l) => abs(($issued[$l['itemId']] ?? -1) - $l['required']) < 0.005);
            if ($same) {
                return ['status' => 'issued', 'shortages' => []];
            }

            // Put the old issue back first, then check the stock again.
            $this->release($booking);
            $lines = $this->preview($booking);

            $shortages = collect($lines)->filter(fn ($l) => ! $l['enough'])->map(fn ($l) => [
                'name' => $l['name'], 'unit' => $l['unit'], 'required' => $l['required'], 'available' => (float) $l['available'],
            ])->values()->all();
            if ($shortages !== []) {
                return ['status' => 'shortage', 'shortages' => $shortages];
            }

            foreach ($lines as $line) {
                $this->stock->stockOut([
                    'itemId' => $line['itemId'],
                    'quantity' => $line['required'],
                    'date' => now()->toDateString(),
                    'reference' => "{$booking->event_type} - {$booking->client_name}",
                    'bookingId' => $booking->id,
                ]);
            }

            return ['status' => 'issued', 'shortages' => []];
        });
    }

    /** Puts everything issued for this booking back into the warehouse and removes those stock-out rows. */
    public function release(Booking $booking): void
    {
        StockMovement::where('type', 'out')->where('booking_id', $booking->id)->get()->each(function (StockMovement $m) {
            $item = InventoryItem::lockForUpdate()->find($m->item_id);
            if ($item) {
                $item->quantity += $m->quantity;
                $item->save();
            }
            $m->delete();
        });
    }

    /** The manual "Send to warehouse" button. Same as sync(), so it can never issue the same booking twice. */
    public function issue(Booking $booking): int
    {
        $result = $this->sync($booking);

        return $result['status'] === 'issued' ? count($this->preview($booking)) : 0;
    }
}
