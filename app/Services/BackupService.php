<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Hotel;
use Illuminate\Support\Facades\Storage;

/**
 * BackupService  -  a full snapshot of ONE hotel's data as a compressed JSON file (storage/app/backups/<hotel>/...).
 *
 *   manual        the owner pressed "Create backup"
 *   auto          the nightly job (php artisan hotel:backup); only the newest `hotel.backup_keep` are kept
 *   before_delete the Super Admin is deleting the hotel: a last copy is made first and is never pruned
 *
 * The file is plain JSON ({version, hotel, tables:{bookings:[...], ...}}) so it can be read or imported by any tool.
 * Restoring is a deliberate, manual Super Admin operation (never an owner button), because it overwrites live data.
 */
class BackupService
{
    public function create(Hotel $hotel, string $kind = 'manual', ?int $userId = null): Backup
    {
        $tables = [];
        foreach (array_keys(TenantData::MODELS) as $dataset) {
            $tables[$dataset] = TenantData::rows($hotel->id, $dataset);
        }
        $tables += TenantData::menuChildren($hotel->id);

        $payload = json_encode([
            'version' => 1,
            'createdAt' => now()->toIso8601String(),
            'hotel' => $hotel->only(['id', 'name', 'slug', 'owner_name', 'owner_email', 'currency', 'plan_id']),
            'tables' => $tables,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $path = "backups/{$hotel->id}/" . now()->format('Ymd-His') . "-{$kind}.json.gz";
        Storage::disk('local')->put($path, gzencode($payload, 6));

        $backup = Backup::create([
            'tenant_id' => $hotel->id, 'hotel_name' => $hotel->name, 'kind' => $kind, 'path' => $path,
            'size' => Storage::disk('local')->size($path), 'created_by' => $userId,
        ]);

        if ($kind === 'auto') {
            $this->prune($hotel->id);
        }

        return $backup;
    }

    /** Keep only the newest N automatic backups of a hotel. */
    public function prune(string $tenantId): void
    {
        Backup::where('tenant_id', $tenantId)->where('kind', 'auto')->orderByDesc('created_at')->get()
            ->slice((int) config('hotel.backup_keep', 7))
            ->each(fn (Backup $b) => $this->remove($b));
    }

    public function remove(Backup $backup): void
    {
        Storage::disk('local')->delete($backup->path);
        $backup->delete();
    }
}
