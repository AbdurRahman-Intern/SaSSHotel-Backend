<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Hall;
use App\Models\Hotel;
use App\Models\Menu;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cash payments, cancellation refund, audit log, backups, export, plan limit, subscription end, logo, TODO rules.
 * Run:  php artisan test --filter=CashAuditBackupTest
 */
class CashAuditBackupTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Hotel $hotel;

    private function hotel(string $slug = 'h', int $maxUsers = 10): User
    {
        Plan::firstOrCreate(['id' => 'p' . $maxUsers], ['name' => 'P', 'price_monthly' => 29, 'max_users' => $maxUsers]);
        $hotel = Hotel::create([
            'name' => 'Hotel ' . $slug, 'slug' => $slug, 'owner_name' => 'O', 'owner_email' => "$slug@test.dev", 'phone' => '1',
            'plan_id' => 'p' . $maxUsers, 'registered_at' => now()->toDateString(), 'currency' => 'AFN', 'contact_email' => "$slug@test.dev",
        ]);
        // Authenticate the *new* hotel's owner before creating tenant-scoped fixtures.
        // Otherwise BelongsToTenant overwrites tenant_id using the previous test user.
        $owner = User::create(['name' => 'Owner ' . $slug, 'email' => "$slug@test.dev", 'password' => 'secret123', 'role' => 'hotel_owner', 'tenant_id' => $hotel->id]);
        Sanctum::actingAs($owner);
        Hall::unguarded(fn () => Hall::create(['tenant_id' => $hotel->id, 'name' => 'Royal Hall', 'capacity' => 500]));
        Menu::unguarded(fn () => Menu::create(['tenant_id' => $hotel->id, 'name' => 'M', 'price_per_person' => 1]));
        $this->hotel = $hotel;
        return $this->owner = $owner;
    }

    private function booking(array $more = []): string
    {
        return $this->postJson('/api/bookings', $more + [
            'clientName' => 'Ahmad', 'clientPhone' => '0700', 'eventType' => 'Wedding', 'eventDate' => now()->addDays(10)->toDateString(), 'shift' => 'Day',
            'guestCount' => 10, 'hallName' => 'Royal Hall', 'foodPricePerPerson' => 100, 'photographyPrice' => 0, 'serviceCharge' => 0,
            'advancePaid' => 200, 'status' => 'confirmed',
        ])->assertCreated()->json('id');
    }

    public function test_payment_is_cash_remembers_who_took_it_and_cannot_exceed_the_balance(): void
    {
        Sanctum::actingAs($this->hotel());
        $id = $this->booking(); // total 1000, advance 200 -> 800 remaining

        $this->postJson("/api/bookings/$id/payments", ['date' => now()->toDateString(), 'amount' => 900])->assertStatus(422)->assertJsonValidationErrors('amount');
        $res = $this->postJson("/api/bookings/$id/payments", ['date' => now()->toDateString(), 'amount' => 300, 'method' => 'cash'])->assertOk();
  $res->assertJsonPath('payments.0.method', 'cash');

$this->assertEquals(
    500.0,
    $res->json('remaining')
);
        $this->assertDatabaseHas('booking_payments', ['booking_id' => $id, 'method' => 'cash', 'received_by' => $this->owner->id]);

        $this->postJson("/api/bookings/$id/payments", ['date' => now()->toDateString(), 'amount' => 5, 'method' => 'card'])->assertStatus(422);
    }

    public function test_cancel_keeps_the_unrefunded_cash_as_external_income(): void
    {
        Sanctum::actingAs($this->hotel());
        $id = $this->booking(); // 200 received

        $this->postJson("/api/bookings/$id/cancel", ['refundAmount' => 500])->assertStatus(422);
       $response = $this->postJson("/api/bookings/$id/cancel", [
    'refundAmount' => 50,
    'reason' => 'Family problem',
])->assertOk()
  ->assertJsonPath('status', 'cancelled');

$this->assertEquals(
    50.0,
    $response->json('refundAmount')
);
        $this->assertDatabaseHas('external_income', ['tenant_id' => $this->hotel->id, 'amount' => 150]);

        // cancelling twice does not book the income twice
        $this->postJson("/api/bookings/$id/cancel")->assertOk();
        $this->assertDatabaseCount('external_income', 1);
    }

    public function test_changes_are_written_to_the_audit_log_and_only_the_owner_reads_it(): void
    {
        Sanctum::actingAs($this->hotel());
        $id = $this->booking();
        $this->patchJson("/api/bookings/$id", ['clientName' => 'Changed'])->assertOk();
        $this->deleteJson("/api/bookings/$id")->assertNoContent();

        $res = $this->getJson('/api/audit-logs?subjectType=Booking')->assertOk();
        $this->assertEquals(['deleted', 'updated', 'created'], collect($res->json('data'))->pluck('event')->all());
        $this->assertSame($this->owner->name, $res->json('data.0.user'));
        $this->assertSame('Changed', $res->json('data.1.new.client_name'));
        $this->assertSame('Ahmad', $res->json('data.1.old.client_name'));
        $this->assertArrayNotHasKey('password', $res->json('data.0.old') ?? []);

        // staff can not open it
        $staff = User::create(['name' => 'S', 'email' => 's@test.dev', 'password' => 'secret123', 'role' => 'hotel_staff', 'tenant_id' => $this->hotel->id]);
        Sanctum::actingAs($staff);
        $this->getJson('/api/audit-logs')->assertForbidden();
    }

    public function test_audit_log_of_one_hotel_is_invisible_to_another(): void
    {
        Sanctum::actingAs($this->hotel('a'));
        $this->booking();
        Sanctum::actingAs($this->hotel('b'));
        $this->assertCount(0, $this->getJson('/api/audit-logs?subjectType=Booking')->json('data'));
        $this->assertGreaterThan(0, AuditLog::withoutGlobalScope('tenant')->count());
    }

    public function test_owner_creates_lists_downloads_and_deletes_a_backup(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->hotel());
        $this->booking();

        $id = $this->postJson('/api/backups')->assertCreated()->json('id');
        $this->assertCount(1, $this->getJson('/api/backups')->json('data'));
        $this->get("/api/backups/$id/download")->assertOk();

        $path = \App\Models\Backup::find($id)->path;
        $json = json_decode(gzdecode(Storage::disk('local')->get($path)), true);
        $this->assertCount(1, $json['tables']['bookings']);
        $this->assertSame('Ahmad', $json['tables']['bookings'][0]['client_name']);

        $this->deleteJson("/api/backups/$id")->assertNoContent();
        Storage::disk('local')->assertMissing($path);

        // another hotel can not see or download it
        $other = $this->postJson('/api/backups')->json('id');
        Sanctum::actingAs($this->hotel('b'));
        $this->getJson('/api/backups')->assertJsonCount(0, 'data');
        $this->get("/api/backups/$other/download")->assertNotFound();
    }

    public function test_nightly_command_backs_up_every_hotel_and_keeps_only_the_newest(): void
    {
        Storage::fake('local');
        config(['hotel.backup_keep' => 2]);
        $this->hotel('a');
        $this->hotel('b');
        foreach (range(1, 3) as $i) {
            $this->travel($i)->minutes();
            $this->artisan('hotel:backup')->assertSuccessful();
        }
        $this->assertSame(2, \App\Models\Backup::where('tenant_id', $this->hotel->id)->where('kind', 'auto')->count());
        $this->assertSame(4, \App\Models\Backup::count());
    }

    public function test_export_gives_csv_per_dataset_and_a_zip_with_all(): void
    {
        Sanctum::actingAs($this->hotel());
        $this->booking();

        $csv = $this->get('/api/export/bookings')->assertOk();
        $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('Ahmad', $csv->getContent());
        $this->assertStringNotContainsString('tenant_id', $csv->getContent());

        $this->get('/api/export/nothing')->assertNotFound();
        $this->get('/api/export')->assertOk()->assertHeader('content-disposition');
    }

    public function test_plan_limits_the_number_of_staff_and_an_expired_subscription_is_blocked(): void
    {
        Sanctum::actingAs($this->hotel('s', 3)); // plan with 3 users = owner + 2 staff
        foreach (['a', 'b'] as $x) {
            $this->postJson('/api/staff', ['name' => $x, 'email' => "$x@t.dev", 'password' => 'Secret123', 'permissions' => ['bookings.view']])->assertCreated();
        }
        $this->postJson('/api/staff', ['name' => 'c', 'email' => 'c@t.dev', 'password' => 'Secret123', 'permissions' => ['bookings.view']])->assertStatus(422)->assertJsonValidationErrors('limit');

        $this->hotel->update(['subscription_ends_at' => now()->subDay()->toDateString()]);
        $this->getJson('/api/bookings')->assertStatus(402)->assertJsonPath('code', 'subscription_expired');
        $this->postJson('/api/auth/login', ['email' => 's@test.dev', 'password' => 'secret123'])->assertStatus(402);

        $this->hotel->update(['subscription_ends_at' => now()->addDays(3)->toDateString()]);
        $this->getJson('/api/bookings')->assertOk();
    }

    public function test_new_hotels_start_a_trial_and_super_admin_can_extend_it(): void
    {
        Plan::firstOrCreate(['id' => 'starter'], ['name' => 'Starter', 'price_monthly' => 29, 'max_users' => 3]);
        Sanctum::actingAs(User::create(['name' => 'A', 'email' => 'a@x.dev', 'password' => 'secret123', 'role' => 'super_admin']));
        $res = $this->postJson('/api/hotels', ['name' => 'New', 'ownerName' => 'N', 'ownerEmail' => 'n@x.dev', 'phone' => '1', 'planId' => 'starter', 'currency' => 'AFN'])->assertCreated();
        $this->assertSame(now()->addDays(14)->toDateString(), $res->json('subscriptionEndsAt'));
        $this->assertSame(14, $res->json('daysLeft'));

        $this->patchJson('/api/hotels/' . $res->json('id'), ['subscriptionEndsAt' => now()->addDays(60)->toDateString()])->assertOk()->assertJsonPath('daysLeft', 60);
    }

    public function test_partner_shares_can_not_exceed_100_and_employee_empty_texts_are_saved(): void
    {
        Sanctum::actingAs($this->hotel());
        $p = fn ($share) => ['fullName' => 'P', 'phone' => '1', 'investment' => 0, 'sharePercent' => $share, 'startDate' => '2026-01-01', 'status' => 'active'];
        $this->postJson('/api/partners', $p(60))->assertCreated();
        $this->postJson('/api/partners', $p(50))->assertStatus(422)->assertJsonValidationErrors('sharePercent');
        $this->postJson('/api/partners', $p(40))->assertCreated();

        $this->postJson('/api/employees', ['fullName' => 'E', 'phone' => '1', 'position' => 'Cook', 'department' => 'Kitchen', 'employeeType' => 'Full Time',
            'gender' => 'Male', 'salary' => 100, 'joinDate' => '2026-01-01', 'status' => 'active', 'address' => null, 'notes' => null])->assertCreated();
    }

    public function test_logo_upload_replaces_the_old_file_and_list_can_be_paginated(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->hotel());

        $first = $this->post('/api/my-hotel/logo', ['logo' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])->assertOk()->json('logoUrl');
        $this->assertNotEmpty($first);
        $this->assertCount(1, Storage::disk('public')->allFiles());
        $this->post('/api/my-hotel/logo', ['logo' => UploadedFile::fake()->image('b.png')], ['Accept' => 'application/json'])->assertOk();
        $this->assertCount(1, Storage::disk('public')->allFiles());
        $this->post('/api/my-hotel/logo', ['logo' => UploadedFile::fake()->create('x.pdf', 10)], ['Accept' => 'application/json'])->assertStatus(422);

        foreach (range(1, 3) as $i) {
            $this->booking(['eventDate' => now()->addDays(10 + $i)->toDateString()]);
        }
        $this->getJson('/api/bookings?perPage=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);
        $this->assertCount(3, $this->getJson('/api/bookings')->json());
    }

    public function test_public_platform_info_and_password_reset_flow(): void
    {
        $this->getJson('/api/public/platform')->assertOk()->assertJsonStructure(['platformName', 'supportEmail', 'supportPhone']);

        \Illuminate\Support\Facades\Notification::fake();
        $user = $this->hotel('r');
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        $token = null;
        \Illuminate\Support\Facades\Notification::assertSentTo($user, \Illuminate\Auth\Notifications\ResetPassword::class, function ($n) use (&$token) { $token = $n->token; return true; });

        $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => 'bad', 'password' => 'NewSecret1', 'passwordConfirmation' => 'NewSecret1'])->assertStatus(422);
        $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'NewSecret1', 'passwordConfirmation' => 'NewSecret1'])->assertOk();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'NewSecret1'])->assertOk();
    }
}
