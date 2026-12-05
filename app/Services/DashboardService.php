<?php

namespace App\Services;

use App\Http\Resources\BookingResource;
use App\Http\Resources\InventoryItemResource;
use App\Models\Booking;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\ExternalIncome;
use App\Models\InventoryItem;
use App\Models\Loan;
use App\Models\SalaryPayment;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * DashboardService  -  calculates every number on the hotel owner's dashboard.
 *
 * WHERE IT IS USED
 *   DashboardController (GET /api/dashboard?year=2026)  ->  DashboardService::build($year)  ->  JSON.
 *   The React page shows the result directly (type `DashboardStatistics` in src/types/index.ts).
 *
 * THIS IS A PORT OF src/services/dashboard.service.ts
 *   The React prototype calculated the dashboard in the browser. This class does the same maths on the
 *   server, so both give IDENTICAL numbers. If you change a rule here, change it in the other file too,
 *   until the React version is removed.
 *
 * TENANT SAFETY
 *   Every model used here (Booking, Expense ...) has the BelongsToTenant trait, so each query is
 *   automatically limited to the logged-in hotel. This class never mentions a tenant id.
 *
 * KEY DEFINITIONS (write them down, accountants will ask)
 *   "live" booking     = status pending, confirmed or completed. Draft and cancelled bookings do NOT count.
 *   "income"           = CASH RECEIVED on bookings (advance + later payments) + external income (parking ...).
 *                        It is NOT the contract value. Contract value ("booked revenue") belongs in Reports.
 *   "expenses"         = rows of the expenses table only. Salaries are reported separately.
 *   "salaries"         = salary payments with status "paid", NET pay, grouped by the salary's own month (YYYY-MM).
 *   "bookingRevenue"   = total event revenue of live bookings by event month: what clients pay MINUS the photographer's/
 *                        videographer's share (50/50 by default). "extras" = extra exchanges (hall rent, other charges).
 *   "foodCost"         = items served to the guests from the warehouse, at stock price (BookingCostService).
 *                        Stock is taken out automatically when a booking is saved (menu recipe x guests).
 *   "serviceCharge"    = service charge paid to the eligible staff (an event expense, see ServiceChargeService).
 *   "profit"           = (bookingRevenue + extras) - (foodCost + serviceCharge) + external income - office expenses - base salaries.
 *                        NEGATIVE = LOSS.
 *                        Same as ProfitLossService: the sum of what remains of every booking, plus the rest.
 *   "stock"            = stock BOUGHT in the month. Information only: buying stock is not a cost until it is served
 *                        (otherwise the same food would be counted twice).
 *   "income"           = CASH received (bookings + external). Shown on the income chart; not used for profit.
 *   NOT counted anywhere: partner withdrawals and loan repayments (they are not operating costs).
 *
 * PERFORMANCE NOTE
 *   For clarity we load the rows into PHP "Collections" and calculate there (easy to read and debug).
 *   That is fine for one hotel's data (thousands of rows). If it ever becomes slow, replace a method with a SQL
 *   query that uses SUM() / GROUP BY. The public output stays the same, so nothing else has to change.
 */
class DashboardService
{
    public function __construct(private EventProfitService $events) {}

