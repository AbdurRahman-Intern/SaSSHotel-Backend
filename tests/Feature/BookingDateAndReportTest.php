<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\ExternalIncome;
use App\Models\Hall;
use App\Models\Hotel;
use App\Models\InventoryItem;
use App\Models\Plan;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * BookingDateAndReportTest  -  (1) no booking in the past / on a taken date, (2) the detailed profit-loss report.
 * Run:  php artisan test --filter=BookingDateAndReportTest
 *
 * !! NOT RUN YET !! Written without a Laravel install; fix the test or the code if something fails.
 */
class BookingDateAndReportTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 3]);
        $hotel = Hotel::create([
            'name' => 'H', 'slug' => 'h', 'owner_name' => 'O', 'owner_email' => 'o@test.dev', 'phone' => '1',
            'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => 'o@test.dev',
        ]);

        return User::create(['name' => 'O', 'email' => 'o@test.dev', 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]);
    }

    private function payload(string $date, string $shift = 'Day'): array
    {
        return [
            'clientName' => 'Ahmad', 'clientPhone' => '0700', 'eventType' => 'Wedding', 'eventDate' => $date, 'shift' => $shift,
            'guestCount' => 100, 'hallName' => 'Royal Hall', 'foodPricePerPerson' => 500, 'photographyPrice' => 0, 'decorationPrice' => 0,
            'serviceCharge' => 0, 'otherCharges' => 0, 'discount' => 0, 'advancePaid' => 0, 'status' => 'confirmed',
        ];
    }

    public function test_a_booking_in_the_past_is_refused_but_today_and_future_are_fine(): void
    {
        $owner = $this->owner();
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $owner->tenant_id, 'name' => 'Royal Hall', 'capacity' => 300]));
        Sanctum::actingAs($owner);

        $this->postJson('/api/bookings', $this->payload(now()->subDay()->toDateString()))
            ->assertStatus(422)->assertJsonValidationErrors('eventDate');
        $this->postJson('/api/bookings', $this->payload(now()->toDateString()))->assertCreated();
        $this->postJson('/api/bookings', $this->payload(now()->addDays(5)->toDateString()))->assertCreated();
    }

    public function test_the_same_hall_date_and_shift_can_not_be_booked_twice(): void
    {
        $owner = $this->owner();
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $owner->tenant_id, 'name' => 'Royal Hall', 'capacity' => 300]));
        Sanctum::actingAs($owner);
        $date = now()->addDays(10)->toDateString();

        $this->postJson('/api/bookings', $this->payload($date, 'Day'))->assertCreated();
        $this->postJson('/api/bookings', $this->payload($date, 'Day'))->assertStatus(422)->assertJsonValidationErrors('hallName');
        $this->postJson('/api/bookings', $this->payload($date, 'Night'))->assertCreated(); // the other shift is free
    }

    public function test_detailed_profit_loss_report_lists_every_part_and_matches_the_dashboard(): void
    {
        $owner = $this->owner();
        $year = (int) now()->year;
        ExternalIncome::unguarded(fn () => ExternalIncome::create(['tenant_id' => $owner->tenant_id, 'received_on' => "$year-03-10", 'source' => 'Parking', 'description' => 'p', 'amount' => 500]));
        Expense::unguarded(fn () => Expense::create(['tenant_id' => $owner->tenant_id, 'spent_on' => "$year-03-12", 'category' => 'Rent', 'description' => 'r', 'amount' => 200]));
        $item = InventoryItem::unguarded(fn () => InventoryItem::create(['tenant_id' => $owner->tenant_id, 'name' => 'Rice', 'category' => 'Grains', 'unit' => 'kg', 'min_quantity' => 1, 'unit_cost' => 3]));
        StockMovement::unguarded(fn () => StockMovement::create(['tenant_id' => $owner->tenant_id, 'item_id' => $item->id, 'type' => 'in', 'quantity' => 10, 'unit_cost' => 3, 'moved_on' => "$year-03-05"]));

        Sanctum::actingAs($owner);
        $r = $this->getJson("/api/reports/profit-loss?year=$year&month=3")->assertOk()->json();

        $this->assertEquals(500, $r['totals']['externalIncome']);
        $this->assertEquals(200, $r['totals']['costs']);          // expenses + salaries (stock bought is NOT a cost)
        $this->assertEquals(30, $r['totals']['stockPurchased']);  // information only
        $this->assertEquals(300, $r['totals']['profit']);         // 500 - 200
        $this->assertFalse($r['totals']['isLoss']);
        $this->assertSame('Rent', $r['expensesByCategory'][0]['category']);
        $this->assertSame('Rice', $r['stockPurchases'][0]['item']);

        $year_ = $this->getJson("/api/reports/profit-loss?year=$year")->assertOk()->json();
        $dash = $this->getJson("/api/dashboard?year=$year")->assertOk()->json();
        $this->assertEquals($dash['yearProfit'], $year_['totals']['profit']); // the two screens must agree
    }
}
