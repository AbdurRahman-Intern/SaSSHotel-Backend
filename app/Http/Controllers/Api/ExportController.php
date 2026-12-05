<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\ExportService;
use App\Support\Tenancy;

/**
 * GET /api/export            -> ZIP with one CSV per dataset (owner only)
 * GET /api/export/{dataset}  -> one CSV file
 */
class ExportController extends Controller
{
    public function __construct(private ExportService $export) {}

    public function all()
    {
        $path = $this->export->zip(Tenancy::id());
        AuditLog::record('export', 'All data exported (ZIP)');

        return response()->download($path, 'hotel-data-' . now()->format('Ymd') . '.zip')->deleteFileAfterSend(true);
    }

    public function one(string $dataset)
    {
        abort_unless(in_array($dataset, $this->export->datasets(), true), 404);
        AuditLog::record('export', "Exported $dataset (CSV)");

        return response($this->export->csv(Tenancy::id(), $dataset), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$dataset-" . now()->format('Ymd') . '.csv"',
        ]);
    }
}
