<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ActivityAuditService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\{JsonResponse, Request, Response};

class ActivityLogController extends Controller
{
    public function __construct(
        private readonly ActivityAuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $feed = $this->audit->feed($request->only(['module', 'outcome', 'user_id', 'date_from', 'date_to', 'search']));
        $feed['users'] = User::orderBy('name')->get(['id', 'name', 'email']);

        return response()->json([
            'success' => true,
            'data' => $feed,
        ]);
    }

    public function exportCsv(Request $request): Response
    {
        $feed = $this->audit->feed($request->only(['module', 'outcome', 'user_id', 'date_from', 'date_to', 'search']));
        $csv = $this->audit->toCsv($feed);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="activity-audit-log-'.now()->format('Y-m-d').'.csv"',
        ]);
    }
}
