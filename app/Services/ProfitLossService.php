<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Partner;
use App\Models\ExternalIncome;
use App\Models\SalaryPayment;
use App\Models\StockMovement;

/**
 * ProfitLossService  -  the DETAILED profit / loss report for one month or one year.
 *
 * Every number the owner sees on the Profit & Loss page is built here, with the rows behind it.
 *
 *   FOR EACH EVENT (booking in the period), on its own:
 *       total event revenue            what the client pays minus the photographer's/videographer's share (50/50 by default)
 *     + extra exchanges                hall rent, other miscellaneous charges added to the event
 *     - total event expenses           food from stock (+ fresh/other hawala costs) + the service charge paid to the staff
 *     = profit of the event            (negative = a loss on that event)
 *
 *   NET PROFIT = SUM(event profits) - OFFICE EXPENSES      (negative = LOSS)
 *   i.e. (Total event revenue + Extra exchanges) - Total event expenses - Office expenses.
 *   Office expenses = the expenses the owner typed (rent, electricity ...) + base salaries paid (salary without the
 *   service charge, which is already an event expense). Money from outside sources (external income) is shown as its
 *   own line and added at the end; it is 0 when the owner does not use it.
 *
 * Buying stock is NOT a cost by itself: it becomes a cost when the items are served at an event.
 * Same rules as DashboardService, so the dashboard and this report always agree.
 * Not counted: partner withdrawals, loan repayments and spoilage.
 *
 * PARTNERS: every ACTIVE partner gets  net profit x his share %  (a LOSS is shared in the same way: a negative amount).
 *   The part that no partner owns (100% - the shares) stays with the hotel.
 *
 * The tenant scope on the models limits everything to the logged-in hotel.
 */
class ProfitLossService
{
    public function __construct(private EventProfitService $events) {}

