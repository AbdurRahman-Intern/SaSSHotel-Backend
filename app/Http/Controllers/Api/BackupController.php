<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Hotel;
use App\Services\BackupService;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** /api/backups  -  the owner's backups (list, create, download, delete). Owner only; always limited to the own hotel. */
class BackupController extends Controller
{
    public function __construct(private BackupService $backups) {}

    private function mine()
    {
        return Backup::where('tenant_id', Tenancy::id());
    }

    private function row(Backup $b): array
    {
        return ['id' => $b->id, 'kind' => $b->kind, 'size' => (int) $b->size, 'createdAt' => $b->created_at?->toIso8601String()];
    }

    public function index()
    {
        return response()->json(['data' => $this->mine()->orderByDesc('created_at')->get()->map(fn ($b) => $this->row($b))->values()]);
    }

    public function store(Request $request)
    {
        $hotel = Hotel::findOrFail(Tenancy::id());
        $backup = $this->backups->create($hotel, 'manual', $request->user()->id);
        AuditLog::record('backup', 'Backup created');

        return response()->json($this->row($backup), 201);
    }

    public function download(string $id)
    {
        $backup = $this->mine()->findOrFail($id);
        abort_unless(Storage::disk('local')->exists($backup->path), 404, 'Backup file is missing.');
        AuditLog::record('backup_download', 'Backup downloaded');

        return Storage::disk('local')->download($backup->path, 'backup-' . $backup->created_at->format('Ymd-His') . '.json.gz');
    }

    public function destroy(string $id)
    {
        $backup = $this->mine()->findOrFail($id);
        $this->backups->remove($backup);
        AuditLog::record('backup_delete', 'Backup deleted');

        return response()->noContent();
    }
}
