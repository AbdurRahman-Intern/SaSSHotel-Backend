<?php

namespace Tests\Feature;

use App\Models\Hall;
use App\Models\Hotel;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * StaffPermissionTest  -  the owner creates at most 3 staff logins and gives each one permissions (spatie).
 * Run:  php artisan test --filter=StaffPermissionTest
 */
class StaffPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 10]);
        $hotel = Hotel::create([
            'name' => 'H', 'slug' => 'h', 'owner_name' => 'O', 'owner_email' => 'o@test.dev', 'phone' => '1',
            'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => 'o@test.dev',
        ]);
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $hotel->id, 'name' => 'Royal Hall', 'capacity' => 500]));

        return User::create(['name' => 'O', 'email' => 'o@test.dev', 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]);
    }

    private function staffBody(string $email, array $permissions): array
    {
        return ['name' => 'Staff '.$email, 'email' => $email, 'password' => 'Secret123', 'permissions' => $permissions];
    }

    public function test_owner_creates_staff_with_permissions_and_the_limit_is_three(): void
    {
        Sanctum::actingAs($this->owner());

        foreach (['a', 'b', 'c'] as $n) {
            $this->postJson('/api/staff', $this->staffBody("$n@test.dev", ['bookings.manage']))
                ->assertCreated()
                ->assertJsonPath('role', 'hotel_staff')
                ->assertJsonFragment(['permissions' => ['bookings.manage', 'bookings.view']]); // manage brings view
        }

        $this->postJson('/api/staff', $this->staffBody('d@test.dev', ['bookings.view']))->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->getJson('/api/staff')->assertOk()->assertJsonPath('used', 3)->assertJsonPath('remaining', 0)->assertJsonPath('limit', 3);

        // after one is removed, a new one fits
        $id = $this->getJson('/api/staff')->json('data.0.id');
        $this->deleteJson("/api/staff/$id")->assertNoContent();
        $this->postJson('/api/staff', $this->staffBody('d@test.dev', ['bookings.view']))->assertCreated();
    }

    public function test_staff_can_only_use_the_modules_they_have_permission_for(): void
    {
        $owner = $this->owner();
        Sanctum::actingAs($owner);
        $this->postJson('/api/staff', $this->staffBody('view@test.dev', ['bookings.view']))->assertCreated();
        $this->postJson('/api/staff', $this->staffBody('store@test.dev', ['inventory.manage']))->assertCreated();

        // staff with bookings.view: may read bookings (and halls/menus for the form), may not create, may not see money pages
        Sanctum::actingAs(User::where('email', 'view@test.dev')->first());
        $this->getJson('/api/bookings')->assertOk();
        $this->getJson('/api/halls')->assertOk();
        $this->postJson('/api/bookings', [])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->getJson('/api/expenses')->assertForbidden();
        $this->getJson('/api/reports/profit-loss')->assertForbidden();
        $this->getJson('/api/dashboard')->assertForbidden();
        $this->getJson('/api/staff')->assertForbidden();                      // only the owner manages the team
        $this->patchJson('/api/my-hotel', ['name' => 'X'])->assertForbidden(); // only the owner changes settings
        $this->getJson('/api/my-hotel')->assertOk();                          // everybody may read it

        // staff with inventory.manage: may create stock, sees the same hotel only
        Sanctum::actingAs(User::where('email', 'store@test.dev')->first());
        $this->getJson('/api/inventory-items')->assertOk();
        $this->postJson('/api/inventory-items', ['name' => 'Rice', 'category' => 'Grains', 'unit' => 'kg', 'quantity' => 5, 'minQuantity' => 1, 'unitCost' => 3])->assertCreated();
        $this->getJson('/api/bookings')->assertForbidden();
    }

    public function test_me_returns_the_permissions_and_the_owner_has_all(): void
    {
        $owner = $this->owner();
        Sanctum::actingAs($owner);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('role', 'hotel_owner')->assertJsonFragment(['dashboard.view']);

        $this->postJson('/api/staff', $this->staffBody('s@test.dev', ['reports.view']))->assertCreated();
        Sanctum::actingAs(User::where('email', 's@test.dev')->first());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('permissions', ['reports.view'])->assertJsonPath('role', 'hotel_staff');
        $this->getJson('/api/reports/profit-loss')->assertOk();
    }

    public function test_changing_permissions_and_another_hotels_staff_is_invisible(): void
    {
        Sanctum::actingAs($this->owner());
        $id = $this->postJson('/api/staff', $this->staffBody('s@test.dev', ['bookings.view']))->json('id');
        $this->patchJson("/api/staff/$id", ['permissions' => ['expenses.manage']])->assertOk()->assertJsonFragment(['permissions' => ['expenses.manage', 'expenses.view']]);

        // a second hotel's owner cannot touch it
        $other = Hotel::create([
            'name' => 'H2', 'slug' => 'h2', 'owner_name' => 'O2', 'owner_email' => 'o2@test.dev', 'phone' => '1',
            'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => 'o2@test.dev',
        ]);
        Sanctum::actingAs(User::create(['name' => 'O2', 'email' => 'o2@test.dev', 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $other->id]));
        $this->patchJson("/api/staff/$id", ['name' => 'hack'])->assertNotFound();
        $this->getJson('/api/staff')->assertOk()->assertJsonPath('used', 0);
    }
}
