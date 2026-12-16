<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService};
use App\Http\Controllers\Controller;
use App\Models\{Employee, EmployeeLoan, HrDepartment, HrPayrollAdjustment, PayrollItem, PayrollRun};
use App\Services\Pdf\PayslipPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class PayrollController extends Controller
{
    public function dashboard(): JsonResponse
    {
        $runs = PayrollRun::currentFinancialYear()
            ->where('status', '!=', 'REVERSED')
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
        ]);
    }

    public function pipeline(): JsonResponse
    {
        $runs = PayrollRun::currentFinancialYear()
            ->with([
                'items.employee:id,employee_code,name,department_id,designation_id,designation,bank_name,iban,payment_mode',
                'items.employee.department:id,code,name',
                'items.employee.designationRef:id,title',
                'hrApprover:id,name',
                'financeApprover:id,name',
                'distributor:id,name',
            ])
            ->latest('period_year')
            ->latest('period_month')
            ->latest('id')
            ->get();

        $heldItems = PayrollItem::with([
            'employee:id,employee_code,name,department_id,designation_id,designation,bank_name,iban',
            'employee.department:id,code,name',
            'payrollRun:id,run_number,period_year,period_month,status,stage',
        ])
            ->where('payout_status', 'HELD')
            ->latest('id')
            ->get();

        $state = [
            'gen' => $runs->contains(fn ($r) => $r->stage === 'GENERATED'),
            'hr' => $runs->contains(fn ($r) => $r->stage === 'GENERATED'),
            'fin' => $runs->contains(fn ($r) => $r->stage === 'HR_APPROVED'),
            'dis' => $runs->contains(fn ($r) => $r->stage === 'FINANCE_APPROVED' && $r->status === 'POSTED'),
            'pending' => $heldItems->isNotEmpty(),
        ];

        return $this->ok([
            'state' => $state,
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
            'period_year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'posting_date' => ['required', 'date', FinancialYearRule::date()],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'notes' => ['nullable', 'string', 'max:500'],
            'allow_multiple' => ['sometimes', 'boolean'],
        ]);

        $run = $service->generateMonthlyRun($data, $request->user()->id);

        return $this->ok($run, "Monthly payroll {$run->run_number} generated (Stage 1: Awaiting HR Approval).", 201);
    }

    public function hrApproveRun(Request $request, PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $run = $service->hrApproveRun($payrollRun, $request->user()->id);

        return $this->ok($run, "Payroll {$run->run_number} HR-approved (Stage 2 complete → ready for Finance Approval).");
    }

    public function financeApproveRun(Request $request, PayrollRun $payrollRun, PayrollService $service, ChartOfAccountsService $coa): JsonResponse
    {
        $coa->ensureSeededForActiveCompany();
        $run = $service->financeApproveRun($payrollRun, $request->user()->id);

        return $this->ok($run, "Payroll {$run->run_number} Finance-approved and posted to General Ledger (Stage 3 complete → ready for Distribution).");
    }

    public function distributeRun(Request $request, PayrollRun $payrollRun, PayrollService $service): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'payment_date' => ['required', 'date', FinancialYearRule::date()],
        ]);

        $run = $service->distributeRun($payrollRun, $data['payment_method'], $data['payment_date'], $request->user()->id);

        return $this->ok($run, "Payroll {$run->run_number} distributed and GL payout posted.");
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

        if ($year = $request->query('period_year')) {
            $query->where('period_year', (int) $year);
        }
        if ($month = $request->query('period_month')) {
            $query->where('period_month', (int) $month);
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

    public function storeAdjustment(Request $request): JsonResponse
    {
        $data = $request->validate([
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

        $adj = HrPayrollAdjustment::create([
            'employee_id' => $data['employee_id'],
            'period_year' => $data['period_year'],
            'period_month' => $data['period_month'],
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
        $perPage = max(1, min(100, $request->integer('per_page', 15)));

        return $this->ok(
            EmployeeLoan::currentFinancialYear()
                ->with(['employee:id,employee_code,name,department_id', 'employee.department:id,code,name'])
                ->latest('disbursed_date')
                ->paginate($perPage)
        );
    }

    public function disburseLoan(Request $request, EmployeeLoanService $service, ChartOfAccountsService $coa)
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'employee_id' => ['required', TenantRule::exists('employees')->where('is_active', true)],
            'disbursed_date' => ['required', 'date', FinancialYearRule::date()],
            'principal' => ['required', 'numeric', 'gt:0'],
            'installment' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'notes' => ['nullable', 'string'],
        ]);

        return $this->ok($service->disburse($data, $request->user()->id), 'Employee loan disbursed and posted to GL.', 201);
    }

    public function reverseLoan(Request $request, EmployeeLoan $loan, EmployeeLoanService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->ok($service->reverse($loan, $data['reason'], $request->user()->id), 'Employee loan reversed.');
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
