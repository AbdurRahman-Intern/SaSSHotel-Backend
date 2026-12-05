<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** Backup  -  one snapshot file of a hotel's data (see App\Services\BackupService). Not tenant-scoped: queried by tenant_id on purpose. */
class Backup extends Model
{
    use HasUlids;

    protected $fillable = ['tenant_id', 'hotel_name', 'kind', 'path', 'size', 'created_by'];
}
