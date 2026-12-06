<?php

namespace Tests\Feature;

use App\Models\Hall;
use App\Models\Hotel;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Editing a booking must work, also for old bookings whose hall/menu changed. Run: php artisan test --filter=BookingEditTest */
class BookingEditTest extends TestCase
{
    use RefreshDatabase;

    private function body(array $over = []): array
    {
        return array_merge([
            'clientName' => 'Ali', 'clientPhone' => '0700123456', 'eventType' => 'Wedding', 'eventDate' => now()->addDays(10)->toDateString(),
            'shift' => 'Day', 'guestCount' => 100, 'hallName' => 'Royal Hall', 'foodPricePerPerson' => 5, 'status' => 'confirmed',
        ], $over);
    }

    public function test_edit_saves_all_fields_and_old_hall_name_does_not_block(): void
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 3]);
        $hotel = Hotel::create(['name' => 'H', 'slug' => 'h', 'owner_name' => 'O', 'owner_email' => 'o@t.dev', 'phone' => '1', 'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => 'o@t.dev']);
        Sanctum::actingAs(User::create(['name' => 'O', 'email' => 'o@t.dev', 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]));
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $hotel->id, 'name' => 'Royal Hall', 'capacity' => 500]));

        $id = $this->postJson('/api/bookings', $this->body())->assertCreated()->json('id');

        // the hall is renamed later: the old booking must still be editable
        Hall::query()->update(['name' => 'Grand Hall']);
        $this->patchJson("/api/bookings/{$id}", $this->body(['notes' => 'changed', 'actualGuestCount' => 90, 'vendorName' => null,
            'extras' => [['label' => 'Hall rent', 'amount' => 1000]]]))
            ->assertOk()->assertJsonPath('notes', 'changed')->assertJsonPath('actualGuestCount', 90);

        // but a NEW unknown hall is still refused
        $this->patchJson("/api/bookings/{$id}", ['hallName' => 'Nowhere'])->assertStatus(422)->assertJsonValidationErrors('hallName');
    }
}
