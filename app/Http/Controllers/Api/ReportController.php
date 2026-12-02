<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ProfitLossService;
use Illuminate\Http\Request;

/**
 * ReportController  -  GET /api/reports/profit-loss?year=2026&month=11
 *
 * `month` is optional: leave it out to get the whole year.
 * The detailed numbers are built in ProfitLossService.
 */
class ReportController extends Controller
{
    public function profitLoss(Request $request, ProfitLossService $report)
    {
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);

        return response()->json($report->build($data['year'] ?? (int) now()->year, $data['month'] ?? null));
    }
}
