<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;

/** GET /api/audit-logs  -  the hotel's own change history (owner only). Filters: event, subjectType, userId, from, to, q. */
class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['perPage' => ['sometimes', 'integer', 'min:1', 'max:100'], 'from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date']]);

        $query = AuditLog::query()->orderByDesc('created_at')->orderByDesc('id')
            ->when($request->filled('event'), fn ($q) => $q->where('event', $request->query('event')))
            ->when($request->filled('subjectType'), fn ($q) => $q->where('subject_type', $request->query('subjectType')))
            ->when($request->filled('userId'), fn ($q) => $q->where('user_id', $request->query('userId')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('label', 'like', '%' . $request->query('q') . '%')->orWhere('user_name', 'like', '%' . $request->query('q') . '%')));

        $page = $query->paginate((int) $request->query('perPage', 25));

        return response()->json([
            'data' => $page->getCollection()->map(fn (AuditLog $l) => [
                'id' => $l->id, 'at' => $l->created_at?->toIso8601String(), 'userId' => $l->user_id, 'user' => $l->user_name,
                'event' => $l->event, 'subjectType' => $l->subject_type, 'subjectId' => $l->subject_id, 'label' => $l->label,
                'old' => $l->old_values, 'new' => $l->new_values, 'ip' => $l->ip,
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(), 'lastPage' => $page->lastPage()],
        ]);
    }
}
