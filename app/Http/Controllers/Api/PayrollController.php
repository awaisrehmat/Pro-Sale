<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Services\{EmployeeLoanService, PayrollService};
use App\Http\Controllers\Controller;
use App\Models\{Employee, EmployeeLoan, PayrollRun};
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\Request;

class PayrollController extends Controller
{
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

        return $this->ok(EmployeeLoan::currentFinancialYear()->with('employee:id,employee_code,name')->latest('disbursed_date')->paginate($perPage));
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
