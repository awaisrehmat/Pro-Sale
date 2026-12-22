<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ActivityAuditService;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Tenancy\CompanyContext;
use Illuminate\Http\{JsonResponse, Request, Response};

class ActivityLogController extends Controller
{
    public function __construct(
        private readonly ActivityAuditService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $companyId = app(CompanyContext::class)->requireId();
        $feed = $this->audit->feed(
            $request->only(['module', 'outcome', 'user_id', 'date_from', 'date_to', 'search']),
            (bool) $actor?->is_group_admin
        );
        $feed['users'] = User::query()
            ->where('group_id', $actor->group_id)
            ->where(function ($q) use ($companyId) {
                $q->where('is_group_admin', true)
                    ->orWhereHas('companies', fn ($c) => $c->where('companies.id', $companyId));
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return response()->json([
            'success' => true,
            'data' => $feed,
        ]);
    }

    public function exportCsv(Request $request): Response
    {
        $feed = $this->audit->feed(
            $request->only(['module', 'outcome', 'user_id', 'date_from', 'date_to', 'search']),
            (bool) $request->user()?->is_group_admin
        );
        $csv = $this->audit->toCsv($feed);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="activity-audit-log-'.now()->format('Y-m-d').'.csv"',
        ]);
    }
}
