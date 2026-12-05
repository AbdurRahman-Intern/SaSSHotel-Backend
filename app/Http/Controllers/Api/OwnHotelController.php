<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\HotelResource;
use App\Models\Hotel;
use App\Support\Tenancy;
use Illuminate\Http\Request;

/**
 * OwnHotelController  -  the Hotel Settings page. An owner reads/updates ONLY their own hotel.
 *   GET /api/my-hotel      PATCH /api/my-hotel
 * The hotel id always comes from the logged-in user, never from the URL.
 */
class OwnHotelController extends Controller
{
    public function show()
    {
        return new HotelResource(Hotel::findOrFail(Tenancy::id()));
    }

    public function update(Request $request)
    {
        $hotel = Hotel::findOrFail(Tenancy::id());

        // Owners may edit contact + display settings, NOT plan or status (only the Super Admin can).
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:40'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'contactEmail' => ['sometimes', 'email'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'dateFormat' => ['sometimes', 'string', 'max:20'],
            // % of a booking's service charge shared among the eligible staff; % of photography money that goes to the vendor.
            'serviceChargePercent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'vendorSharePercent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ]);

        $hotel->update(collect($data)->mapWithKeys(fn ($v, $k) => [\Illuminate\Support\Str::snake($k) => $v])->all());
        \App\Models\AuditLog::record('updated', 'Hotel settings', null, [], $data);

        return new HotelResource($hotel);
    }

    /**
     * POST /api/my-hotel/logo  (multipart: logo = image, max 2 MB)  ->  the hotel with the new logoUrl.
     * Stored on the public disk (run `php artisan storage:link` once). The old logo file is deleted.
     */
    public function uploadLogo(Request $request)
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048']]);
        $hotel = Hotel::findOrFail(Tenancy::id());

        $this->deleteLogoFile($hotel);
        $path = $request->file('logo')->store("logos/{$hotel->id}", 'public');
        $hotel->update(['logo_url' => \Illuminate\Support\Facades\Storage::disk('public')->url($path)]);
        \App\Models\AuditLog::record('updated', 'Hotel logo changed');

        return new HotelResource($hotel);
    }

    /** DELETE /api/my-hotel/logo */
    public function deleteLogo()
    {
        $hotel = Hotel::findOrFail(Tenancy::id());
        $this->deleteLogoFile($hotel);
        $hotel->update(['logo_url' => null]);

        return new HotelResource($hotel);
    }

    private function deleteLogoFile(Hotel $hotel): void
    {
        $prefix = \Illuminate\Support\Facades\Storage::disk('public')->url('');
        if ($hotel->logo_url && str_starts_with($hotel->logo_url, $prefix)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete(substr($hotel->logo_url, strlen($prefix)));
        }
    }
}