    /**
     * @param  int       $year   e.g. 2026
     * @param  int|null  $month  1-12 for one month, null for the whole year
     */
    public function build(int $year, ?int $month = null): array
    {
        $in = fn (string $ym) => $month === null ? str_starts_with($ym, (string) $year) : $ym === sprintf('%d-%02d', $year, $month);

        // ---- BOOKINGS: value, food served from stock, what remains -------------------------------------
        $bookings = Booking::with(['payments', 'extras'])
            ->whereIn('status', ['pending', 'confirmed', 'completed'])
            ->get()
            ->filter(fn (Booking $b) => $in($b->event_date->format('Y-m')))
            ->sortBy(fn (Booking $b) => $b->event_date->toDateString())
            ->values();
        $events = $this->events->forBookings($bookings);

        $bookingRows = $bookings->map(function (Booking $b) use ($events) {
            $e = $events[$b->id];

            return [
                'reference' => $b->reference,
                'clientName' => $b->client_name,
                'eventDate' => $b->event_date->toDateString(),
                'status' => $b->status,
                'completed' => $b->status === 'completed',
                'guests' => $b->guest_count,
                'bookedTotal' => $e['clientTotal'],       // what the client pays
                'vendorShare' => $e['vendorShare'],
                'decorationShare' => $e['decorationShare'],
                'salonTax' => (float) ($b->salon_tax ?? 0),
                'extraIncome' => (float) $e['extraIncome'],       // photography/videography money that belongs to the vendor
                'vendorName' => $e['vendorName'],
                'revenue' => $e['revenue'],               // total event revenue (hotel's part)
                'extras' => $e['extras'],                 // extra exchanges: hall rent, other charges ...
                'extrasTotal' => $e['extrasTotal'],
                'received' => $this->money($b->received()),
                'foodCost' => $e['foodCost'],             // items served from stock, at stock price
                'foodIssued' => $e['foodIssued'],         // false = still an estimate (stock not issued yet)
                'foodItems' => $e['foodItems'],
                'serviceCharge' => $e['serviceCharge'],   // paid to the staff
                'serviceShares' => $e['serviceShares'],
                'eventExpenses' => $e['expenses'],        // total event expenses
                'profit' => $e['profit'],                 // profit of this event
                'remaining' => $e['profit'],              // old name of `profit`, kept for the existing screens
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
            // Base salary only: the service charge part is already an event expense (no double counting).
            'amount' => $this->money($rows->sum(fn (SalaryPayment $p) => $p->baseNet())),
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
        $clientTotal = $this->money($bookingRows->sum('bookedTotal'));
        $vendorShare = $this->money($bookingRows->sum('vendorShare'));
        $decorationShare = $this->money($bookingRows->sum('decorationShare'));
        $eventRevenue = $this->money($bookingRows->sum('revenue'));
        $extrasTotal = $this->money($bookingRows->sum('extrasTotal'));
        $foodCost = $this->money($bookingRows->sum('foodCost'));
        $serviceCharge = $this->money($bookingRows->sum('serviceCharge'));
        $eventExpenses = $this->money($bookingRows->sum('eventExpenses'));
        $eventsProfit = $this->money($eventRevenue + $extrasTotal - $eventExpenses);   // = sum of the event profits
        $externalIncome = $this->money($externalRows->sum('amount'));
        $expenses = $this->money($expenseRows->sum('amount'));
        $salaryTotal = $this->money($salaries->sum('amount'));
        // Salary payments are informational: salaries have already been entered
        // into the weddings' Extra Expenses Hawalas. No double deduction.
        $officeExpenses = $this->money($expenses);
        $stockTotal = $this->money($stockByItem->sum('amount'));       // information only, NOT a cost
        $profit = $this->money($eventsProfit - $officeExpenses + $externalIncome);

        // ---- PARTNERS: each one gets his % of the profit, or carries his % of the loss ------------
        $partners = Partner::where('status', 'active')->orderBy('full_name')->get()->map(fn (Partner $p) => [
            'id' => $p->id,
            'name' => $p->full_name,
            'sharePercent' => (float) $p->share_percent,
            'amount' => $this->money($profit * $p->share_percent / 100),   // negative = his part of the loss
            'isLoss' => $profit < 0,
        ])->values();
        $partnersShare = $this->money($partners->sum('amount'));

        return [
            'period' => $month === null ? 'year' : 'month',
            'year' => $year,
            'month' => $month,
            'totals' => [
                'bookingRevenue' => $clientTotal,      // what the clients pay (before the vendor's share)
                'vendorShare' => $vendorShare,
                'decorationShare' => $decorationShare,         // photographer / videographer part (not the hotel's money)
                'eventRevenue' => $eventRevenue,       // total event revenue = clients pay - vendor share
                'extras' => $extrasTotal,              // extra exchanges (hall rent, other charges ...)
                'foodCost' => $foodCost,               // items served from stock, at stock price
                'serviceCharge' => $serviceCharge,     // service charge paid to the staff
                'eventExpenses' => $eventExpenses,     // total event expenses = food + service charge
                'eventsProfit' => $eventsProfit,       // (event revenue + extras) - event expenses
                'bookingsProfit' => $eventsProfit,     // old name of `eventsProfit`
                'externalIncome' => $externalIncome,
                'expenses' => $expenses,               // office expenses typed by the owner
                'salaries' => $salaryTotal, // informational only; not subtracted again            // base salaries paid
                'officeExpenses' => $officeExpenses,   // expenses + salaries
                'costs' => $officeExpenses,
                'profit' => $profit,                   // eventsProfit - office expenses (+ external income). Negative = loss
                'isLoss' => $profit < 0,
                'partnersShare' => $partnersShare,                  // what all active partners get (or lose) together
                'hotelShare' => $this->money($profit - $partnersShare), // what stays with the hotel
                'stockPurchased' => $stockTotal,       // information: stock bought in the period (not a cost until served)
                // Cash side, information only: money received so far / still to collect on these bookings.
                'received' => $this->money($bookingRows->sum('received')),
                'outstanding' => $this->money($bookingRows->sum(fn ($r) => max(0, $r['bookedTotal'] - $r['received']))),
            ],
            'bookings' => $bookingRows,
            'partners' => $partners,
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
