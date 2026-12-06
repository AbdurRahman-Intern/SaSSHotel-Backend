<?php

namespace Tests\Feature;

use App\Models\Hotel;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Logout revokes the token, e-mails are case-insensitive, errors never leak internals. Run: php artisan test --filter=SecurityHardeningTest */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $email = 'ali@test.dev'): User
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 10]);
        $hotel = Hotel::create([
            'name' => 'H', 'slug' => 'h', 'owner_name' => 'O', 'owner_email' => $email, 'phone' => '1',
            'plan_id' => 'starter', 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => $email,
        ]);

        return User::create(['name' => 'O', 'email' => $email, 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]);
    }

    public function test_token_is_dead_after_logout(): void
    {
        $this->owner();
        $token = $this->postJson('/api/auth/login', ['email' => 'ali@test.dev', 'password' => 'secret123'])->json('token');
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();
        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards(); // a fresh request must not reuse the cached user
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_login_ignores_email_case_and_spaces(): void
    {
        $this->owner('ali@test.dev');
        $this->postJson('/api/auth/login', ['email' => '  Ali@Test.DEV ', 'password' => 'secret123'])->assertOk();
    }

    public function test_email_is_stored_lowercase(): void
    {
        $u = User::create(['name' => 'X', 'email' => 'MiXed@Test.dev', 'password' => 'secret123', 'role' => 'hotel_staff']);
        $this->assertSame('mixed@test.dev', $u->fresh()->email);
    }

    public function test_old_capitalised_row_can_still_log_in(): void
    {
        $this->owner();
        \DB::table('users')->update(['email' => 'Ali@Test.dev']);
        $this->postJson('/api/auth/login', ['email' => 'ali@test.dev', 'password' => 'secret123'])->assertOk();
    }

    public function test_server_errors_do_not_leak_details(): void
    {
        config(['app.debug' => false]);
        \Route::get('/api/boom', fn () => throw new \RuntimeException('secret-db-password'));
        $r = $this->getJson('/api/boom')->assertStatus(500);
        $this->assertStringNotContainsString('secret-db-password', $r->getContent());
        $this->assertStringNotContainsString('trace', $r->getContent());
    }
}
