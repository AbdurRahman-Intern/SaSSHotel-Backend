<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Hotel;
use App\Models\Partner;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Partners get their % of the net profit, or carry their % of the net loss. Run: php artisan test --filter=PartnerShareTest */
class PartnerShareTest extends TestCase
{
    use RefreshDatabase;

    public function test_loss_is_shared_by_percent_and_inactive_partners_are_left_out(): void
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 3]);
        $hotel = Hotel::create(['name' => 'H', 'slug' => 'h', 'owner_name' => 'O', 'owner_email' => 'o@t.dev', 'phone' => '1', 'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => 'o@t.dev']);
        Sanctum::actingAs(User::create(['name' => 'O', 'email' => 'o@t.dev', 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]));
        $t = $hotel->id;
        foreach ([['A', 60, 'active'], ['B', 30, 'active'], ['C', 10, 'inactive']] as [$n, $pct, $st]) {
            Partner::unguarded(fn () => Partner::create(['tenant_id' => $t, 'full_name' => $n, 'phone' => '1', 'investment' => 0, 'share_percent' => $pct, 'start_date' => now()->toDateString(), 'status' => $st]));
        }
        Expense::unguarded(fn () => Expense::create(['tenant_id' => $t, 'spent_on' => now()->toDateString(), 'category' => 'Rent', 'description' => 'Rent', 'amount' => 1000]));

        $r = $this->getJson('/api/reports/profit-loss?year=' . now()->year)->assertOk();
        $r->assertJsonPath('totals.profit', -1000)->assertJsonPath('totals.partnersShare', -900)->assertJsonPath('totals.hotelShare', -100);
        $this->assertSame([-600, -300], collect($r->json('partners'))->pluck('amount')->map(fn ($x) => (int) $x)->all());
    }
}
