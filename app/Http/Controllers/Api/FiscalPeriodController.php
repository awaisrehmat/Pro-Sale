<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\FiscalPeriodService;
use App\Http\Controllers\Controller;
use App\Models\FiscalPeriod;
use App\Tenancy\FinancialYearContext;
use Illuminate\Http\Request;

class FiscalPeriodController extends Controller
{
    public function index(FiscalPeriodService $service)
    {
        $year = app(FinancialYearContext::class)->financialYear();
        if ($year) {
            $service->ensurePeriodsForYear($year);
        }

        return $this->ok(
            FiscalPeriod::with('financialYear:id,name', 'softClosedBy:id,name', 'lockedBy:id,name')
                ->orderByDesc('year')
                ->orderByDesc('month')
                ->get()
        );
    }

    public function softClose(Request $request, FiscalPeriod $period, FiscalPeriodService $service)
    {
        return $this->ok($service->softClose($period, $request->user()->id), 'Fiscal period soft-closed.');
    }

    public function reopen(FiscalPeriod $period, FiscalPeriodService $service)
    {
        return $this->ok($service->reopen($period), 'Fiscal period reopened.');
    }

    public function lock(Request $request, FiscalPeriod $period, FiscalPeriodService $service)
    {
        return $this->ok($service->lock($period, $request->user()->id), 'Fiscal period permanently locked.');
    }

    private function ok($data, string $message = 'Fiscal periods retrieved.', int $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
