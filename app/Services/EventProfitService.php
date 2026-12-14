<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Hotel;
use App\Models\BookingExtraIncome;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * EventProfitService  -  profit or loss of EACH event, one by one.
 *
 *   Total event revenue   = customer invoice minus external photography and flower decoration shares
 *                           (photography money is split, normally 50/50: out of 20,000 the hotel keeps 10,000)
 *   + Extra exchanges     = hall rent, other miscellaneous charges ... added to the event (money in)
 *   - Total event expenses = food served from the warehouse + fresh/other hawala costs   (BookingCostService)
 *                          + the service charge paid to the staff                         (ServiceChargeService)
 *   = PROFIT OF THE EVENT   (negative = loss)
 *
 * The report then does:  net profit = SUM(event profits) - office expenses   (see ProfitLossService).
 * The dashboard uses the same numbers, so both always agree.
 */
class EventProfitService
{
    public function __construct(private BookingCostService $food, private ServiceChargeService $service) {}

    /** The vendor percentage of the hotel (Settings). */
    public function vendorPercent(): float
    {
        $hotel = Hotel::find(Tenancy::id());

        return (float) ($hotel->vendor_share_percent ?? config('hotel.vendor_share_percent'));
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @return array<string, array<string, mixed>>  keyed by booking id
     */
    public function forBookings(Collection $bookings): array
    {
        if ($bookings->isEmpty()) {
            return [];
        }
        $bookings = EloquentCollection::make($bookings->all());
        $bookings->loadMissing(['extras', 'payments']);
        $food = $this->food->forBookings($bookings);
        $service = $this->service->forBookings($bookings);
        $extraIncomes = BookingExtraIncome::whereIn('booking_id', $bookings->pluck('id'))->get()->groupBy('booking_id');
        $vendorPct = $this->vendorPercent();
        $out = [];

        foreach ($bookings as $b) {
            $clientTotal = $b->total();
            $vendorShare = round($b->photography_price * $vendorPct / 100, 2);
            // Flower decoration: 50% remains with hotel, 50% goes to the decorator.
            $decorationShare = round($b->decoration_price * 0.50, 2);
            // Keep the shares distinct in the report: photography and floral decoration. 
            $revenue = round($clientTotal - $vendorShare - $decorationShare, 2);
            $extras = $b->extras->map(fn ($x) => ['id' => $x->id, 'label' => $x->label, 'amount' => round($x->amount, 2)])->values()->all();
            $extraRows = $extraIncomes->get($b->id, collect());
            foreach ($extraRows as $income) {
                $extras[] = ['id' => $income->id, 'label' => 'عاید اضافی: '.$income->description, 'amount' => round((float) $income->amount, 2)];
            }
            $extrasTotal = round($b->extras->sum('amount') + $extraRows->sum('amount'), 2);
            $foodCost = round($food[$b->id]['cost'], 2);
            // Service and salary costs were already recorded in Extra Expenses Hawala.
            // Keep staff allocations in the response for information but do not deduct again.
            $serviceCost = 0;
            $expenses = round($foodCost + $serviceCost, 2);

            $out[$b->id] = [
                'clientTotal' => round($clientTotal, 2),
                'vendorShare' => $vendorShare,
                'decorationShare' => $decorationShare,
                'extraIncome' => round($extraRows->sum('amount'), 2),             // belongs to the photographer / videographer
                'vendorName' => $b->vendor_name,
                'revenue' => $revenue,                     // total event revenue (hotel's part)
                'extras' => $extras,
                'extrasTotal' => $extrasTotal,
                'foodCost' => $foodCost,
                'foodIssued' => $food[$b->id]['issued'],
                'foodItems' => $food[$b->id]['items'],
                'serviceCharge' => $serviceCost,           // paid to the staff
                'serviceShares' => $service[$b->id]['shares'],
                'serviceFinal' => $service[$b->id]['final'],
                'expenses' => $expenses,                   // total event expenses
                'profit' => round($revenue + $extrasTotal - $expenses, 2),
            ];
        }

        return $out;
    }
}