    /**
     * Builds the whole dashboard.
     *
     * @param  int  $year  the year of the yearly numbers and the chart (default: this year)
     * @return array<string, mixed>  keys exactly match DashboardStatistics in the React types
     */
    public function build(?int $year = null): array
    {
        $year ??= (int) now()->year;
        $today = now()->toDateString();          // '2026-11-11'
        $thisMonth = now()->format('Y-m');       // '2026-11'

        // ---- 1. Load the data once --------------------------------------------------------------
        // with('payments') loads all payments in ONE extra query instead of one query per booking
        // (avoids the "N+1 query" problem).
        $bookings = Booking::with(['payments', 'extras'])->get();
        $expenses = Expense::all();
        $income = ExternalIncome::all();
        $items = InventoryItem::all();
        $loans = Loan::with('repayments')->get();
        // Paid salaries (net pay). Used for the salary cost in the profit/loss numbers.
        $paidSalaries = SalaryPayment::where('status', 'paid')->get();
        // Stock bought (stock-in). Information only: buying stock is not a cost until the items are served.
        $purchases = StockMovement::where('type', 'in')->get();

        // Live bookings are used by almost every number below.
        $live = $bookings->filter(fn (Booking $b) => $this->isLive($b))->values();

        // ---- 2. The 12-month series for the chart ------------------------------------------------
        // Food served from stock, per booking (real if issued, otherwise an estimate).
        $eventsById = $this->events->forBookings($live);
        $monthly = $this->monthlySeries($year, $live, $income, $expenses, $paidSalaries, $purchases, $eventsById);

        // The current month's row. If the selected year is not the current year, this month is not in the
        // series, so the month numbers are 0 (same behaviour as the React version).
        $monthRow = $monthly->firstWhere('month', $thisMonth) ?? ['income' => 0, 'expenses' => 0, 'expenseBreakdown' => [], 'salaries' => 0, 'stock' => 0, 'bookingRevenue' => 0, 'extras' => 0, 'foodCost' => 0, 'serviceCharge' => 0, 'externalIncome' => 0, 'profit' => 0, 'weddings' => 0];

        // ---- 3. Upcoming events ------------------------------------------------------------------
        $upcoming = $live
            ->filter(fn (Booking $b) => $b->event_date->toDateString() >= $today)
            ->sortBy(fn (Booking $b) => $b->event_date->toDateString())
            ->values();

        // ---- 4. Loans ----------------------------------------------------------------------------
        // "Given" = money we lent and have not got back.  "Borrowed" = money we owe and have not paid back.
        $totalLoanGiven = $loans->where('type', 'lent')->sum(fn (Loan $l) => $l->outstanding());
        $totalBorrowed = $loans->where('type', 'borrowed')->sum(fn (Loan $l) => $l->outstanding());

        // ---- 5. Today's small profit figure ------------------------------------------------------
        // Matches the prototype: today's external income minus today's expenses.
        // Today's cash IN : booking payments dated today + advances of bookings created today + external income today.
        // Today's cash OUT: expenses today + stock bought today.  (Salaries are monthly, so they are not in the daily figure.)
        $dayIncome = $income->filter(fn ($x) => $x->received_on->toDateString() === $today)->sum('amount')
            + $live->sum(fn (Booking $b) => $b->payments->filter(fn ($p) => $p->paid_on->toDateString() === $today)->sum('amount')
                + ($b->created_at?->toDateString() === $today ? $b->advance_paid : 0));
        $dayExpense = $expenses->filter(fn ($x) => $x->spent_on->toDateString() === $today)->sum('amount')
            + $purchases->filter(fn ($m) => $m->moved_on->toDateString() === $today)->sum(fn ($m) => $m->quantity * $m->unit_cost);

        // ---- 6. Assemble the answer --------------------------------------------------------------
        return [
            'dailyNetProfit' => $this->money($dayIncome - $dayExpense), // today's cash in - cash out

            'monthIncome' => $monthRow['income'],
            'yearIncome' => $this->money($monthly->sum('income')),
            'monthExpenses' => $monthRow['expenses'],
            'yearExpenses' => $this->money($monthly->sum('expenses')),

            // Profit / loss = income - expenses - salaries - stock purchases. Negative = loss. Month = the current month, year = the selected year.
            'monthSalaries' => $monthRow['salaries'],
            'monthStock' => $monthRow['stock'],   // stock bought (information)
            'monthBookingRevenue' => $monthRow['bookingRevenue'],
            'yearBookingRevenue' => $this->money($monthly->sum('bookingRevenue')),
            'monthExtras' => $monthRow['extras'],
            'yearExtras' => $this->money($monthly->sum('extras')),
            'monthServiceCharge' => $monthRow['serviceCharge'],
            'yearServiceCharge' => $this->money($monthly->sum('serviceCharge')),
            'monthFoodCost' => $monthRow['foodCost'],
            'yearFoodCost' => $this->money($monthly->sum('foodCost')),
            'monthExternalIncome' => $monthRow['externalIncome'],
            'yearExternalIncome' => $this->money($monthly->sum('externalIncome')),
            'yearStock' => $this->money($monthly->sum('stock')),
            'yearSalaries' => $this->money($monthly->sum('salaries')),
            'monthProfit' => $monthRow['profit'],
            'yearProfit' => $this->money($monthly->sum('profit')),
            'monthWeddings' => $monthRow['weddings'],
            'yearWeddings' => (int) $monthly->sum('weddings'),

            'totalLoanGiven' => $this->money($totalLoanGiven),
            'totalBorrowed' => $this->money($totalBorrowed),

            // Value of everything in the warehouse = quantity x price per unit, per item.
            'stockValue' => $this->money($items->sum(fn (InventoryItem $i) => round($i->quantity * $i->unit_cost, 2))),

            // Staff who are active or on leave (everyone except "inactive").
            'totalEmployees' => Employee::where('status', '!=', 'inactive')->count(),

            // Salaries marked "paid" for the CURRENT month (net pay = basic + service charge - deductions).
            'salaryPaidThisMonth' => $this->money(
                SalaryPayment::where('status', 'paid')->where('month', $thisMonth)->get()->sum(fn (SalaryPayment $s) => $s->net())
            ),

            'monthly' => $monthly->all(),

            // The 5 newest bookings of ANY status (so a draft that was just created shows up).
            // ->resolve() turns the resource into a plain array so it can sit inside this bigger array.
            'recentBookings' => BookingResource::collection($bookings->sortByDesc('created_at')->take(5)->values())->resolve(),

            // The first 5 items that are low or out of stock.
            'lowStock' => InventoryItemResource::collection($items->filter(fn (InventoryItem $i) => $this->stockStatus($i) !== 'in_stock')->take(5)->values())->resolve(),

            'upcoming' => BookingResource::collection($upcoming->take(5))->resolve(),

            // How many live bookings per event type in the selected year (for the doughnut chart).
            'eventDistribution' => $this->eventDistribution($live, $year),

            // Money live bookings still owe us (never below 0 per booking).
            'pendingPayments' => $this->money($live->sum(fn (Booking $b) => $b->remaining())),

            // Bookings still waiting for confirmation (any date).
            'pendingBookings' => $bookings->where('status', 'pending')->count(),

            // Total guests expected at ALL upcoming events (not only the 5 shown above).
            'upcomingGuests' => (int) $upcoming->sum('guest_count'),

            'todayBookings' => $live->filter(fn (Booking $b) => $b->event_date->toDateString() === $today)->count(),
        ];
    }

