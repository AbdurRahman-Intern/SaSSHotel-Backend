<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Hawala;
use App\Models\HawalaAddition;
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
        // Confirmed fresh Hawalas carry separately purchased meat/vegetable costs.
        // Godam Hawala is already represented by stock-out movements; never count it twice.
        $freshHawalas = Hawala::whereIn('booking_id', $bookings->pluck('id'))
            ->where('status', 'confirmed')
            ->whereIn('type', ['meat', 'vegetables'])
            ->get()->groupBy('booking_id');

        $otherHawalas = HawalaAddition::whereIn('booking_id',$bookings->pluck('id'))->get()->groupBy('booking_id');
        $result = [];
        foreach ($bookings as $booking) {
            // Extra wedding issues have their own reference prefix. The cost of those
            // goods is always actual. It must not replace the estimated cost of the
            // original recipe when the regular Godam Hawala is still unconfirmed.
            $bookingMovements = $issued->get($booking->id, collect());
            $regularMovements = $bookingMovements->reject(
                fn ($m) => (str_starts_with((string) $m->reference, 'EXTRA-WEDDING-') || str_starts_with((string) $m->reference, 'HAWALA-EXTRA-'))
            );
            $extraMovements = $bookingMovements->filter(
                fn ($m) => (str_starts_with((string) $m->reference, 'EXTRA-WEDDING-') || str_starts_with((string) $m->reference, 'HAWALA-EXTRA-'))
            );

            if ($regularMovements->isNotEmpty()) {
                // Godam issued: actual cost of ALL stock-outs (regular plus extra).
                $lines = $bookingMovements->groupBy('item_id')->map(
                    fn ($rows, $itemId) => $this->line(
                        $items[$itemId] ?? null,
                        (float) $rows->sum('quantity'),
                        (float) $rows->sum(fn ($m) => $m->quantity * $m->unit_cost),
                    )
                )->values();
                $isIssued = true;
            } elseif ($booking->menu_id && isset($menus[$booking->menu_id])) {
                // Before Godam confirmation, retain the recipe estimate.
                $lines = $menus[$booking->menu_id]->ingredients->map(function ($ing) use ($items, $booking) {
                    $item = $items[$ing->inventory_item_id] ?? null;
                    $qty = $ing->quantityForGuests((int) $booking->guest_count);
                    return $this->line($item, $qty, $qty * ($item?->unit_cost ?? 0));
                })->values();
                $isIssued = false;
            } else {
                $lines = collect();
                $isIssued = false;
            }

            // Extra issues before the standard Godam Hawala are charged separately.
            // After regular Godam is confirmed, they are already inside the ALL movements branch.
            if ($regularMovements->isEmpty()) {
                foreach ($extraMovements->groupBy('item_id') as $itemId => $rows) {
                    $lines->push($this->line(
                        $items[$itemId] ?? null,
                        (float) $rows->sum('quantity'),
                        (float) $rows->sum(fn ($m) => $m->quantity * $m->unit_cost),
                    ));
                }
            }

            // Add actual fresh-item costs only after their Hawalas are confirmed.
            // No inventory deduction is performed here.
            foreach ($freshHawalas->get($booking->id, collect()) as $hawala) {
                foreach (($hawala->lines ?? []) as $line) {
                    $lines->push([
                        'item' => ($line['name'] ?? '-').' ('.$hawala->type.')',
                        'unit' => $line['unit'] ?? '',
                        'quantity' => round((float) ($line['quantity'] ?? 0), 2),
                        'cost' => round((float) ($line['cost'] ?? 0), 2),
                    ]);
                }
            }
            // Dairy, additional meat/vegetables and extra expenses are cost only; Godam
            // additions are already counted via physical stock-out movements.
            foreach ($otherHawalas->get($booking->id, collect()) as $hawala) {
                if ($hawala->type === 'godam') continue;
                foreach (($hawala->lines ?? []) as $line) {
                    $lines->push([
                        'item'=>($line['name'] ?? '-').' ('.$hawala->type.($hawala->kind==='extra' ? ' extra' : '').')',
                        'unit'=>$line['unit']??'', 'quantity'=>(float)($line['quantity']??0), 'cost'=>(float)($line['cost']??0),
                    ]);
                }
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
