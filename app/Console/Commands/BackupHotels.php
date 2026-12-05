<?php

namespace App\Console\Commands;

use App\Models\Hotel;
use App\Services\BackupService;
use Illuminate\Console\Command;

/** php artisan hotel:backup [--hotel=<id>]   -  runs every night (routes/console.php). */
class BackupHotels extends Command
{
    protected $signature = 'hotel:backup {--hotel= : only this hotel id}';
    protected $description = 'Create an automatic backup of every hotel (or one hotel)';

    public function handle(BackupService $backups): int
    {
        $hotels = Hotel::query()->when($this->option('hotel'), fn ($q, $id) => $q->where('id', $id))->get();
        foreach ($hotels as $hotel) {
            $b = $backups->create($hotel, 'auto');
            $this->info("{$hotel->name}: {$b->path} (" . round($b->size / 1024) . ' KB)');
        }

        return self::SUCCESS;
    }
}