    // =============================================================================================
    // Helper methods (private = only this class uses them)
    // =============================================================================================

    /**
     * Does this booking count as real business? Pending, confirmed and completed do. Draft and cancelled do not.
     * Same rule as isRevenueBooking() in src/lib/domain.ts.
     */
    private function isLive(Booking $booking): bool
    {
        return in_array($booking->status, ['pending', 'confirmed', 'completed'], true);
    }

    /**
     * Warehouse status of one item: 'out' (nothing left), 'low' (below the minimum) or 'in_stock'.
     * Same rule as stockStatus() in src/lib/domain.ts.
     */
    private function stockStatus(InventoryItem $item): string
    {
        if ($item->quantity <= 0) {
            return 'out';
        }

        return $item->quantity < $item->min_quantity ? 'low' : 'in_stock';
    }

    /**
     * One row per month of the year, for the income/expenses chart:
     *   ['month' => '2026-03', 'income' => ..., 'expenses' => ..., 'weddings' => ...]
     *
     * - income   : cash received on live bookings whose EVENT is in that month + external income dated in that month.
     *              (Cash is grouped by the event month, not by the day the payment arrived. Same as the prototype.)
     * - expenses : expenses dated in that month.
 * - expenseBreakdown : this month's expenses per category, e.g. ['Rent' => 5000, 'Fuel' => 300].
 * - salaries : net salaries paid for that month.
 * - stock    : stock bought (stock-in) in that month. Information only, not a cost.
 * - bookingRevenue / foodCost / externalIncome : the parts of the profit.
 * - profit   : (bookingRevenue + extras) - (foodCost + serviceCharge) + externalIncome - expenses - salaries (negative = loss).
     * - weddings : number of live bookings in that month (every event type, the name is historical).
     *
     * @return Collection<int, array{month:string, income:float, expenses:float, expenseBreakdown:array<string,float>, salaries:float, stock:float, bookingRevenue:float, foodCost:float, externalIncome:float, profit:float, weddings:int}>
     */
    private function monthlySeries(int $year, Collection $live, Collection $income, Collection $expenses, Collection $paidSalaries, Collection $purchases, array $eventsById): Collection
    {
        return collect(range(1, 12))->map(function (int $m) use ($year, $live, $income, $expenses, $paidSalaries, $purchases, $eventsById) {
            $key = sprintf('%d-%02d', $year, $m); // '2026-03'

            $monthBookings = $live->filter(fn (Booking $b) => $b->event_date->format('Y-m') === $key);

            $cash = $monthBookings->sum(fn (Booking $b) => $b->received())
                + $income->filter(fn ($x) => $x->received_on->format('Y-m') === $key)->sum('amount');

            $spent = $expenses->filter(fn ($x) => $x->spent_on->format('Y-m') === $key)->sum('amount');

            // Net salaries paid for this month (salary rows store their month as 'YYYY-MM').
            // Base salary only: the service charge is already an event expense.
            $salaries = $paidSalaries->where('month', $key)->sum(fn (SalaryPayment $p) => $p->baseNet());

            // Stock bought in this month: quantity x unit cost of every stock-in movement.
            // Expenses of this month split by the category the owner typed (Rent, Fuel ...): [category => amount].
            $breakdown = $expenses->filter(fn ($x) => $x->spent_on->format('Y-m') === $key)
                ->groupBy('category')->map(fn ($rows) => $this->money($rows->sum('amount')))->all();

            $stock = $purchases->filter(fn (StockMovement $mv) => $mv->moved_on->format('Y-m') === $key)
                ->sum(fn (StockMovement $mv) => $mv->quantity * $mv->unit_cost);

            // The new profit logic: per booking, value - food served from stock; then add the rest.
            // Event by event: revenue (without the vendor's share), extra exchanges, food, service charge.
            $revenue = $monthBookings->sum(fn (Booking $b) => $eventsById[$b->id]['revenue']);
            $extras = $monthBookings->sum(fn (Booking $b) => $eventsById[$b->id]['extrasTotal']);
            $foodCost = $monthBookings->sum(fn (Booking $b) => $eventsById[$b->id]['foodCost']);
            $serviceCharge = $monthBookings->sum(fn (Booking $b) => $eventsById[$b->id]['serviceCharge']);
            $external = $income->filter(fn ($x) => $x->received_on->format('Y-m') === $key)->sum('amount');

            return [
                'month' => $key,
                'income' => $this->money($cash),
                'expenses' => $this->money($spent),
                'expenseBreakdown' => $breakdown,
                'salaries' => $this->money($salaries),
                'stock' => $this->money($stock), // bought this month: information only
                'bookingRevenue' => $this->money($revenue),
                'extras' => $this->money($extras),
                'foodCost' => $this->money($foodCost),
                'serviceCharge' => $this->money($serviceCharge),
                'externalIncome' => $this->money($external),
                'profit' => $this->money($revenue + $extras - $foodCost - $serviceCharge + $external - $spent - $salaries), // negative = loss
                'weddings' => $monthBookings->count(),
            ];
        });
    }

    /**
     * Counts live bookings per event type for one year.
     * Example result: [['type' => 'Wedding', 'count' => 12], ['type' => 'Birthday', 'count' => 3]]
     *
     * @return array<int, array{type:string, count:int}>
     */
    private function eventDistribution(Collection $live, int $year): array
    {
        return $live
            ->filter(fn (Booking $b) => $b->event_date->year === $year)
            ->groupBy('event_type')
            ->map(fn (Collection $group, string $type) => ['type' => $type, 'count' => $group->count()])
            ->values()
            ->all();
    }

    /** Rounds money to 2 decimals so floating-point noise (0.1 + 0.2 = 0.30000000000000004) never reaches the screen. */
    private function money(float|int $value): float
    {
        return round((float) $value, 2);
    }
}