<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService, PayrollSessionService};
use App\Http\Controllers\Controller;
use App\Models\{Employee, EmployeeLoan, EmployeeLoanRepayment, HrDepartment, HrPayrollAdjustment, PayrollItem, PayrollRun, PayrollSession};
use App\Services\Pdf\PayslipPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class PayrollController extends Controller
{
    public function dashboard(Request $request, PayrollSessionService $sessions): JsonResponse
    {
        $activeSession = $sessions->ensureActive($request->user()?->id);
        $sessionId = $request->filled('payroll_session_id') ? $request->integer('payroll_session_id') : null;

        $runs = PayrollRun::currentFinancialYear()
            ->where('status', '!=', 'REVERSED')
            ->when($sessionId, fn ($q) => $q->where('payroll_session_id', $sessionId))
            ->orderBy('period_year')
            ->orderBy('period_month')
            ->get();

        $activeEmployees = Employee::with('department:id,code,name')
            ->whereIn('status', ['ACTIVE', 'PROBATION'])
            ->where('is_active', true)
            ->get();

        $activeLoans = EmployeeLoan::where('status', 'ACTIVE')->where('remaining_minor', '>', 0)->get();
        $heldItems = PayrollItem::with(['employee:id,employee_code,name', 'payrollRun:id,run_number,period_year,period_month'])
            ->where('payout_status', 'HELD')
            ->get();

        $deptCost = HrDepartment::orderBy('name')->get()->map(function (HrDepartment $dept) use ($activeEmployees) {
            $emps = $activeEmployees->where('department_id', $dept->id);

            return [
                'id' => $dept->id,
                'code' => $dept->code,
                'name' => $dept->name,
                'headcount' => $emps->count(),
                'monthly_base_minor' => (int) $emps->sum(fn ($e) => $e->base_salary_minor + $e->stipend_minor),
            ];
        })->filter(fn ($d) => $d['headcount'] > 0)->values();

        $bankCount = $activeEmployees->where('payment_mode', 'BANK')->count();
        $cashCount = $activeEmployees->where('payment_mode', 'CASH')->count();
        $bankMinor = (int) $activeEmployees->where('payment_mode', 'BANK')->sum(fn ($e) => $e->base_salary_minor + $e->stipend_minor);
        $cashMinor = (int) $activeEmployees->where('payment_mode', 'CASH')->sum(fn ($e) => $e->base_salary_minor + $e->stipend_minor);

        $latestRun = $runs->last();

        return $this->ok([
            'summary' => [
                'active_payroll_staff' => $activeEmployees->count(),
                'monthly_base_commitment_minor' => (int) $activeEmployees->sum(fn ($e) => $e->base_salary_minor + $e->stipend_minor),
                'ytd_gross_minor' => (int) $runs->sum('total_gross_minor'),
                'ytd_net_minor' => (int) $runs->sum('total_net_payable_minor'),
                'ytd_tax_minor' => (int) $runs->sum('total_tax_minor'),
                'ytd_loan_recovered_minor' => (int) $runs->sum('total_loan_deduction_minor'),
                'active_loans_count' => $activeLoans->count(),
                'active_loans_exposure_minor' => (int) $activeLoans->sum('remaining_minor'),
                'held_salaries_count' => $heldItems->count(),
                'held_salaries_minor' => (int) $heldItems->sum('net_salary_minor'),
                'runs_count' => $runs->count(),
                'latest_stage' => $latestRun?->stage,
            ],
            'monthly_trend' => $runs->map(fn (PayrollRun $r) => [
                'id' => $r->id,
                'run_number' => $r->run_number,
                'label' => date('M Y', mktime(0, 0, 0, $r->period_month, 1, $r->period_year)),
                'stage' => $r->stage,
                'gross_minor' => $r->total_gross_minor,
                'net_minor' => $r->total_net_payable_minor,
                'tax_minor' => $r->total_tax_minor,
                'loan_minor' => $r->total_loan_deduction_minor,
            ])->values(),
            'department_costs' => $deptCost,
            'payment_modes' => [
                'bank_count' => $bankCount,
                'bank_minor' => $bankMinor,
                'cash_count' => $cashCount,
                'cash_minor' => $cashMinor,
            ],
            'held_items' => $heldItems,
            'active_session' => $activeSession,
        ]);
    }

    public function pipeline(Request $request, PayrollSessionService $sessions): JsonResponse
    {
        $activeSession = $sessions->ensureActive($request->user()?->id);
        $sessionId = $request->filled('payroll_session_id') ? $request->integer('payroll_session_id') : null;

        $runs = PayrollRun::currentFinancialYear()
            ->where('status', '!=', 'REVERSED')
            ->when($sessionId, fn ($q) => $q->where('payroll_session_id', $sessionId))
            ->with([
                'payrollSession:id,code,name,status,is_active',
                'items.employee:id,employee_code,name,department_id,designation_id,designation,bank_name,bank_account_number,iban,payment_mode',
                'items.employee.department:id,code,name',
                'items.employee.designationRef:id,title',
                'items.employeeLoan:id,loan_number,loan_type,remaining_minor',
                'hrApprover:id,name',
                'financeApprover:id,name',
                'distributor:id,name',
            ])
            ->latest('period_year')
            ->latest('period_month')
            ->latest('id')
            ->get();

        $heldItems = PayrollItem::with([
            'employee:id,employee_code,name,department_id,designation_id,designation,bank_name,iban,payment_mode',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'payrollRun:id,run_number,period_year,period_month,status,stage,payroll_session_id',
            'payrollRun.payrollSession:id,code,name,status',
        ])
            ->where('payout_status', 'HELD')
            ->whereHas('payrollRun', fn ($r) => $r->where('status', '!=', 'REVERSED'))
            ->when($sessionId, fn ($q) => $q->whereHas('payrollRun', fn ($r) => $r->where('payroll_session_id', $sessionId)))
            ->latest('id')
            ->get();

        $genRuns = $runs->where('stage', 'GENERATED')->values();
        $hrRuns = $runs->where('stage', 'HR_PENDING')->values();
        $finRuns = $runs->where('stage', 'HR_APPROVED')->values();
        $disRuns = $runs->filter(fn ($r) => in_array($r->stage, ['FINANCE_APPROVED', 'DISTRIBUTED'], true))->values();

        $state = [
            'gen' => $genRuns->isNotEmpty(),
            'hr' => $hrRuns->isNotEmpty(),
            'fin' => $finRuns->isNotEmpty(),
            'dis' => $disRuns->contains(fn ($r) => $r->items->contains(fn ($i) => $i->payout_status === 'PENDING' && $i->net_salary_minor > 0)),
            'pending' => $heldItems->isNotEmpty(),
        ];

        $counts = [
            'gen' => (int) $genRuns->sum(fn ($r) => $r->items->count()),
            'hr' => (int) $hrRuns->sum(fn ($r) => $r->items->count()),
            'fin' => (int) $finRuns->sum(fn ($r) => $r->items->count()),
            'dis' => (int) $disRuns->sum(fn ($r) => $r->items->count()),
            'pending' => $heldItems->count(),
        ];

        return $this->ok([
            'active_session' => $activeSession,
            'state' => $state,
            'counts' => $counts,
            'runs' => $runs,
            'held_items' => $heldItems,
        ]);
    }

    public function showRun(PayrollRun $payrollRun): JsonResponse
    {
        $payrollRun->load([
            'items.employee:id,employee_code,name,cnic,department_id,designation_id,designation,bank_name,bank_account_title,bank_account_number,iban,payment_mode',
            'items.employee.department:id,code,name',
            'items.employee.designationRef:id,title',
            'items.employeeLoan:id,loan_number,remaining_minor',
            'hrApprover:id,name',
            'financeApprover:id,name',
            'distributor:id,name',
        ]);

        return $this->ok($payrollRun);
    }

    public function generateRun(Request $request, PayrollService $service, ChartOfAccountsService $coa): JsonResponse
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'payroll_session_id' => ['nullable', 'integer', TenantRule::exists('payroll_sessions')],
            'period_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'posting_date' => ['required', 'date', FinancialYearRule::date()],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'notes' => ['nullable', 'string', 'max:500'],
            'allow_multiple' => ['sometimes', 'boolean'],
        ]);

        $run = $service->generateMonthlyRun($data, $request->user()->id);

        return $this->ok($run, "Monthly payroll {$run->run_number} generated in Stage 1 (Salary Generation). Review deductions/OT and click Proceed for HR Approval.", 201);
    }

    public function proceedToHr(Request $request, PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $run = $service->proceedToHrReview($payrollRun, $request->user()->id);

        return $this->ok($run, "Payroll {$run->run_number} moved to Stage 2 (HR Approval).");
    }

    public function revertStage(PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $run = $service->revertStage($payrollRun);

        return $this->ok($run, "Payroll {$run->run_number} returned to {$run->stage}.");
    }

    public function updateItem(Request $request, PayrollItem $item, PayrollService $service): JsonResponse
    {
        $data = $request->validate([
            'deductible_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
            'overtime_minutes' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'attendance_deduction_minor' => ['nullable', 'integer', 'min:0'],
            'overtime_pay_minor' => ['nullable', 'integer', 'min:0'],
            'hold' => ['nullable', 'boolean'],
            'hold_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $service->updateStageOneItem($item, $data);

        return $this->ok($updated, 'Salary item recalculated cleanly.');
    }

    public function syncAdjustments(PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $run = $service->syncFinanceAdjustments($payrollRun);

        return $this->ok($run, "Synced approved allowances, bonuses, fines, and loan installments for {$run->run_number}.");
    }

    public function hrApproveRun(Request $request, PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $run = $service->hrApproveRun($payrollRun, $request->user()->id);

        return $this->ok($run, "Payroll {$run->run_number} HR-approved → moved to Stage 3 (Finance Approval).");
    }

    public function financeApproveRun(Request $request, PayrollRun $payrollRun, PayrollService $service, ChartOfAccountsService $coa): JsonResponse
    {
        $coa->ensureSeededForActiveCompany();
        $run = $service->financeApproveRun($payrollRun, $request->user()->id);

        return $this->ok($run, "Payroll {$run->run_number} Finance-approved and posted to General Ledger → moved to Stage 4 (Salary Distribution).");
    }

    public function distributeRun(Request $request, PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'payment_date' => ['required', 'date', FinancialYearRule::date()],
            'payment_mode_filter' => ['nullable', 'in:ALL,BANK,CASH'],
        ]);

        $run = $service->distributeRun(
            $payrollRun,
            $data['payment_method'],
            $data['payment_date'],
            $request->user()->id,
            $data['payment_mode_filter'] ?? null,
        );

        return $this->ok($run, "Payroll {$run->run_number} salaries distributed and GL payout posted.");
    }

    public function destroyRun(PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $service->deleteDraftRun($payrollRun);

        return $this->ok(null, 'Draft payroll run deleted.');
    }

    public function toggleHold(Request $request, PayrollItem $item, PayrollService $service): JsonResponse
    {
        $data = $request->validate([
            'hold' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $service->toggleHoldItem($item, (bool) $data['hold'], $data['reason'] ?? null);

        return $this->ok($updated, $data['hold'] ? 'Employee salary placed on hold.' : 'Employee salary released back to distribution queue.');
    }

    public function releaseHeld(Request $request, PayrollItem $item, PayrollService $service): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'payment_date' => ['required', 'date', FinancialYearRule::date()],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        $released = $service->releaseHeldItem($item, $data['payment_method'], $data['payment_date'], $data['reference'] ?? null, $request->user()->id);

        return $this->ok($released, 'Held salary disbursed and posted to General Ledger.');
    }

    public function payslipPdf(PayrollItem $item, PayslipPdfService $pdfService): Response
    {
        $content = $pdfService->generate($item);
        $code = $item->employee?->employee_code ?? $item->employee_id;

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="payslip-'.$code.'-'.$item->id.'.pdf"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function essPayslipPdf(Request $request, PayrollItem $item, PayslipPdfService $pdfService): Response
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless($item->employee_id === $employee->id, 403);

        return $this->payslipPdf($item, $pdfService);
    }

    public function bankAdviceCsv(PayrollRun $payrollRun): Response
    {
        $payrollRun->loadMissing('items.employee.department');
        $lines = ['Employee Code,Employee Name,Department,CNIC,Payment Mode,Bank Name,Account Title,Account Number,IBAN,Payout Status,Net Payable'];

        $escape = function (?string $v): string {
            $t = (string) ($v ?? '');
            if (preg_match('/^[=+\-@\t\r]/', $t)) {
                $t = "'".$t;
            }

            return '"'.str_replace('"', '""', $t).'"';
        };

        foreach ($payrollRun->items as $item) {
            if ($item->payout_status === 'HELD') {
                continue;
            }
            $e = $item->employee;
            $lines[] = implode(',', [
                $escape($e?->employee_code),
                $escape($e?->name),
                $escape($e?->department?->name),
                $escape($e?->cnic),
                $escape($item->payment_mode),
                $escape($e?->bank_name),
                $escape($e?->bank_account_title ?: $e?->name),
                $escape($e?->bank_account_number),
                $escape($e?->iban),
                $escape($item->payout_status),
                number_format($item->net_salary_minor / 100, 2, '.', ''),
            ]);
        }

        $csv = implode("\n", $lines)."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="bank-advice-'.$payrollRun->run_number.'.csv"',
        ]);
    }

    // --- Pay Components (Allowances, Fuel, Welfare, Bonuses, Arrears, Fines, Dues) ---
    public function adjustments(Request $request): JsonResponse
    {
        $query = HrPayrollAdjustment::with([
            'employee:id,employee_code,name,department_id,designation_id,designation',
            'employee.department:id,code,name',
            'appliedRun:id,run_number',
        ]);

        if ($sessionId = $request->query('payroll_session_id')) {
            $session = PayrollSession::find((int) $sessionId);
            if ($session) {
                $query->where(function ($q) use ($session) {
                    $q->where('payroll_session_id', $session->id)
                        ->orWhere(fn ($r) => $r->where('is_recurring', true)
                            ->where(fn ($dt) => $dt->where('period_year', '<', $session->period_year)
                                ->orWhere(fn ($s) => $s->where('period_year', $session->period_year)->where('period_month', '<=', $session->period_month))));
                });
            }
        } else {
            if ($year = $request->query('period_year')) {
                $query->where('period_year', (int) $year);
            }
            if ($month = $request->query('period_month')) {
                $query->where('period_month', (int) $month);
            }
        }
        if ($deptId = $request->query('department_id')) {
            $query->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($empId = $request->query('employee_id')) {
            $query->where('employee_id', $empId);
        }
        if ($cat = $request->query('category')) {
            $query->where('category', $cat);
        }
        if ($dir = $request->query('direction')) {
            $query->where('direction', $dir);
        }

        return $this->ok($query->latest('id')->paginate(30));
    }

    public function storeAdjustment(Request $request, PayrollSessionService $sessions): JsonResponse
    {
        $data = $request->validate([
            'payroll_session_id' => ['nullable', 'integer', TenantRule::exists('payroll_sessions')],
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'period_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'category' => ['required', 'in:ALLOWANCE,FUEL,WELFARE,BONUS,ARREARS,STIPEND,FINE,DUES,TAX_HOLDING,OTHER_EARNING,OTHER_DEDUCTION'],
            'direction' => ['required', 'in:EARNING,DEDUCTION'],
            'title' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'is_recurring' => ['sometimes', 'boolean'],
            'is_taxable' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $session = $sessions->resolve(
            ! empty($data['payroll_session_id']) ? (int) $data['payroll_session_id'] : null,
            (int) $data['period_year'],
            (int) $data['period_month'],
            $request->user()->id,
        );
        $sessions->assertWritable($session, 'add pay components');

        $adj = HrPayrollAdjustment::create([
            'payroll_session_id' => $session->id,
            'employee_id' => $data['employee_id'],
            'period_year' => $session->period_year,
            'period_month' => $session->period_month,
            'category' => $data['category'],
            'direction' => $data['direction'],
            'title' => trim($data['title']),
            'amount_minor' => Money::fromDecimal($data['amount'])->minor,
            'is_recurring' => (bool) ($data['is_recurring'] ?? false),
            'is_taxable' => (bool) ($data['is_taxable'] ?? ($data['direction'] === 'EARNING')),
            'status' => 'APPROVED',
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()->id,
            'approved_by' => $request->user()->id,
        ]);

        return $this->ok($adj->load('employee:id,employee_code,name'), 'Pay component saved.', 201);
    }

    public function destroyAdjustment(HrPayrollAdjustment $adjustment): JsonResponse
    {
        if ($adjustment->status === 'APPLIED') {
            return response()->json(['success' => false, 'message' => 'Cannot delete a pay component already applied to a posted payroll run.'], 422);
        }
        $adjustment->delete();

        return $this->ok(null, 'Pay component removed.');
    }

    // --- Existing Backward-Compatible Endpoints ---
    public function employees(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 15)));

        return $this->ok(Employee::orderBy('name')->paginate($perPage));
    }

    public function storeEmployee(Request $request)
    {
        $data = $request->validate([
            'employee_code' => ['required', 'string', 'max:40', TenantRule::unique('employees', 'employee_code')],
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'designation' => ['nullable', 'string', 'max:100'],
            'base_salary' => ['required', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        $employee = Employee::create([
            'employee_code' => $data['employee_code'],
            'name' => $data['name'],
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'designation' => $data['designation'] ?? null,
            'base_salary_minor' => Money::fromDecimal($data['base_salary'])->minor,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->ok($employee, 'Employee created.', 201);
    }

    public function loans(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 30)));
        $query = EmployeeLoan::currentFinancialYear()
            ->with([
                'employee:id,employee_code,name,department_id,designation_id,designation',
                'employee.department:id,code,name',
                'employee.designationRef:id,title',
            ])
            ->withCount('repayments')
            ->latest('disbursed_date')
            ->latest('id');

        if ($request->filled('payroll_session_id')) {
            $query->where('payroll_session_id', $request->integer('payroll_session_id'));
        }
        if ($request->filled('loan_type')) {
            $query->where('loan_type', $request->string('loan_type')->toString());
        }
        if ($request->filled('repayment_mode')) {
            $query->where('repayment_mode', $request->string('repayment_mode')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('department_id')) {
            $deptId = $request->integer('department_id');
            $query->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }

        $paginated = $query->paginate($perPage);

        $allActive = EmployeeLoan::currentFinancialYear()->where('status', 'ACTIVE')->get();
        $totalRepaid = (int) EmployeeLoan::currentFinancialYear()->where('status', '!=', 'REVERSED')->sum('total_repaid_minor');

        $payload = $paginated->toArray();
        $payload['summary'] = [
            'active_loans_count' => $allActive->where('loan_type', 'LOAN')->count(),
            'active_loans_minor' => (int) $allActive->where('loan_type', 'LOAN')->sum('remaining_minor'),
            'active_advances_count' => $allActive->where('loan_type', 'SALARY_ADVANCE')->count(),
            'active_advances_minor' => (int) $allActive->where('loan_type', 'SALARY_ADVANCE')->sum('remaining_minor'),
            'total_repaid_minor' => $totalRepaid,
            'active_total_count' => $allActive->count(),
        ];

        return $this->ok($payload);
    }

    public function disburseLoan(Request $request, EmployeeLoanService $service, ChartOfAccountsService $coa)
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'payroll_session_id' => ['nullable', 'integer', TenantRule::exists('payroll_sessions')],
            'employee_id' => ['required', TenantRule::exists('employees')->where('is_active', true)],
            'loan_type' => ['nullable', 'in:LOAN,SALARY_ADVANCE'],
            'repayment_mode' => ['nullable', 'in:SALARY,MANUAL,BOTH'],
            'target_period_year' => ['nullable', 'integer', 'min:2020', 'max:2050'],
            'target_period_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'disbursed_date' => ['required', 'date', FinancialYearRule::date()],
            'principal' => ['required', 'numeric', 'gt:0'],
            'installment' => ['nullable', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'notes' => ['nullable', 'string'],
        ]);

        $loan = $service->disburse($data, $request->user()->id);
        $label = $loan->loan_type === 'SALARY_ADVANCE' ? 'Salary advance' : 'Employee loan';

        return $this->ok($loan, "{$label} {$loan->loan_number} disbursed and posted to GL.", 201);
    }

    public function loanRepayments(EmployeeLoan $loan)
    {
        $loan->load([
            'employee:id,employee_code,name,department_id',
            'employee.department:id,code,name',
            'repayments.payrollRun:id,run_number,period_year,period_month',
            'repayments.creator:id,name',
            'repayments.glTransaction:id,transaction_number',
        ]);

        return $this->ok([
            'loan' => $loan,
            'repayments' => $loan->repayments,
        ]);
    }

    public function recordLoanRepayment(Request $request, EmployeeLoan $loan, EmployeeLoanService $service, ChartOfAccountsService $coa)
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'payroll_session_id' => ['nullable', 'integer', TenantRule::exists('payroll_sessions')],
            'repayment_date' => ['required', 'date', FinancialYearRule::date()],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'reference_number' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $repayment = $service->recordManualRepayment($loan, $data, $request->user()->id);

        return $this->ok($repayment, "Manual repayment {$repayment->repayment_number} recorded and posted to GL.", 201);
    }

    public function reverseLoanRepayment(Request $request, EmployeeLoanRepayment $repayment, EmployeeLoanService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->ok(
            $service->reverseRepayment($repayment, $data['reason'], $request->user()->id),
            'Manual repayment reversed and GL entry mirrored.'
        );
    }

    public function reverseLoan(Request $request, EmployeeLoan $loan, EmployeeLoanService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->ok($service->reverse($loan, $data['reason'], $request->user()->id), 'Employee loan/advance reversed.');
    }

    public function runs(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 15)));

        return $this->ok(PayrollRun::currentFinancialYear()->with('items.employee:id,employee_code,name')->latest('posting_date')->paginate($perPage));
    }

    public function postRun(Request $request, PayrollService $service, ChartOfAccountsService $coa)
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'period_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'posting_date' => ['required', 'date', FinancialYearRule::date()],
            'items' => ['required', 'array', 'min:1'],
            'items.*.employee_id' => ['required', 'distinct', TenantRule::exists('employees')->where('is_active', true)],
            'items.*.gross_salary' => ['nullable', 'numeric', 'gt:0'],
            'items.*.loan_deduction' => ['nullable', 'numeric', 'min:0'],
            'items.*.deduct_loan' => ['boolean'],
        ]);

        return $this->ok($service->postRun($data, $request->user()->id), 'Payroll run posted to GL.', 201);
    }

    public function payRun(Request $request, PayrollRun $payrollRun, PayrollService $service)
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'payment_date' => ['required', 'date', FinancialYearRule::date()],
        ]);

        return $this->ok($service->payRun($payrollRun, $data['payment_method'], $data['payment_date'], $request->user()->id), 'Payroll disbursed and posted to GL.');
    }

    public function reverseRun(Request $request, PayrollRun $payrollRun, PayrollService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->ok($service->reverseRun($payrollRun, $data['reason'], $request->user()->id), 'Payroll run reversed.');
    }

    private function ok($data, string $message = 'Payroll records retrieved.', int $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
