<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\HotelResource;
use App\Models\ActivityLog;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * HotelController  -  SUPER ADMIN only (see routes/api.php): manage the hotels (tenants).
 *
 * Creating a hotel ALSO creates its owner login (the owner can then sign in).
 * Hotel is the tenant itself, so this controller does not use BelongsToTenant.
 */
class HotelController extends Controller
{
    private function rules(?string $id = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'ownerName' => ['required', 'string', 'max:255'],
            'ownerEmail' => ['required', 'email'],
            'phone' => ['required', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'planId' => ['required', Rule::exists('plans', 'id')],
            'currency' => ['required', 'string', 'size:3'],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
            'contactEmail' => ['nullable', 'email'],
            // last day the hotel may use the system (cash subscription). null = no end date.
            'subscriptionEndsAt' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /** GET /api/hotels */
    public function index()
    {
        return HotelResource::collection(Hotel::orderByDesc('created_at')->get());
    }

    /** GET /api/hotels/{id} */
    public function show(string $id)
    {
        return new HotelResource(Hotel::findOrFail($id));
    }

    /**
     * POST /api/hotels  -  registers a hotel AND creates its owner login.
     *
     * `ownerPassword` is optional. When it is missing, the server generates a random 12-character password
     * and returns it ONCE as `temporaryPassword` in the response. The Super Admin must hand it to the owner
     * (it is never stored in readable form and can not be shown again).
     * Besides that, a "set your password" e-mail is sent to the owner when mail is configured (`inviteSent` tells if it worked).
     * The new hotel starts a FREE TRIAL: subscription_ends_at = today + platform setting `trialDays`.
     */
    public function store(Request $request)
    {
        $data = $request->validate(array_merge($this->rules(), [
            'ownerPassword' => ['nullable', 'string', \App\Support\PasswordRule::make()],
            // unique:users = the owner's e-mail becomes the login, so it must not exist yet.
            'ownerEmail' => ['required', 'email', 'unique:users,email'],
        ]));

        $generated = empty($data['ownerPassword']);
        $password = $generated ? Str::password(12) : $data['ownerPassword'];

        $hotel = DB::transaction(function () use ($data, $password, $generated) {
            $hotel = Hotel::create([
                'name' => $data['name'],
                'slug' => Str::slug($data['name']) . '-' . Str::lower(Str::random(4)),
                'owner_name' => $data['ownerName'],
                'owner_email' => $data['ownerEmail'],
                'phone' => $data['phone'],
                'address' => $data['address'] ?? '',
                'status' => 'active',
                'plan_id' => $data['planId'],
                'registered_at' => now()->toDateString(),
                'currency' => strtoupper($data['currency']),
                'contact_email' => $data['contactEmail'] ?? $data['ownerEmail'],
                'subscription_ends_at' => now()->addDays((int) \App\Models\PlatformSetting::all_()['trialDays'])->toDateString(),
            ]);

            User::create([
                'name' => $data['ownerName'],
                'email' => $data['ownerEmail'],
                'password' => $password, // hashed automatically by the User cast
                'role' => 'hotel_owner',
                'tenant_id' => $hotel->id,
                'must_change_password' => $generated, // a generated password must be replaced at first login
            ]);

            ActivityLog::record("New hotel registered: {$hotel->name}");

            return $hotel;
        });

        // The normal hotel JSON, plus the generated password (only when we generated one).
        $json = (new HotelResource($hotel))->resolve();
        if ($generated) {
            $json['temporaryPassword'] = $password;
        }
        $json['inviteSent'] = false;
        try {
            $json['inviteSent'] = \Illuminate\Support\Facades\Password::sendResetLink(['email' => $data['ownerEmail']]) === \Illuminate\Support\Facades\Password::RESET_LINK_SENT;
        } catch (\Throwable $e) {
            report($e); // mail is not configured yet: the Super Admin gives the owner the password by hand
        }

        return response()->json($json, Response::HTTP_CREATED);
    }

    /** PATCH /api/hotels/{id}  (also used to suspend/activate: send {"status":"suspended"}) */
    public function update(Request $request, string $id)
    {
        $hotel = Hotel::findOrFail($id);

        $data = $request->validate(collect($this->rules($id))
            ->except('ownerEmail') // the owner's login e-mail is changed with PATCH /hotels/{id}/owner (HotelOwnerController)
            ->map(fn ($r) => array_merge(['sometimes'], array_values(array_diff((array) $r, ['required']))))
            ->all());

        $map = [
            'name' => 'name', 'ownerName' => 'owner_name', 'phone' => 'phone', 'address' => 'address',
            'planId' => 'plan_id', 'currency' => 'currency', 'status' => 'status', 'contactEmail' => 'contact_email',
            'subscriptionEndsAt' => 'subscription_ends_at',
        ];
        $changes = [];
        foreach ($map as $input => $column) {
            if (array_key_exists($input, $data)) {
                $changes[$column] = $data[$input];
            }
        }
        $hotel->update($changes);

        // The owner's name lives in two places (hotels.owner_name and users.name). Keep them equal.
        if (isset($changes['owner_name'])) {
            User::where('tenant_id', $hotel->id)->where('email', $hotel->owner_email)->update(['name' => $changes['owner_name']]);
        }

        if (array_key_exists('subscription_ends_at', $changes)) {
            ActivityLog::record("Subscription of {$hotel->name} set to " . ($changes['subscription_ends_at'] ?? 'no end date') . ' (cash payment)');
        }
        if (($changes['status'] ?? null) === 'suspended') {
            ActivityLog::record("Hotel suspended: {$hotel->name}");
        }

        return new HotelResource($hotel);
    }

    /**
     * DELETE /api/hotels/{id}  ->  204
     *
     * PERMANENTLY deletes the hotel, its owner login(s) and ALL of its data (bookings, stock, staff, finances ...).
     * The business tables are linked to the hotel with ON DELETE CASCADE, so MySQL removes their rows by itself.
     * The `users` table is linked with RESTRICT (safer), so we delete the users first, in the same transaction.
     *
     * SAFETY: only a SUSPENDED hotel can be deleted. That forces a deliberate two-step: suspend first, delete after.
     * It also means nobody is logged in and working while their data disappears.
     * Before anything is removed a last backup file is made (kind `before_delete`, never pruned) so the data can be recovered by hand.
     */
    public function destroy(string $id)
    {
        $hotel = Hotel::findOrFail($id);

        if ($hotel->status !== 'suspended') {
            throw ValidationException::withMessages(['hotel' => 'Suspend the hotel before deleting it.']);
        }

        app(\App\Services\BackupService::class)->create($hotel, 'before_delete', request()->user()?->id);

        DB::transaction(function () use ($hotel) {
            // This table is linked with RESTRICT, so it is emptied first (the backup above keeps a copy).
            DB::table('hawala_additions')->where('tenant_id', $hotel->id)->delete();
            foreach ($hotel->users as $user) {
                $user->tokens()->delete(); // log the person out everywhere
                $user->delete();
            }
            $hotel->delete(); // cascades to every business table
        });

        ActivityLog::record("Hotel deleted: {$hotel->name}");

        return response()->noContent();
    }
}