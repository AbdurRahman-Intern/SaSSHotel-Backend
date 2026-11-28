<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\InventoryItem;
use App\Models\Menu;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * BookingCostService  -  how much FOOD each booking costs, taken from the warehouse.
 *
 *   food cost of a booking = the items served to its guests, each priced at the stock price.
 *
 *   - If the booking's stock was already issued (stock-OUT movements linked to the booking),
 *     the cost is what was really issued: quantity x unit cost at the time of issue.
 *   - If not issued yet (e.g. a draft, or not enough stock), the cost is an ESTIMATE:
 *     recipe per person x guests x today's stock price.   `issued` = false tells which one it is.
 *
 * One call prices many bookings with a fixed number of queries (no query per booking).
 * The profit/loss report and the dashboard both use this, so they always agree.
 */
class BookingCostService
{
    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, array{cost: float, issued: bool, items: array<int, array{item: string, unit: string, quantity: float, cost: float}>}>
     *         keyed by booking id
     */
    public function forBookings(Collection $bookings): array
    {
        if ($bookings->isEmpty()) {
            return [];
        }

        $items = InventoryItem::get()->keyBy('id');
        $issued = StockMovement::where('type', 'out')->whereIn('booking_id', $bookings->pluck('id'))->get()->groupBy('booking_id');
        $menus = Menu::with('ingredients')->whereIn('id', $bookings->pluck('menu_id')->filter()->unique())->get()->keyBy('id');

        $result = [];
        foreach ($bookings as $booking) {
            if ($issued->has($booking->id)) {
                // Real numbers: what was taken out of the warehouse for this booking.
                $lines = $issued[$booking->id]->groupBy('item_id')->map(fn ($rows, $itemId) => $this->line(
                    $items[$itemId] ?? null,
                    $rows->sum('quantity'),
                    $rows->sum(fn ($m) => $m->quantity * $m->unit_cost),
                ))->values();
                $isIssued = true;
            } elseif ($booking->menu_id && isset($menus[$booking->menu_id])) {
                // Estimate: recipe x guests x current stock price.
                $lines = $menus[$booking->menu_id]->ingredients->map(function ($ing) use ($items, $booking) {
                    $item = $items[$ing->inventory_item_id] ?? null;
                    $qty = $ing->per_person * $booking->guest_count;

                    return $this->line($item, $qty, $qty * ($item?->unit_cost ?? 0));
                })->values();
                $isIssued = false;
            } else {
                $lines = collect();
                $isIssued = false;
            }

            $result[$booking->id] = [
                'cost' => round($lines->sum('cost'), 2),
                'issued' => $isIssued,
                'items' => $lines->all(),
            ];
        }

        return $result;
    }

    private function line(?InventoryItem $item, float $quantity, float $cost): array
    {
        return ['item' => $item?->name ?? '-', 'unit' => $item?->unit ?? '', 'quantity' => round($quantity, 2), 'cost' => round($cost, 2)];
    }
}
