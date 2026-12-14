<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\Hall;
use App\Models\Hotel;
use App\Models\InventoryItem;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Plan;
use App\Models\SalaryPayment;
use App\Models\ServiceChargeShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * EventProfitTest  -  profit of each event, extra exchanges, completion, service-charge shares, photography 50/50.
 * Run:  php artisan test --filter=EventProfitTest
 */
class EventProfitTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private function setUpHotel(): Menu
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 3]);
        $hotel = Hotel::create([
            'name' => 'H', 'slug' => 'h', 'owner_name' => 'O', 'owner_email' => 'o@test.dev', 'phone' => '1',
            'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => 'o@test.dev',
        ]);
        $this->owner = User::create(['name' => 'O', 'email' => 'o@test.dev', 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]);
        $t = $hotel->id;
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $t, 'name' => 'Royal Hall', 'capacity' => 500]));
        $item = InventoryItem::unguarded(fn () => InventoryItem::create(['tenant_id' => $t, 'name' => 'Rice', 'category' => 'Grains', 'unit' => 'kg', 'quantity' => 1000, 'min_quantity' => 1, 'unit_cost' => 3]));
        $menu = Menu::unguarded(fn () => Menu::create(['tenant_id' => $t, 'name' => 'Royal', 'price_per_person' => 500]));
        MenuIngredient::unguarded(fn () => MenuIngredient::create(['menu_id' => $menu->id, 'inventory_item_id' => $item->id, 'per_person' => 0.5]));
        Sanctum::actingAs($this->owner);

        return $menu;
    }

    private function employee(string $name, bool $eligible): Employee
    {
        return Employee::unguarded(fn () => Employee::create([
            'tenant_id' => $this->owner->tenant_id, 'full_name' => $name, 'phone' => '1', 'position' => 'Waiter', 'gender' => 'Male',
            'salary' => 1000, 'join_date' => '2026-01-01', 'status' => 'active', 'service_charge_eligible' => $eligible,
        ]));
    }

    private function payload(string $menuId, string $date, array $more = []): array
    {
        return $more + [
            'clientName' => 'Ahmad', 'clientPhone' => '0700', 'eventType' => 'Wedding', 'eventDate' => $date, 'shift' => 'Day',
            'guestCount' => 100, 'hallName' => 'Royal Hall', 'menuId' => $menuId, 'foodPricePerPerson' => 500, 'photographyPrice' => 20000,
            'decorationPrice' => 0, 'serviceCharge' => 1000, 'otherCharges' => 0, 'discount' => 0, 'advancePaid' => 0, 'status' => 'confirmed',
        ];
    }

    public function test_every_new_event_starts_with_the_default_extra_exchange_rows(): void
    {
        $menu = $this->setUpHotel();
        $res = $this->postJson('/api/bookings', $this->payload($menu->id, now()->addDays(10)->toDateString()))->assertCreated();
        $this->assertEquals(['Hall rent', 'Other charges'], collect($res->json('extras'))->pluck('label')->all());
        $this->assertEquals([0, 0], collect($res->json('extras'))->pluck('amount')->all());

        // the owner fills them in
        $id = $res->json('id');
        $this->patchJson("/api/bookings/$id", ['extras' => [['label' => 'Hall rent', 'amount' => 5000], ['label' => 'Chairs', 'amount' => 250]]])
            ->assertOk()->assertJsonPath('extras.1.label', 'Chairs');
    }

    public function test_profit_of_each_event_and_the_final_net_profit(): void
    {
        $menu = $this->setUpHotel();
        $this->employee('Ali', true);
        $this->employee('Bashir', true);
        $this->employee('Cook', false);

        $date = now()->addDays(10)->toDateString();
        $id = $this->postJson('/api/bookings', $this->payload($menu->id, $date, ['extras' => [['label' => 'Hall rent', 'amount' => 5000]]]))->assertCreated()->json('id');

        // office expenses 2000 + a paid base salary 1000
        Expense::unguarded(fn () => Expense::create(['tenant_id' => $this->owner->tenant_id, 'category' => 'Electricity', 'description' => 'x', 'amount' => 2000, 'spent_on' => $date]));
        SalaryPayment::unguarded(fn () => SalaryPayment::create([
            'tenant_id' => $this->owner->tenant_id, 'employee_id' => Employee::first()->id, 'month' => substr($date, 0, 7),
            'basic_salary' => 1000, 'service_charge' => 0, 'advance_deduction' => 0, 'other_deduction' => 0, 'status' => 'paid',
        ]));

        // booking: 100 x 500 + 20000 photography + 1000 service = 71000; the vendor gets half of the 20000
        // revenue 71000 - 10000 = 61000 | extras 5000 | expenses: food 50kg x 3 = 150 + staff share 10% of 1000 = 100
        // Staff service charge and base salary have already been entered in the wedding Extra Expenses Hawala.
        // Do not deduct either again: event profit = 61000 + 5000 - 150 = 65850;
        // only the separately recorded office electricity expense (2000) is deducted => net 63850.
        $r = $this->getJson('/api/reports/profit-loss?year='.substr($date, 0, 4))->assertOk()->json();
        $row = $r['bookings'][0];
        $this->assertEquals(71000, $row['bookedTotal']);
        $this->assertEquals(10000, $row['vendorShare']);
        $this->assertEquals(61000, $row['revenue']);
        $this->assertEquals(5000, $row['extrasTotal']);
        $this->assertEquals(150, $row['foodCost']);
        $this->assertEquals(0, $row['serviceCharge']);
        $this->assertEquals(150, $row['eventExpenses']);
        $this->assertEquals(65850, $row['profit']);

        $t = $r['totals'];
        $this->assertEquals(65850, $t['eventsProfit']);
        $this->assertEquals(2000, $t['officeExpenses']);
        $this->assertEquals(63850, $t['profit']);
        $this->assertFalse($t['isLoss']);

        // the dashboard agrees with the report
        $this->assertEquals(63850, $this->getJson('/api/dashboard?year='.substr($date, 0, 4))->json('yearProfit'));

        // and one event can be asked on its own
        $this->getJson("/api/bookings/$id/profit-loss")->assertOk()->assertJsonPath('profit', 65850)->assertJsonPath('vendorShare', 10000);
    }

    public function test_completing_an_event_saves_the_service_charge_shares_and_feeds_the_salary(): void
    {
        $menu = $this->setUpHotel();
        $ali = $this->employee('Ali', true);
        $this->employee('Bashir', true);
        $this->employee('Cook', false);

        // an event in the future can not be completed
        $future = $this->postJson('/api/bookings', $this->payload($menu->id, now()->addDays(5)->toDateString()))->assertCreated()->json('id');
        $this->postJson("/api/bookings/$future/complete")->assertUnprocessable();

        // an event today can (the percentage is 10% of 1000 = 100 -> 50 each for the 2 eligible employees)
        $id = $this->postJson('/api/bookings', $this->payload($menu->id, now()->toDateString(), ['hallName' => 'Royal Hall', 'shift' => 'Night']))->assertCreated()->json('id');
        $this->postJson("/api/bookings/$id/complete", ['actualGuestCount' => 120])
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('actualGuestCount', 120);
        $this->assertNotNull(\App\Models\Booking::find($id)->completed_at);
        $this->assertEquals([50.0, 50.0], ServiceChargeShare::where('booking_id', $id)->orderBy('amount')->pluck('amount')->all());

        // the salary of that month carries Ali's saved share, it is not typed
        $month = now()->format('Y-m');
        $this->postJson('/api/salary-payments', ['employeeId' => $ali->id, 'month' => $month, 'basicSalary' => 1000, 'serviceCharge' => 9999, 'status' => 'paid'])
            ->assertCreated()->assertJsonPath('serviceCharge', 50);

        // A later edit must also ignore any manually supplied amount.
        $paymentId = SalaryPayment::where('employee_id', $ali->id)->where('month', $month)->firstOrFail()->id;
        $this->patchJson("/api/salary-payments/$paymentId", ['serviceCharge' => 9999])
            ->assertOk()->assertJsonPath('serviceCharge', 50);

        // re-open: shares are removed again
        $this->postJson("/api/bookings/$id/reopen")->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertEquals(0, ServiceChargeShare::where('booking_id', $id)->count());
    }

    public function test_the_vendor_percentage_is_a_hotel_setting(): void
    {
        $menu = $this->setUpHotel();
        $date = now()->addDays(10)->toDateString();
        $this->postJson('/api/bookings', $this->payload($menu->id, $date))->assertCreated();
        $this->patchJson('/api/my-hotel', ['vendorSharePercent' => 40])->assertOk()->assertJsonPath('vendorSharePercent', 40);

        $row = $this->getJson('/api/reports/profit-loss?year='.substr($date, 0, 4))->json('bookings.0');
        $this->assertEquals(8000, $row['vendorShare']);   // 40% of 20000
        $this->assertEquals(63000, $row['revenue']);      // 71000 - 8000
    }
}
