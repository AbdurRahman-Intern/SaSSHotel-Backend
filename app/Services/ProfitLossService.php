<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExternalIncome;
use App\Models\SalaryPayment;
use App\Models\StockMovement;

/**
 * ProfitLossService  -  the DETAILED profit / loss report for one month or one year.
 *
 * Every number the owner sees on the Profit & Loss page is built here, with the rows behind it.
 *
 *   FOR EACH BOOKING (event in the period):
 *       booking value                 what the client pays (guests x food price + photography + ... - discount)
 *     - food served from stock        the menu items for its guests, at the stock price (BookingCostService)
 *     = what remains of the booking   (the booking's profit; negative = a loss on that booking)
 *
 *   BOOKINGS PROFIT = the sum of "what remains" over all bookings
 *   NET PROFIT      = BOOKINGS PROFIT + external income - expenses - salaries paid     (negative = LOSS)
 *
 * Buying stock is NOT a cost by itself: the money is in the warehouse. It becomes a cost when the items
 * are served at a booking (that is the "food served" above). Stock bought is only shown as information.
 * Same rules as DashboardService, so the dashboard and this report always agree.
 * Not counted: partner withdrawals, loan repayments and spoilage.
 *
 * The tenant scope on the models limits everything to the logged-in hotel.
 */
class ProfitLossService
{
    public function __construct(private BookingCostService $foodCosts) {}

    /**
     * @param  int       $year   e.g. 2026
     * @param  int|null  $month  1-12 for one month, null for the whole year
     */
    public function build(int $year, ?int $month = null): array
    {
        $in = fn (string $ym) => $month === null ? str_starts_with($ym, (string) $year) : $ym === sprintf('%d-%02d', $year, $month);

        // ---- BOOKINGS: value, food served from stock, what remains -------------------------------------
        $bookings = Booking::with('payments')
            ->whereIn('status', ['pending', 'confirmed', 'completed'])
            ->get()
            ->filter(fn (Booking $b) => $in($b->event_date->format('Y-m')))
            ->sortBy(fn (Booking $b) => $b->event_date->toDateString())
            ->values();
        $food = $this->foodCosts->forBookings($bookings);

        $bookingRows = $bookings->map(function (Booking $b) use ($food) {
            $cost = $food[$b->id];
            $value = $this->money($b->total());

            return [
                'reference' => $b->reference,
                'clientName' => $b->client_name,
                'eventDate' => $b->event_date->toDateString(),
                'guests' => $b->guest_count,
                'bookedTotal' => $value,
                'received' => $this->money($b->received()),
                'foodCost' => $this->money($cost['cost']),     // items served from stock, at stock price
                'foodIssued' => $cost['issued'],                // false = still an estimate (stock not issued yet)
                'foodItems' => $cost['items'],
                'remaining' => $this->money($value - $cost['cost']), // what remains of this booking = its profit
            ];
        })->values();

        // ---- INCOME: external ---------------------------------------------------------------
        $externalRows = ExternalIncome::get()->filter(fn ($x) => $in($x->received_on->format('Y-m')));
        $externalBySource = $externalRows->groupBy('source')->map(fn ($rows, $source) => [
            'source' => $source, 'count' => $rows->count(), 'amount' => $this->money($rows->sum('amount')),
        ])->sortByDesc('amount')->values();

        // ---- COSTS: expenses, grouped by the category the owner typed ----------------------------
        $expenseRows = Expense::get()->filter(fn ($x) => $in($x->spent_on->format('Y-m')));
        $expensesByCategory = $expenseRows->groupBy('category')->map(fn ($rows, $cat) => [
            'category' => $cat,
            'amount' => $this->money($rows->sum('amount')),
            'entries' => $rows->sortBy(fn ($x) => $x->spent_on->toDateString())->map(fn ($x) => [
                'date' => $x->spent_on->toDateString(), 'description' => $x->description, 'amount' => $this->money($x->amount),
            ])->values(),
        ])->sortByDesc('amount')->values();

        // ---- COSTS: salaries (paid only, net pay) -------------------------------------------------
        $names = Employee::pluck('full_name', 'id');
        $salaryRows = SalaryPayment::where('status', 'paid')->get()->filter(fn (SalaryPayment $p) => $in($p->month));
        $salaries = $salaryRows->groupBy('employee_id')->map(fn ($rows, $employeeId) => [
            'employee' => $names[$employeeId] ?? '-',
            'months' => $rows->count(),
            'amount' => $this->money($rows->sum(fn (SalaryPayment $p) => $p->net())),
        ])->sortByDesc('amount')->values();

        // ---- COSTS: stock purchases (stock-in) ----------------------------------------------------
        $purchaseRows = StockMovement::with('item')->where('type', 'in')->get()->filter(fn ($m) => $in($m->moved_on->format('Y-m')));
        $stockByItem = $purchaseRows->groupBy('item_id')->map(function ($rows) {
            $first = $rows->first();

            return [
                'item' => $first->item?->name ?? '-',
                'unit' => $first->item?->unit ?? '',
                'quantity' => $this->money($rows->sum('quantity')),
                'amount' => $this->money($rows->sum(fn ($m) => $m->quantity * $m->unit_cost)),
            ];
        })->sortByDesc('amount')->values();

        // ---- TOTALS -------------------------------------------------------------------------------
        $bookingRevenue = $this->money($bookingRows->sum('bookedTotal'));
        $foodCost = $this->money($bookingRows->sum('foodCost'));
        $bookingsProfit = $this->money($bookingRevenue - $foodCost);   // sum of "what remains" of every booking
        $externalIncome = $this->money($externalRows->sum('amount'));
        $expenses = $this->money($expenseRows->sum('amount'));
        $salaryTotal = $this->money($salaries->sum('amount'));
        $stockTotal = $this->money($stockByItem->sum('amount'));       // information only, NOT a cost
        $costs = $this->money($expenses + $salaryTotal);               // costs besides the food served
        $profit = $this->money($bookingsProfit + $externalIncome - $costs);

        return [
            'period' => $month === null ? 'year' : 'month',
            'year' => $year,
            'month' => $month,
            'totals' => [
                'bookingRevenue' => $bookingRevenue,   // booking values (what the clients pay)
                'foodCost' => $foodCost,               // items served from stock, at stock price
                'bookingsProfit' => $bookingsProfit,   // = revenue - food = sum of what remains of each booking
                'externalIncome' => $externalIncome,
                'expenses' => $expenses,
                'salaries' => $salaryTotal,
                'costs' => $costs,                     // expenses + salaries
                'profit' => $profit,                   // bookingsProfit + external - expenses - salaries. Negative = loss
                'isLoss' => $profit < 0,
                'stockPurchased' => $stockTotal,       // information: stock bought in the period (not a cost until served)
                // Cash side, information only: money received so far / still to collect on these bookings.
                'received' => $this->money($bookingRows->sum('received')),
                'outstanding' => $this->money($bookingRows->sum(fn ($r) => max(0, $r['bookedTotal'] - $r['received']))),
            ],
            'bookings' => $bookingRows,
            'externalIncome' => $externalBySource,
            'expensesByCategory' => $expensesByCategory,
            'salaries' => $salaries,
            'stockPurchases' => $stockByItem,
        ];
    }

    private function money(float|int $v): float
    {
        return round((float) $v, 2);
    }
}
