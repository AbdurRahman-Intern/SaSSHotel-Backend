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

    public function test_booking_does_not_issue_stock_until_godam_hawala_confirmation(): void
    {
        [$item, $menu] = $this->setUpHotel(100);
        $res = $this->postJson('/api/bookings', $this->payload($menu->id, 100))->assertCreated();
        $id = $res->json('id');
        $res->assertJsonPath('requisition.status', 'none');
        $this->assertEquals(100, $item->fresh()->quantity);
        $this->assertEquals(0, StockMovement::where('type', 'out')->where('booking_id', $id)->count());

        $this->postJson("/api/bookings/$id/hawalas/confirm", ['type' => 'godam'])->assertCreated();
        $this->assertEquals(50, $item->fresh()->quantity);
        $this->assertEquals(1, StockMovement::where('type', 'out')->where('booking_id', $id)->count());
        $out = StockMovement::where('type', 'out')->where('booking_id', $id)->first();
        $this->assertEquals(50, $out->quantity);
        $this->assertEquals(3, $out->unit_cost);

        // The confirmation is idempotent: a second issue must be rejected.
        $this->postJson("/api/bookings/$id/hawalas/confirm", ['type' => 'godam'])->assertStatus(422);
        $this->assertEquals(50, $item->fresh()->quantity);
    }

    public function test_guest_count_can_be_edited_before_godam_is_issued(): void
    {
        [$item, $menu] = $this->setUpHotel(100);
        $id = $this->postJson('/api/bookings', $this->payload($menu->id, 100))->assertCreated()->json('id');
        $this->patchJson("/api/bookings/$id", ['guestCount' => 120])->assertOk()->assertJsonPath('requisition.status', 'none');
        $this->assertEquals(100, $item->fresh()->quantity);
        $this->postJson("/api/bookings/$id/hawalas/confirm", ['type' => 'godam'])->assertCreated();
        $this->assertEquals(40, $item->fresh()->quantity); // 120 x 0.5 = 60 kg
        $this->assertEquals(1, StockMovement::where('type', 'out')->where('booking_id', $id)->count());
    }

    public function test_not_enough_stock_blocks_hawala_but_does_not_block_booking(): void
    {
        [$item, $menu] = $this->setUpHotel(10);
        $id = $this->postJson('/api/bookings', $this->payload($menu->id, 100))
            ->assertCreated()->assertJsonPath('requisition.status', 'none')->json('id');
        $this->postJson("/api/bookings/$id/hawalas/confirm", ['type' => 'godam'])->assertStatus(422);
        $this->assertEquals(10, $item->fresh()->quantity);
        $this->assertEquals(0, StockMovement::where('type', 'out')->where('booking_id', $id)->count());
    }

    public function test_draft_booking_does_not_deduct_stock_and_cannot_issue_hawala(): void
    {
        [$item, $menu] = $this->setUpHotel(100);
        $id = $this->postJson('/api/bookings', $this->payload($menu->id, 100, 'draft'))
            ->assertCreated()->assertJsonPath('requisition.status', 'none')->json('id');
        $this->postJson("/api/bookings/$id/hawalas/confirm", ['type' => 'godam'])->assertStatus(422);
        $this->assertEquals(100, $item->fresh()->quantity);
    }
}
