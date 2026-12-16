<?php

namespace App\Http\Controllers\Api;

use App\Domain\Payroll\Services\PayrollSessionService;
use App\Http\Controllers\Controller;
use App\Models\{PayrollRun, PayrollSession};
use Illuminate\Http\{JsonResponse, Request};

class PayrollSessionController extends Controller
{
    public function __construct(
        protected PayrollSessionService $sessions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $active = $this->sessions->ensureActive($request->user()?->id);

        $rows = PayrollSession::query()
            ->with(['creator:id,name', 'closer:id,name'])
            ->withCount(['payrollRuns', 'adjustments', 'loans', 'repayments', 'salaryRevisions'])
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->get();

        // Aggregate net & gross payroll totals per session (non-reversed runs)
        $runTotals = PayrollRun::whereIn('payroll_session_id', $rows->pluck('id'))
            ->where('status', '!=', 'REVERSED')
            ->selectRaw('payroll_session_id, COALESCE(SUM(total_gross_minor), 0) as gross_sum, COALESCE(SUM(total_net_payable_minor), 0) as net_sum')
            ->groupBy('payroll_session_id')
            ->get()
            ->keyBy('payroll_session_id');

        $enriched = $rows->map(function (PayrollSession $s) use ($runTotals) {
            $t = $runTotals->get($s->id);
            $arr = $s->toArray();
            $arr['total_gross_minor'] = (int) ($t->gross_sum ?? 0);
            $arr['total_net_minor'] = (int) ($t->net_sum ?? 0);

            return $arr;
        })->values();

        return $this->ok([
            'active_session' => $active->fresh(),
            'sessions' => $enriched,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period_year' => ['required', 'integer', 'min:2020', 'max:2050'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'name' => ['nullable', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:30'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'activate' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $session = $this->sessions->create($data, $request->user()?->id);

        return $this->ok($session, "Payroll session {$session->name} created.", 201);
    }

    public function activate(PayrollSession $session): JsonResponse
    {
        $updated = $this->sessions->setActive($session);

        return $this->ok($updated, "Active payroll session switched to {$updated->name}.");
    }

    public function lock(PayrollSession $session): JsonResponse
    {
        $updated = $this->sessions->lock($session);

        return $this->ok($updated, "Payroll session {$updated->name} locked for approval.");
    }

    public function unlock(PayrollSession $session): JsonResponse
    {
        $updated = $this->sessions->unlock($session);

        return $this->ok($updated, "Payroll session {$updated->name} unlocked.");
    }

    public function close(Request $request, PayrollSession $session): JsonResponse
    {
        $openNext = $request->boolean('open_next', true);
        $result = $this->sessions->close($session, $request->user()?->id, $openNext);

        $msg = "Payroll session {$result['closed_session']->name} closed.";
        if ($result['next_session']) {
            $msg .= " Activated next session: {$result['next_session']->name}.";
        }

        return $this->ok($result, $msg);
    }

    protected function ok(mixed $data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
