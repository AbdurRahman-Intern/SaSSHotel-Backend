<?php

namespace Tests\Feature;

use App\Models\Hall;
use App\Models\Hotel;
use App\Models\InventoryItem;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Plan;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * BookingStockTest  -  a booking takes its menu items out of the warehouse, and the profit follows from that.
 *   items needed = menu recipe x guests, priced at the stock price.
 * Run:  php artisan test --filter=BookingStockTest
 *
 * !! NOT RUN YET !! Written without a Laravel install; fix the test or the code if something fails.
 */
class BookingStockTest extends TestCase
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

    /** A hotel with a hall, 1 item (price 3 per kg) and a menu that needs 0.5 kg of it per guest. */
    private function setUpHotel(float $stock): array
    {
        $owner = $this->owner();
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $owner->tenant_id, 'name' => 'Royal Hall', 'capacity' => 500]));
        $item = InventoryItem::unguarded(fn () => InventoryItem::create(['tenant_id' => $owner->tenant_id, 'name' => 'Rice', 'category' => 'Grains', 'unit' => 'kg', 'quantity' => $stock, 'min_quantity' => 1, 'unit_cost' => 3]));
        $menu = Menu::unguarded(fn () => Menu::create(['tenant_id' => $owner->tenant_id, 'name' => 'Royal', 'price_per_person' => 500]));
        MenuIngredient::unguarded(fn () => MenuIngredient::create(['menu_id' => $menu->id, 'inventory_item_id' => $item->id, 'per_person' => 0.5]));
        Sanctum::actingAs($owner);

        return [$item, $menu];
    }

    private function payload(string $menuId, int $guests, string $status = 'confirmed'): array
    {
        return [
            'clientName' => 'Ahmad', 'clientPhone' => '0700', 'eventType' => 'Wedding', 'eventDate' => now()->addDays(20)->toDateString(), 'shift' => 'Day',
            'guestCount' => $guests, 'hallName' => 'Royal Hall', 'menuId' => $menuId, 'foodPricePerPerson' => 500, 'photographyPrice' => 0,
            'decorationPrice' => 0, 'serviceCharge' => 0, 'otherCharges' => 0, 'discount' => 0, 'advancePaid' => 0, 'status' => $status,
        ];
    }

    public function test_saving_a_booking_takes_the_menu_items_out_of_stock_and_prices_them(): void
    {
        [$item, $menu] = $this->setUpHotel(100);

        $res = $this->postJson('/api/bookings', $this->payload($menu->id, 100))->assertCreated();
        $res->assertJsonPath('requisition.status', 'issued');

        $this->assertEquals(50, $item->fresh()->quantity);              // 100 guests x 0.5 = 50 kg taken out
        $out = StockMovement::where('type', 'out')->where('booking_id', $res->json('id'))->first();
        $this->assertEquals(50, $out->quantity);
        $this->assertEquals(3, $out->unit_cost);                         // priced at the stock price

        $r = $this->getJson('/api/reports/profit-loss?year='.now()->addDays(20)->year)->assertOk()->json();
        $row = $r['bookings'][0];
        $this->assertEquals(150, $row['foodCost']);                      // 50 kg x 3
        $this->assertTrue($row['foodIssued']);
        $this->assertEquals(50000 - 150, $row['remaining']);             // 100 x 500 - food
    }

    public function test_changing_the_guest_count_recalculates_and_cancelling_puts_the_items_back(): void
    {
        [$item, $menu] = $this->setUpHotel(100);
        $id = $this->postJson('/api/bookings', $this->payload($menu->id, 100))->assertCreated()->json('id');

        $this->patchJson("/api/bookings/$id", ['guestCount' => 120])->assertOk()->assertJsonPath('requisition.status', 'issued');
        $this->assertEquals(40, $item->fresh()->quantity);              // 120 x 0.5 = 60 out of 100
        $this->assertEquals(1, StockMovement::where('type', 'out')->where('booking_id', $id)->count()); // not issued twice

        $this->postJson("/api/bookings/$id/cancel")->assertOk();
        $this->assertEquals(100, $item->fresh()->quantity);             // everything is back
        $this->assertEquals(0, StockMovement::where('type', 'out')->where('booking_id', $id)->count());
    }

    public function test_not_enough_stock_still_saves_the_booking_but_takes_nothing_and_lists_the_shortage(): void
    {
        [$item, $menu] = $this->setUpHotel(10);

        $res = $this->postJson('/api/bookings', $this->payload($menu->id, 100))->assertCreated();
        $res->assertJsonPath('requisition.status', 'shortage');
        $res->assertJsonPath('requisition.shortages.0.name', 'Rice');
        $this->assertEquals(10, $item->fresh()->quantity);              // nothing was taken
    }

    public function test_a_draft_does_not_take_stock(): void
    {
        [$item, $menu] = $this->setUpHotel(100);
        $this->postJson('/api/bookings', $this->payload($menu->id, 100, 'draft'))->assertCreated()->assertJsonPath('requisition.status', 'draft');
        $this->assertEquals(100, $item->fresh()->quantity);
    }
}
