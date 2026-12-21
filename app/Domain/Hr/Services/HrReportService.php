<?php

namespace App\Domain\Hr\Services;

use App\Models\{
    Company,
    Employee,
    EmployeeLoan,
    HrAttendanceRecord,
    HrDepartment,
    HrEmployeeWarning,
    HrFinalSettlement,
    HrLeaveBalance,
    HrLeaveRequest,
    HrPerformanceEvaluation,
    PayrollItem,
    PayrollRun,
};
use App\Tenancy\CompanyContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class HrReportService
{
    public const CATALOG = [
        // Workforce & Organization
        [
            'key' => 'employee-directory',
            'category' => 'Workforce',
            'title' => 'Employee Master Directory',
            'subtitle' => 'Complete staff roster with department, designation, location, contact, banking mode, and base salary',
            'filters' => ['department_id', 'designation_id', 'location_id', 'status', 'employment_type', 'search'],
        ],
        [
            'key' => 'new-hires',
            'category' => 'Workforce',
            'title' => 'New Hires & Onboarding',
            'subtitle' => 'Employees onboarded within the selected date window with probation tracking and salary cost',
            'filters' => ['date_from', 'date_to', 'department_id', 'designation_id', 'location_id'],
        ],
        [
            'key' => 'attrition',
            'category' => 'Workforce',
            'title' => 'Attrition & Turnover Report',
            'subtitle' => 'Resignations, terminations, tenure served, attrition rate, and linked final settlement status',
            'filters' => ['date_from', 'date_to', 'department_id', 'designation_id'],
        ],
        [
            'key' => 'department-hods',
            'category' => 'Workforce',
            'title' => 'Departments & HODs Directory',
            'subtitle' => 'Organizational units, cost centers, assigned Heads of Department, headcount, and monthly base cost',
            'filters' => ['search'],
        ],

        // Attendance & Discipline
        [
            'key' => 'daily-attendance',
            'category' => 'Attendance',
            'title' => 'Daily Attendance Sheet',
            'subtitle' => 'Detailed daily check-in/out logs, shift status, late minutes, worked hours, and approved overtime',
            'filters' => ['date_from', 'date_to', 'department_id', 'designation_id', 'employee_id', 'status'],
        ],
        [
            'key' => 'monthly-attendance',
            'category' => 'Attendance',
            'title' => 'Monthly Attendance Payroll Sheet',
            'subtitle' => 'Per-employee monthly rollup of Present, Late, Half-Day, Absent, Leave, Holiday, Weekly Off & OT hours',
            'filters' => ['year', 'month', 'department_id', 'designation_id', 'employee_id'],
        ],
        [
            'key' => 'absent-employees',
            'category' => 'Attendance',
            'title' => 'Absenteeism & Late Exception Sheet',
            'subtitle' => 'Focused audit log of Absent (A), Late (L), and Half-Day (HD) exceptions across the selected period',
            'filters' => ['date_from', 'date_to', 'department_id', 'designation_id', 'employee_id'],
        ],
        [
            'key' => 'warnings-and-appraisals',
            'category' => 'Attendance',
            'title' => 'Discipline & Appraisal Scorecard',
            'subtitle' => 'Per-employee governance summary combining active warnings, escalation stage, and latest KPI appraisal grade',
            'filters' => ['department_id', 'designation_id', 'employee_id'],
        ],

        // Leave Management
        [
            'key' => 'leave-balances',
            'category' => 'Leaves',
            'title' => 'Annual Leave Balances Matrix',
            'subtitle' => 'Allocated, carry-forward, used, and remaining leave quotas per employee and leave type',
            'filters' => ['year', 'department_id', 'designation_id', 'employee_id', 'leave_type_id'],
        ],
        [
            'key' => 'leave-history',
            'category' => 'Leaves',
            'title' => 'Leave Applications Ledger',
            'subtitle' => 'Chronological history of submitted, HOD-approved, HR-approved, and rejected leave applications',
            'filters' => ['date_from', 'date_to', 'department_id', 'designation_id', 'employee_id', 'leave_type_id', 'status'],
        ],

        // Payroll & Disbursement
        [
            'key' => 'company-salary-sheet',
            'category' => 'Payroll',
            'title' => 'Company Monthly Salary Sheet',
            'subtitle' => 'Itemized gross earnings, statutory tax/EOBI/PF, attendance & loan deductions, and net payable per employee',
            'filters' => ['payroll_run_id', 'year', 'month', 'department_id', 'designation_id', 'employee_id'],
        ],
        [
            'key' => 'bank-transfer-advice',
            'category' => 'Payroll',
            'title' => 'Bank Transfer Advice Sheet',
            'subtitle' => 'Bank payout schedule with account title, account number, IBAN, and exact net salary for bank-mode staff',
            'filters' => ['payroll_run_id', 'year', 'month', 'department_id'],
        ],
        [
            'key' => 'cash-distribution-sheet',
            'category' => 'Payroll',
            'title' => 'Cash Salary Distribution Sheet',
            'subtitle' => 'Printable cash envelope sign-off register for cash-mode employees with CNIC and signature column',
            'filters' => ['payroll_run_id', 'year', 'month', 'department_id'],
        ],
        [
            'key' => 'loan-recovery-ledger',
            'category' => 'Payroll',
            'title' => 'Loans & Salary Advances Ledger',
            'subtitle' => 'Complete portfolio of employee loans and salary advances, repayment modes, recovered totals, and balances',
            'filters' => ['department_id', 'designation_id', 'employee_id', 'status'],
        ],
    ];

    public function catalog(): array
    {
        return self::CATALOG;
    }

    public function generate(string $reportKey, array $filters = []): array
    {
        $def = collect(self::CATALOG)->firstWhere('key', $reportKey);
        if (! $def) {
            throw ValidationException::withMessages(['report' => "Unknown HR report type '{$reportKey}'."]);
        }

        $result = match ($reportKey) {
            'employee-directory' => $this->employeeDirectory($filters),
            'new-hires' => $this->newHires($filters),
            'attrition' => $this->attrition($filters),
            'department-hods' => $this->departmentHods($filters),
            'daily-attendance' => $this->dailyAttendance($filters),
            'monthly-attendance' => $this->monthlyAttendance($filters),
            'absent-employees' => $this->absentEmployees($filters),
            'warnings-and-appraisals' => $this->warningsAndAppraisals($filters),
            'leave-balances' => $this->leaveBalances($filters),
            'leave-history' => $this->leaveHistory($filters),
            'company-salary-sheet' => $this->companySalarySheet($filters),
            'bank-transfer-advice' => $this->bankTransferAdvice($filters),
            'cash-distribution-sheet' => $this->cashDistributionSheet($filters),
            'loan-recovery-ledger' => $this->loanRecoveryLedger($filters),
        };

        return [
            'report' => [
                'key' => $def['key'],
                'category' => $def['category'],
                'title' => $def['title'],
                'subtitle' => $def['subtitle'],
                'generated_at' => now()->toIso8601String(),
            ],
            'summary' => $result['summary'],
            'columns' => $result['columns'],
            'rows' => $result['rows'],
        ];
    }

    /**
     * Formula-safe CSV export (neutralizes Excel CSV formula injection on =, +, -, @, tab, CR).
     */
    public function toCsv(array $reportPayload): string
    {
        $columns = $reportPayload['columns'] ?? [];
        $rows = $reportPayload['rows'] ?? [];

        $lines = [];
        $lines[] = implode(',', array_map(fn ($c) => $this->csvCell($c['label'] ?? $c['key']), $columns));

        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $col) {
                $val = $row[$col['key']] ?? '';
                if (($col['type'] ?? 'text') === 'money' && is_numeric($val)) {
                    $val = number_format((float) $val, 2, '.', '');
                }
                $cells[] = $this->csvCell($val);
            }
            $lines[] = implode(',', $cells);
        }

        // UTF-8 BOM for clean Excel display
        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }

    /**
     * Multi-Company Consolidated HR & Payroll Rollup for Group Admins.
     */
    public function consolidatedGroupRollup(int $groupId, ?int $year = null, ?int $month = null): array
    {
        $year = $year ?: (int) now()->format('Y');
        $month = $month ?: (int) now()->format('n');
        $context = app(CompanyContext::class);
        $original = $context->company();

        $companies = Company::where('group_id', $groupId)->where('is_active', true)->orderBy('name')->get();
        $rows = [];
        $totals = [
            'companies' => 0,
            'active_staff' => 0,
            'exited_staff' => 0,
            'monthly_base_pkr' => 0.0,
            'active_loans_pkr' => 0.0,
            'period_net_payroll_pkr' => 0.0,
        ];

        try {
            foreach ($companies as $company) {
                $context->set($company);
                $activeCount = Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->count();
                $exitedCount = Employee::whereIn('status', ['RESIGNED', 'TERMINATED'])->count();
                $baseMinor = (int) Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->sum('base_salary_minor');
                $loansMinor = (int) EmployeeLoan::where('status', 'ACTIVE')->sum('remaining_minor');
                $runNetMinor = (int) PayrollRun::where('period_year', $year)
                    ->where('period_month', $month)
                    ->where('status', '!=', 'REVERSED')
                    ->sum('total_net_payable_minor');

                $basePkr = $this->pkr($baseMinor);
                $loansPkr = $this->pkr($loansMinor);
                $runNetPkr = $this->pkr($runNetMinor);

                $rows[] = [
                    'company_code' => $company->code,
                    'company_name' => $company->name,
                    'active_staff' => $activeCount,
                    'exited_staff' => $exitedCount,
                    'monthly_base_pkr' => $basePkr,
                    'active_loans_pkr' => $loansPkr,
                    'period_net_payroll_pkr' => $runNetPkr,
                ];

                $totals['companies']++;
                $totals['active_staff'] += $activeCount;
                $totals['exited_staff'] += $exitedCount;
                $totals['monthly_base_pkr'] = round($totals['monthly_base_pkr'] + $basePkr, 2);
                $totals['active_loans_pkr'] = round($totals['active_loans_pkr'] + $loansPkr, 2);
                $totals['period_net_payroll_pkr'] = round($totals['period_net_payroll_pkr'] + $runNetPkr, 2);
            }
        } finally {
            if ($original) {
                $context->set($original);
            } else {
                $context->clear();
            }
        }

        return [
            'period' => sprintf('%04d-%02d', $year, $month),
            'summary' => [
                ['key' => 'companies', 'label' => 'Group Companies', 'value' => $totals['companies'], 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'active_staff', 'label' => 'Consolidated Active Staff', 'value' => $totals['active_staff'], 'format' => 'number', 'tone' => 'success'],
                ['key' => 'monthly_base_pkr', 'label' => 'Monthly Base Payroll', 'value' => $totals['monthly_base_pkr'], 'format' => 'money', 'tone' => 'indigo'],
                ['key' => 'active_loans_pkr', 'label' => 'Active Loan Exposure', 'value' => $totals['active_loans_pkr'], 'format' => 'money', 'tone' => 'warning'],
            ],
            'columns' => [
                ['key' => 'company_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'company_name', 'label' => 'Company', 'type' => 'text'],
                ['key' => 'active_staff', 'label' => 'Active Staff', 'type' => 'number'],
                ['key' => 'exited_staff', 'label' => 'Exited Staff', 'type' => 'number'],
                ['key' => 'monthly_base_pkr', 'label' => 'Monthly Base (PKR)', 'type' => 'money'],
                ['key' => 'active_loans_pkr', 'label' => 'Active Loans (PKR)', 'type' => 'money'],
                ['key' => 'period_net_payroll_pkr', 'label' => sprintf('Payroll %04d-%02d (PKR)', $year, $month), 'type' => 'money'],
            ],
            'rows' => $rows,
        ];
    }

    // =========================================================================
    // 1. Workforce & Organization Reports
    // =========================================================================
    private function employeeDirectory(array $f): array
    {
        $q = Employee::with(['department:id,name', 'designationRef:id,title', 'location:id,name', 'shift:id,name'])
            ->orderBy('employee_code');

        $this->applyEmployeeFilters($q, $f);
        $list = $q->get();

        $totalBase = $list->sum('base_salary_minor');
        $activeCnt = $list->whereIn('status', ['ACTIVE', 'PROBATION'])->count();
        $bankCnt = $list->where('payment_mode', 'BANK')->count();

        return [
            'summary' => [
                ['key' => 'total', 'label' => 'Matching Employees', 'value' => $list->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'active', 'label' => 'Active / Probation', 'value' => $activeCnt, 'format' => 'number', 'tone' => 'success'],
                ['key' => 'bank_mode', 'label' => 'Bank-Mode Staff', 'value' => $bankCnt, 'format' => 'number', 'tone' => 'info'],
                ['key' => 'monthly_base', 'label' => 'Monthly Base Cost', 'value' => $this->pkr($totalBase), 'format' => 'money', 'tone' => 'indigo'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee Name', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                ['key' => 'location', 'label' => 'Location', 'type' => 'text'],
                ['key' => 'employment_type', 'label' => 'Type', 'type' => 'text'],
                ['key' => 'joining_date', 'label' => 'Joined', 'type' => 'date'],
                ['key' => 'cnic', 'label' => 'CNIC', 'type' => 'text'],
                ['key' => 'phone', 'label' => 'Phone', 'type' => 'text'],
                ['key' => 'payment_mode', 'label' => 'Pay Mode', 'type' => 'text'],
                ['key' => 'base_salary', 'label' => 'Base Salary', 'type' => 'money'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $list->map(fn (Employee $e) => [
                'employee_code' => $e->employee_code,
                'name' => $e->name,
                'department' => $e->department?->name ?? 'Unassigned',
                'designation' => $e->designationRef?->title ?? $e->designation ?? '—',
                'location' => $e->location?->name ?? '—',
                'employment_type' => $e->employment_type,
                'joining_date' => $e->joining_date?->toDateString() ?? '—',
                'cnic' => $e->cnic ?? '—',
                'phone' => $e->phone ?? '—',
                'payment_mode' => $e->payment_mode ?? 'BANK',
                'base_salary' => $this->pkr($e->base_salary_minor),
                'status' => $e->status,
            ])->values()->all(),
        ];
    }

    private function newHires(array $f): array
    {
        $from = ! empty($f['date_from']) ? Carbon::parse($f['date_from'])->toDateString() : now()->startOfYear()->toDateString();
        $to = ! empty($f['date_to']) ? Carbon::parse($f['date_to'])->toDateString() : now()->toDateString();

        $q = Employee::with(['department:id,name', 'designationRef:id,title', 'location:id,name'])
            ->whereNotNull('joining_date')
            ->whereBetween('joining_date', [$from, $to])
            ->orderByDesc('joining_date');

        $this->applyEmployeeFilters($q, $f, false);
        $list = $q->get();

        $probationCnt = $list->where('status', 'PROBATION')->count();
        $avgBase = $list->count() > 0 ? (int) round($list->avg('base_salary_minor')) : 0;

        return [
            'summary' => [
                ['key' => 'hires', 'label' => 'New Hires in Period', 'value' => $list->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'probation', 'label' => 'Currently on Probation', 'value' => $probationCnt, 'format' => 'number', 'tone' => 'info'],
                ['key' => 'avg_salary', 'label' => 'Avg Starting Salary', 'value' => $this->pkr($avgBase), 'format' => 'money', 'tone' => 'success'],
                ['key' => 'total_cost', 'label' => 'Added Monthly Payroll', 'value' => $this->pkr((int) $list->sum('base_salary_minor')), 'format' => 'money', 'tone' => 'indigo'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee Name', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                ['key' => 'location', 'label' => 'Location', 'type' => 'text'],
                ['key' => 'joining_date', 'label' => 'Joining Date', 'type' => 'date'],
                ['key' => 'probation_end_date', 'label' => 'Probation End', 'type' => 'date'],
                ['key' => 'employment_type', 'label' => 'Type', 'type' => 'text'],
                ['key' => 'base_salary', 'label' => 'Base Salary', 'type' => 'money'],
                ['key' => 'profile_health', 'label' => 'Profile %', 'type' => 'percent'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $list->map(fn (Employee $e) => [
                'employee_code' => $e->employee_code,
                'name' => $e->name,
                'department' => $e->department?->name ?? 'Unassigned',
                'designation' => $e->designationRef?->title ?? $e->designation ?? '—',
                'location' => $e->location?->name ?? '—',
                'joining_date' => $e->joining_date?->toDateString() ?? '—',
                'probation_end_date' => $e->probation_end_date?->toDateString() ?? '—',
                'employment_type' => $e->employment_type,
                'base_salary' => $this->pkr($e->base_salary_minor),
                'profile_health' => $e->profile_completion,
                'status' => $e->status,
            ])->values()->all(),
        ];
    }

    private function attrition(array $f): array
    {
        $from = ! empty($f['date_from']) ? Carbon::parse($f['date_from'])->toDateString() : now()->startOfYear()->toDateString();
        $to = ! empty($f['date_to']) ? Carbon::parse($f['date_to'])->toDateString() : now()->toDateString();

        $q = Employee::with(['department:id,name', 'designationRef:id,title', 'finalSettlements'])
            ->whereIn('status', ['RESIGNED', 'TERMINATED'])
            ->orderByDesc('exit_date');

        if (! empty($f['date_from']) || ! empty($f['date_to'])) {
            $q->where(function ($sub) use ($from, $to) {
                $sub->whereBetween('exit_date', [$from, $to])->orWhereNull('exit_date');
            });
        }
        $this->applyEmployeeFilters($q, $f, false);
        $exited = $q->get();

        $totalHeadcount = max(1, Employee::count());
        $attritionRate = round(($exited->count() / $totalHeadcount) * 100, 1);
        $resignedCnt = $exited->where('status', 'RESIGNED')->count();
        $terminatedCnt = $exited->where('status', 'TERMINATED')->count();

        return [
            'summary' => [
                ['key' => 'exits', 'label' => 'Total Exits', 'value' => $exited->count(), 'format' => 'number', 'tone' => 'danger'],
                ['key' => 'resigned', 'label' => 'Voluntary Resignations', 'value' => $resignedCnt, 'format' => 'number', 'tone' => 'warning'],
                ['key' => 'terminated', 'label' => 'Terminations', 'value' => $terminatedCnt, 'format' => 'number', 'tone' => 'danger'],
                ['key' => 'rate', 'label' => 'Attrition Rate', 'value' => $attritionRate, 'format' => 'percent', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee Name', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                ['key' => 'joining_date', 'label' => 'Joined', 'type' => 'date'],
                ['key' => 'exit_date', 'label' => 'Exit Date', 'type' => 'date'],
                ['key' => 'tenure', 'label' => 'Tenure Served', 'type' => 'text'],
                ['key' => 'status', 'label' => 'Separation Type', 'type' => 'status'],
                ['key' => 'settlement_number', 'label' => 'Settlement #', 'type' => 'text'],
                ['key' => 'settlement_net', 'label' => 'Final Settlement', 'type' => 'money'],
            ],
            'rows' => $exited->map(function (Employee $e) {
                /** @var HrFinalSettlement|null $fs */
                $fs = $e->finalSettlements->first();

                return [
                    'employee_code' => $e->employee_code,
                    'name' => $e->name,
                    'department' => $e->department?->name ?? 'Unassigned',
                    'designation' => $e->designationRef?->title ?? $e->designation ?? '—',
                    'joining_date' => $e->joining_date?->toDateString() ?? '—',
                    'exit_date' => $e->exit_date?->toDateString() ?? '—',
                    'tenure' => $e->tenure_label,
                    'status' => $e->status,
                    'settlement_number' => $fs?->settlement_number ?? 'Not Initiated',
                    'settlement_net' => $this->pkr($fs?->net_payable_minor ?? 0),
                ];
            })->values()->all(),
        ];
    }

    private function departmentHods(array $f): array
    {
        $q = HrDepartment::with(['hod:id,employee_code,name,phone,email', 'employees' => fn ($eq) => $eq->whereIn('status', ['ACTIVE', 'PROBATION'])])
            ->orderBy('name');

        if (! empty($f['search'])) {
            $term = '%'.trim((string) $f['search']).'%';
            $q->where(fn ($sub) => $sub->where('name', 'like', $term)->orWhere('code', 'like', $term));
        }

        $depts = $q->get();
        $assignedHods = $depts->filter(fn ($d) => ! empty($d->hod_employee_id))->count();
        $totalActive = $depts->sum(fn ($d) => $d->employees->count());
        $totalCost = $depts->sum(fn ($d) => (int) $d->employees->sum('base_salary_minor'));

        return [
            'summary' => [
                ['key' => 'depts', 'label' => 'Departments', 'value' => $depts->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'hods', 'label' => 'HODs Assigned', 'value' => $assignedHods, 'format' => 'number', 'tone' => 'success'],
                ['key' => 'headcount', 'label' => 'Active Headcount', 'value' => $totalActive, 'format' => 'number', 'tone' => 'info'],
                ['key' => 'base_cost', 'label' => 'Department Base Cost', 'value' => $this->pkr($totalCost), 'format' => 'money', 'tone' => 'indigo'],
            ],
            'columns' => [
                ['key' => 'code', 'label' => 'Dept Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'cost_center', 'label' => 'Cost Center', 'type' => 'text'],
                ['key' => 'hod_name', 'label' => 'Head of Department (HOD)', 'type' => 'text'],
                ['key' => 'hod_contact', 'label' => 'HOD Phone / Email', 'type' => 'text'],
                ['key' => 'active_headcount', 'label' => 'Active Staff', 'type' => 'number'],
                ['key' => 'monthly_base_cost', 'label' => 'Monthly Base Cost', 'type' => 'money'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $depts->map(fn (HrDepartment $d) => [
                'code' => $d->code,
                'name' => $d->name,
                'cost_center' => $d->cost_center ?? '—',
                'hod_name' => $d->hod ? "{$d->hod->name} ({$d->hod->employee_code})" : 'Unassigned',
                'hod_contact' => $d->hod ? trim(($d->hod->phone ?: '').' '.($d->hod->email ? "· {$d->hod->email}" : '')) : '—',
                'active_headcount' => $d->employees->count(),
                'monthly_base_cost' => $this->pkr((int) $d->employees->sum('base_salary_minor')),
                'status' => $d->is_active ? 'ACTIVE' : 'INACTIVE',
            ])->values()->all(),
        ];
    }

    // =========================================================================
    // 2. Attendance & Governance Reports
    // =========================================================================
    private function dailyAttendance(array $f): array
    {
        $from = ! empty($f['date_from']) ? Carbon::parse($f['date_from'])->toDateString() : now()->startOfMonth()->toDateString();
        $to = ! empty($f['date_to']) ? Carbon::parse($f['date_to'])->toDateString() : now()->toDateString();

        $q = HrAttendanceRecord::with(['employee.department:id,name', 'employee.designationRef:id,title', 'shift:id,name'])
            ->whereBetween('attendance_date', [$from, $to])
            ->orderByDesc('attendance_date')
            ->orderBy('employee_id');

        $this->applyAttendanceFilters($q, $f);
        $records = $q->limit(1000)->get();

        $present = $records->whereIn('status', ['P', 'E'])->count();
        $late = $records->where('status', 'L')->count();
        $absent = $records->where('status', 'A')->count();
        $otHours = round($records->sum('approved_overtime_minutes') / 60, 1);

        return [
            'summary' => [
                ['key' => 'records', 'label' => 'Attendance Logs', 'value' => $records->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'present', 'label' => 'Present / Exempt', 'value' => $present, 'format' => 'number', 'tone' => 'success'],
                ['key' => 'late_absent', 'label' => 'Late / Absent', 'value' => $late + $absent, 'format' => 'number', 'tone' => 'danger'],
                ['key' => 'ot_hours', 'label' => 'Approved OT (hrs)', 'value' => $otHours, 'format' => 'number', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'shift', 'label' => 'Shift', 'type' => 'text'],
                ['key' => 'check_in', 'label' => 'Check In', 'type' => 'text'],
                ['key' => 'check_out', 'label' => 'Check Out', 'type' => 'text'],
                ['key' => 'late_minutes', 'label' => 'Late (m)', 'type' => 'number'],
                ['key' => 'worked_minutes', 'label' => 'Worked (m)', 'type' => 'number'],
                ['key' => 'approved_ot', 'label' => 'Approved OT (m)', 'type' => 'number'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $records->map(fn (HrAttendanceRecord $r) => [
                'date' => $r->attendance_date?->toDateString() ?? '—',
                'employee_code' => $r->employee?->employee_code ?? '—',
                'employee_name' => $r->employee?->name ?? '—',
                'department' => $r->employee?->department?->name ?? '—',
                'shift' => $r->shift?->name ?? 'Default',
                'check_in' => $r->check_in ? Carbon::parse($r->check_in)->format('H:i') : '—',
                'check_out' => $r->check_out ? Carbon::parse($r->check_out)->format('H:i') : '—',
                'late_minutes' => (int) ($r->late_minutes ?? 0),
                'worked_minutes' => (int) ($r->worked_minutes ?? 0),
                'approved_ot' => (int) ($r->approved_overtime_minutes ?? 0),
                'status' => $r->status,
            ])->values()->all(),
        ];
    }

    private function monthlyAttendance(array $f): array
    {
        $year = ! empty($f['year']) ? (int) $f['year'] : (int) now()->format('Y');
        $month = ! empty($f['month']) ? (int) $f['month'] : (int) now()->format('n');
        $start = Carbon::create($year, $month, 1)->startOfMonth()->toDateString();
        $end = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        $empQ = Employee::with(['department:id,name', 'designationRef:id,title'])
            ->whereIn('status', ['ACTIVE', 'PROBATION'])
            ->orderBy('employee_code');
        $this->applyEmployeeFilters($empQ, $f, false);
        if (! empty($f['employee_id'])) {
            $empQ->where('id', (int) $f['employee_id']);
        }
        $employees = $empQ->get();

        $recordsByEmp = HrAttendanceRecord::whereBetween('attendance_date', [$start, $end])
            ->whereIn('employee_id', $employees->pluck('id'))
            ->get()
            ->groupBy('employee_id');

        $rows = [];
        $totalAbs = 0;
        $totalLates = 0;
        $totalOtMins = 0;

        foreach ($employees as $emp) {
            /** @var Collection $recs */
            $recs = $recordsByEmp->get($emp->id, collect());
            $p = $recs->where('status', 'P')->count();
            $l = $recs->where('status', 'L')->count();
            $hd = $recs->where('status', 'HD')->count();
            $a = $recs->where('status', 'A')->count();
            $le = $recs->where('status', 'LE')->count();
            $hwo = $recs->whereIn('status', ['H', 'WO', 'E'])->count();
            $lateMin = (int) $recs->sum('late_minutes');
            $otMin = (int) $recs->sum('approved_overtime_minutes');
            $workDays = $p + $l + $hd + $a;
            $rate = $workDays > 0 ? round((($p + $l + ($hd * 0.5)) / $workDays) * 100, 1) : 0.0;

            $totalAbs += $a;
            $totalLates += $l;
            $totalOtMins += $otMin;

            $rows[] = [
                'employee_code' => $emp->employee_code,
                'name' => $emp->name,
                'department' => $emp->department?->name ?? '—',
                'present' => $p,
                'late' => $l,
                'half_day' => $hd,
                'absent' => $a,
                'on_leave' => $le,
                'holiday_wo' => $hwo,
                'late_minutes' => $lateMin,
                'approved_ot_hrs' => round($otMin / 60, 2),
                'attendance_rate' => $rate,
            ];
        }

        $avgRate = count($rows) > 0 ? round(collect($rows)->avg('attendance_rate'), 1) : 0.0;

        return [
            'summary' => [
                ['key' => 'staff', 'label' => 'Tracked Staff', 'value' => count($rows), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'avg_rate', 'label' => 'Avg Attendance Rate', 'value' => $avgRate, 'format' => 'percent', 'tone' => 'success'],
                ['key' => 'absents', 'label' => 'Total Absent Days', 'value' => $totalAbs, 'format' => 'number', 'tone' => 'danger'],
                ['key' => 'ot_hrs', 'label' => 'Total Approved OT (hrs)', 'value' => round($totalOtMins / 60, 1), 'format' => 'number', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'present', 'label' => 'Present', 'type' => 'number'],
                ['key' => 'late', 'label' => 'Late', 'type' => 'number'],
                ['key' => 'half_day', 'label' => 'Half Day', 'type' => 'number'],
                ['key' => 'absent', 'label' => 'Absent', 'type' => 'number'],
                ['key' => 'on_leave', 'label' => 'Leave', 'type' => 'number'],
                ['key' => 'holiday_wo', 'label' => 'Hol / WO', 'type' => 'number'],
                ['key' => 'late_minutes', 'label' => 'Late (m)', 'type' => 'number'],
                ['key' => 'approved_ot_hrs', 'label' => 'OT (hrs)', 'type' => 'number'],
                ['key' => 'attendance_rate', 'label' => 'Rate %', 'type' => 'percent'],
            ],
            'rows' => $rows,
        ];
    }

    private function absentEmployees(array $f): array
    {
        $from = ! empty($f['date_from']) ? Carbon::parse($f['date_from'])->toDateString() : now()->startOfMonth()->toDateString();
        $to = ! empty($f['date_to']) ? Carbon::parse($f['date_to'])->toDateString() : now()->toDateString();

        $q = HrAttendanceRecord::with(['employee.department:id,name', 'employee.designationRef:id,title'])
            ->whereBetween('attendance_date', [$from, $to])
            ->whereIn('status', ['A', 'L', 'HD'])
            ->orderByDesc('attendance_date');

        $this->applyAttendanceFilters($q, $f, false);
        $list = $q->limit(1000)->get();

        return [
            'summary' => [
                ['key' => 'total', 'label' => 'Total Exceptions', 'value' => $list->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'absents', 'label' => 'Absent (A)', 'value' => $list->where('status', 'A')->count(), 'format' => 'number', 'tone' => 'danger'],
                ['key' => 'lates', 'label' => 'Late Arrivals (L)', 'value' => $list->where('status', 'L')->count(), 'format' => 'number', 'tone' => 'warning'],
                ['key' => 'half_days', 'label' => 'Half-Days (HD)', 'value' => $list->where('status', 'HD')->count(), 'format' => 'number', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                ['key' => 'check_in', 'label' => 'Check In', 'type' => 'text'],
                ['key' => 'late_minutes', 'label' => 'Late (m)', 'type' => 'number'],
                ['key' => 'status', 'label' => 'Exception', 'type' => 'status'],
                ['key' => 'remarks', 'label' => 'Remarks', 'type' => 'text'],
            ],
            'rows' => $list->map(fn (HrAttendanceRecord $r) => [
                'date' => $r->attendance_date?->toDateString() ?? '—',
                'employee_code' => $r->employee?->employee_code ?? '—',
                'employee_name' => $r->employee?->name ?? '—',
                'department' => $r->employee?->department?->name ?? '—',
                'designation' => $r->employee?->designationRef?->title ?? $r->employee?->designation ?? '—',
                'check_in' => $r->check_in ? Carbon::parse($r->check_in)->format('H:i') : '—',
                'late_minutes' => (int) ($r->late_minutes ?? 0),
                'status' => $r->status,
                'remarks' => $r->remarks ?? '—',
            ])->values()->all(),
        ];
    }

    private function warningsAndAppraisals(array $f): array
    {
        $empQ = Employee::with(['department:id,name', 'designationRef:id,title'])
            ->orderBy('employee_code');
        $this->applyEmployeeFilters($empQ, $f, false);
        if (! empty($f['employee_id'])) {
            $empQ->where('id', (int) $f['employee_id']);
        }
        $employees = $empQ->get();
        $ids = $employees->pluck('id');

        $warnings = HrEmployeeWarning::whereIn('employee_id', $ids)->where('status', '!=', 'REVOKED')->orderByDesc('issue_date')->get()->groupBy('employee_id');
        $evals = HrPerformanceEvaluation::whereIn('employee_id', $ids)->orderByDesc('evaluation_date')->get()->groupBy('employee_id');

        $rows = $employees->map(function (Employee $e) use ($warnings, $evals) {
            $wList = $warnings->get($e->id, collect());
            /** @var HrEmployeeWarning|null $latestW */
            $latestW = $wList->first();
            /** @var HrPerformanceEvaluation|null $latestE */
            $latestE = $evals->get($e->id, collect())->first();

            return [
                'employee_code' => $e->employee_code,
                'name' => $e->name,
                'department' => $e->department?->name ?? '—',
                'designation' => $e->designationRef?->title ?? $e->designation ?? '—',
                'active_warnings' => $wList->count(),
                'latest_warning_stage' => $latestW?->warning_level ?? 'CLEAN',
                'latest_appraisal_cycle' => $latestE?->cycle_label ?? 'Not Evaluated',
                'appraisal_score' => $latestE ? round((float) $latestE->overall_score_percent, 1) : 0.0,
                'appraisal_grade' => $latestE?->grade ?? 'PENDING',
                'recommended_action' => $latestE ? str_replace('_', ' ', (string) $latestE->recommended_action) : '—',
            ];
        })->values();

        $totalWarnings = $rows->sum('active_warnings');
        $evaluated = $rows->filter(fn ($r) => $r['appraisal_grade'] !== 'PENDING');
        $avgScore = $evaluated->count() > 0 ? round($evaluated->avg('appraisal_score'), 1) : 0.0;
        $topPerformers = $evaluated->whereIn('appraisal_grade', ['OUTSTANDING', 'EXCEEDS_EXPECTATIONS'])->count();

        return [
            'summary' => [
                ['key' => 'staff', 'label' => 'Employees Audited', 'value' => $rows->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'warnings', 'label' => 'Active Warnings', 'value' => $totalWarnings, 'format' => 'number', 'tone' => 'danger'],
                ['key' => 'avg_score', 'label' => 'Avg KPI Score', 'value' => $avgScore, 'format' => 'percent', 'tone' => 'indigo'],
                ['key' => 'top', 'label' => 'Top Performers (A+/A)', 'value' => $topPerformers, 'format' => 'number', 'tone' => 'success'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                ['key' => 'active_warnings', 'label' => 'Active Warnings', 'type' => 'number'],
                ['key' => 'latest_warning_stage', 'label' => 'Disciplinary Status', 'type' => 'status'],
                ['key' => 'latest_appraisal_cycle', 'label' => 'Latest Review Cycle', 'type' => 'text'],
                ['key' => 'appraisal_score', 'label' => 'Score %', 'type' => 'percent'],
                ['key' => 'appraisal_grade', 'label' => 'Grade', 'type' => 'status'],
                ['key' => 'recommended_action', 'label' => 'Recommendation', 'type' => 'text'],
            ],
            'rows' => $rows->all(),
        ];
    }

    // =========================================================================
    // 3. Leave Management Reports
    // =========================================================================
    private function leaveBalances(array $f): array
    {
        $year = ! empty($f['year']) ? (int) $f['year'] : (int) now()->format('Y');

        $q = HrLeaveBalance::with(['employee.department:id,name', 'leaveType:id,code,name,is_paid,encashable'])
            ->where('year', $year)
            ->orderBy('employee_id')
            ->orderBy('leave_type_id');

        if (! empty($f['department_id'])) {
            $deptId = (int) $f['department_id'];
            $q->whereHas('employee', fn ($e) => $e->where('department_id', $deptId));
        }
        if (! empty($f['designation_id'])) {
            $desigId = (int) $f['designation_id'];
            $q->whereHas('employee', fn ($e) => $e->where('designation_id', $desigId));
        }
        if (! empty($f['employee_id'])) {
            $q->where('employee_id', (int) $f['employee_id']);
        }
        if (! empty($f['leave_type_id'])) {
            $q->where('leave_type_id', (int) $f['leave_type_id']);
        }

        $list = $q->get();

        $totalAlloc = round($list->sum(fn ($b) => (float) $b->allocated_days + (float) $b->carry_forward_days), 1);
        $totalUsed = round($list->sum('used_days'), 1);
        $totalRem = round(max(0, $totalAlloc - $totalUsed), 1);

        return [
            'summary' => [
                ['key' => 'records', 'label' => 'Quota Records', 'value' => $list->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'allocated', 'label' => 'Total Entitled Days', 'value' => $totalAlloc, 'format' => 'number', 'tone' => 'info'],
                ['key' => 'used', 'label' => 'Total Used Days', 'value' => $totalUsed, 'format' => 'number', 'tone' => 'warning'],
                ['key' => 'remaining', 'label' => 'Total Remaining Days', 'value' => $totalRem, 'format' => 'number', 'tone' => 'success'],
            ],
            'columns' => [
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'leave_type', 'label' => 'Leave Type', 'type' => 'text'],
                ['key' => 'encashable', 'label' => 'Encashable', 'type' => 'text'],
                ['key' => 'allocated', 'label' => 'Allocated', 'type' => 'number'],
                ['key' => 'carry_forward', 'label' => 'Carry Fwd', 'type' => 'number'],
                ['key' => 'used', 'label' => 'Used', 'type' => 'number'],
                ['key' => 'remaining', 'label' => 'Remaining', 'type' => 'number'],
            ],
            'rows' => $list->map(function (HrLeaveBalance $b) {
                $rem = round(max(0.0, (float) $b->allocated_days + (float) $b->carry_forward_days - (float) $b->used_days), 2);

                return [
                    'employee_code' => $b->employee?->employee_code ?? '—',
                    'employee_name' => $b->employee?->name ?? '—',
                    'department' => $b->employee?->department?->name ?? '—',
                    'leave_type' => ($b->leaveType?->name ?? 'Leave').' ('.($b->leaveType?->code ?? '').')',
                    'encashable' => $b->leaveType?->encashable ? 'Yes' : 'No',
                    'allocated' => (float) $b->allocated_days,
                    'carry_forward' => (float) $b->carry_forward_days,
                    'used' => (float) $b->used_days,
                    'remaining' => $rem,
                ];
            })->values()->all(),
        ];
    }

    private function leaveHistory(array $f): array
    {
        $q = HrLeaveRequest::with(['employee.department:id,name', 'leaveType:id,code,name'])
            ->orderByDesc('from_date');

        if (! empty($f['date_from'])) {
            $q->whereDate('to_date', '>=', Carbon::parse($f['date_from'])->toDateString());
        }
        if (! empty($f['date_to'])) {
            $q->whereDate('from_date', '<=', Carbon::parse($f['date_to'])->toDateString());
        }
        if (! empty($f['department_id'])) {
            $deptId = (int) $f['department_id'];
            $q->whereHas('employee', fn ($e) => $e->where('department_id', $deptId));
        }
        if (! empty($f['designation_id'])) {
            $desigId = (int) $f['designation_id'];
            $q->whereHas('employee', fn ($e) => $e->where('designation_id', $desigId));
        }
        if (! empty($f['employee_id'])) {
            $q->where('employee_id', (int) $f['employee_id']);
        }
        if (! empty($f['leave_type_id'])) {
            $q->where('leave_type_id', (int) $f['leave_type_id']);
        }
        if (! empty($f['status'])) {
            $q->where('status', $f['status']);
        }

        $list = $q->limit(500)->get();

        return [
            'summary' => [
                ['key' => 'total', 'label' => 'Applications', 'value' => $list->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'approved', 'label' => 'Approved Requests', 'value' => $list->where('status', 'APPROVED')->count(), 'format' => 'number', 'tone' => 'success'],
                ['key' => 'pending', 'label' => 'Pending / HOD Queue', 'value' => $list->whereIn('status', ['PENDING', 'HOD_APPROVED'])->count(), 'format' => 'number', 'tone' => 'warning'],
                ['key' => 'days', 'label' => 'Total Leave Days', 'value' => round((float) $list->sum('total_days'), 1), 'format' => 'number', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'request_number', 'label' => 'Ref #', 'type' => 'text'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'leave_type', 'label' => 'Leave Type', 'type' => 'text'],
                ['key' => 'from_date', 'label' => 'From', 'type' => 'date'],
                ['key' => 'to_date', 'label' => 'To', 'type' => 'date'],
                ['key' => 'total_days', 'label' => 'Days', 'type' => 'number'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
                ['key' => 'reason', 'label' => 'Reason', 'type' => 'text'],
            ],
            'rows' => $list->map(fn (HrLeaveRequest $r) => [
                'request_number' => $r->request_number,
                'employee_code' => $r->employee?->employee_code ?? '—',
                'employee_name' => $r->employee?->name ?? '—',
                'department' => $r->employee?->department?->name ?? '—',
                'leave_type' => $r->leaveType?->name ?? '—',
                'from_date' => $r->from_date?->toDateString() ?? '—',
                'to_date' => $r->to_date?->toDateString() ?? '—',
                'total_days' => (float) $r->total_days,
                'status' => $r->status,
                'reason' => $r->reason ?? '—',
            ])->values()->all(),
        ];
    }

    // =========================================================================
    // 4. Payroll, Bank Advice, Cash Sheet & Loan Recovery Reports
    // =========================================================================
    private function companySalarySheet(array $f): array
    {
        $items = $this->queryPayrollItems($f);

        $grossMinor = (int) $items->sum('gross_salary_minor');
        $dedMinor = (int) $items->sum(fn (PayrollItem $i) => $i->attendance_deduction_minor + $i->tax_deduction_minor + $i->eobi_deduction_minor + $i->pf_employee_minor + $i->loan_deduction_minor + $i->other_deductions_minor);
        $netMinor = (int) $items->sum('net_salary_minor');

        return [
            'summary' => [
                ['key' => 'staff', 'label' => 'Payroll Lines', 'value' => $items->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'gross', 'label' => 'Total Gross Earned', 'value' => $this->pkr($grossMinor), 'format' => 'money', 'tone' => 'indigo'],
                ['key' => 'deductions', 'label' => 'Total Deductions', 'value' => $this->pkr($dedMinor), 'format' => 'money', 'tone' => 'danger'],
                ['key' => 'net', 'label' => 'Total Net Payable', 'value' => $this->pkr($netMinor), 'format' => 'money', 'tone' => 'success'],
            ],
            'columns' => [
                ['key' => 'run_number', 'label' => 'Run #', 'type' => 'text'],
                ['key' => 'period', 'label' => 'Period', 'type' => 'text'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'base_salary', 'label' => 'Base', 'type' => 'money'],
                ['key' => 'allowances', 'label' => 'Allowances', 'type' => 'money'],
                ['key' => 'overtime_bonus', 'label' => 'OT & Bonus', 'type' => 'money'],
                ['key' => 'gross_salary', 'label' => 'Gross', 'type' => 'money'],
                ['key' => 'tax_statutory', 'label' => 'Tax/EOBI/PF', 'type' => 'money'],
                ['key' => 'loan_deduction', 'label' => 'Loan Ded.', 'type' => 'money'],
                ['key' => 'net_salary', 'label' => 'Net Payable', 'type' => 'money'],
                ['key' => 'payout_status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $items->map(fn (PayrollItem $i) => [
                'run_number' => $i->payrollRun?->run_number ?? '—',
                'period' => $i->payrollRun ? sprintf('%04d-%02d', $i->payrollRun->period_year, $i->payrollRun->period_month) : '—',
                'employee_code' => $i->employee?->employee_code ?? '—',
                'employee_name' => $i->employee?->name ?? '—',
                'department' => $i->employee?->department?->name ?? '—',
                'base_salary' => $this->pkr($i->base_salary_minor),
                'allowances' => $this->pkr($i->allowances_minor + $i->fuel_welfare_minor + $i->stipend_minor),
                'overtime_bonus' => $this->pkr($i->overtime_pay_minor + $i->bonus_arrears_minor),
                'gross_salary' => $this->pkr($i->gross_salary_minor),
                'tax_statutory' => $this->pkr($i->tax_deduction_minor + $i->eobi_deduction_minor + $i->pf_employee_minor),
                'loan_deduction' => $this->pkr($i->loan_deduction_minor),
                'net_salary' => $this->pkr($i->net_salary_minor),
                'payout_status' => $i->payout_status ?: 'PENDING',
            ])->values()->all(),
        ];
    }

    private function bankTransferAdvice(array $f): array
    {
        $items = $this->queryPayrollItems($f)
            ->filter(fn (PayrollItem $i) => ($i->payment_mode ?: $i->employee?->payment_mode ?: 'BANK') === 'BANK' && $i->payout_status !== 'HELD')
            ->values();

        $totalNet = (int) $items->sum('net_salary_minor');
        $missingIban = $items->filter(fn (PayrollItem $i) => empty($i->employee?->iban) && empty($i->employee?->bank_account_number))->count();

        return [
            'summary' => [
                ['key' => 'count', 'label' => 'Bank Beneficiaries', 'value' => $items->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'total_transfer', 'label' => 'Total Bank Transfer', 'value' => $this->pkr($totalNet), 'format' => 'money', 'tone' => 'success'],
                ['key' => 'missing_bank', 'label' => 'Missing Bank/IBAN', 'value' => $missingIban, 'format' => 'number', 'tone' => $missingIban > 0 ? 'danger' : 'info'],
                ['key' => 'distributed', 'label' => 'Distributed Lines', 'value' => $items->where('payout_status', 'DISTRIBUTED')->count(), 'format' => 'number', 'tone' => 'indigo'],
            ],
            'columns' => [
                ['key' => 'run_number', 'label' => 'Run #', 'type' => 'text'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Beneficiary Name', 'type' => 'text'],
                ['key' => 'cnic', 'label' => 'CNIC', 'type' => 'text'],
                ['key' => 'bank_name', 'label' => 'Bank Name', 'type' => 'text'],
                ['key' => 'account_title', 'label' => 'Account Title', 'type' => 'text'],
                ['key' => 'account_number', 'label' => 'Account #', 'type' => 'text'],
                ['key' => 'iban', 'label' => 'IBAN', 'type' => 'text'],
                ['key' => 'net_salary', 'label' => 'Transfer Amount', 'type' => 'money'],
                ['key' => 'payout_status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $items->map(fn (PayrollItem $i) => [
                'run_number' => $i->payrollRun?->run_number ?? '—',
                'employee_code' => $i->employee?->employee_code ?? '—',
                'employee_name' => $i->employee?->name ?? '—',
                'cnic' => $i->employee?->cnic ?? '—',
                'bank_name' => $i->employee?->bank_name ?? 'Missing',
                'account_title' => $i->employee?->bank_account_title ?? $i->employee?->name ?? '—',
                'account_number' => $i->employee?->bank_account_number ?? '—',
                'iban' => $i->employee?->iban ?? '—',
                'net_salary' => $this->pkr($i->net_salary_minor),
                'payout_status' => $i->payout_status ?: 'PENDING',
            ])->values()->all(),
        ];
    }

    private function cashDistributionSheet(array $f): array
    {
        $items = $this->queryPayrollItems($f)
            ->filter(fn (PayrollItem $i) => ($i->payment_mode ?: $i->employee?->payment_mode ?: 'BANK') === 'CASH' && $i->payout_status !== 'HELD')
            ->values();

        $totalCash = (int) $items->sum('net_salary_minor');

        return [
            'summary' => [
                ['key' => 'count', 'label' => 'Cash Recipients', 'value' => $items->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'total_cash', 'label' => 'Total Cash Required', 'value' => $this->pkr($totalCash), 'format' => 'money', 'tone' => 'success'],
                ['key' => 'distributed', 'label' => 'Paid / Signed Off', 'value' => $items->where('payout_status', 'DISTRIBUTED')->count(), 'format' => 'number', 'tone' => 'info'],
                ['key' => 'pending', 'label' => 'Pending Payout', 'value' => $items->where('payout_status', 'PENDING')->count(), 'format' => 'number', 'tone' => 'warning'],
            ],
            'columns' => [
                ['key' => 'run_number', 'label' => 'Run #', 'type' => 'text'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee Name', 'type' => 'text'],
                ['key' => 'cnic', 'label' => 'CNIC', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'designation', 'label' => 'Designation', 'type' => 'text'],
                ['key' => 'net_salary', 'label' => 'Cash Payable', 'type' => 'money'],
                ['key' => 'payout_status', 'label' => 'Status', 'type' => 'status'],
                ['key' => 'signature', 'label' => 'Receiver Signature', 'type' => 'text'],
            ],
            'rows' => $items->map(fn (PayrollItem $i) => [
                'run_number' => $i->payrollRun?->run_number ?? '—',
                'employee_code' => $i->employee?->employee_code ?? '—',
                'employee_name' => $i->employee?->name ?? '—',
                'cnic' => $i->employee?->cnic ?? '—',
                'department' => $i->employee?->department?->name ?? '—',
                'designation' => $i->employee?->designationRef?->title ?? $i->employee?->designation ?? '—',
                'net_salary' => $this->pkr($i->net_salary_minor),
                'payout_status' => $i->payout_status ?: 'PENDING',
                'signature' => '__________________',
            ])->values()->all(),
        ];
    }

    private function loanRecoveryLedger(array $f): array
    {
        $q = EmployeeLoan::with(['employee.department:id,name', 'employee.designationRef:id,title'])
            ->orderByDesc('disbursed_date')
            ->orderByDesc('id');

        if (! empty($f['department_id'])) {
            $deptId = (int) $f['department_id'];
            $q->whereHas('employee', fn ($e) => $e->where('department_id', $deptId));
        }
        if (! empty($f['designation_id'])) {
            $desigId = (int) $f['designation_id'];
            $q->whereHas('employee', fn ($e) => $e->where('designation_id', $desigId));
        }
        if (! empty($f['employee_id'])) {
            $q->where('employee_id', (int) $f['employee_id']);
        }
        if (! empty($f['status'])) {
            $q->where('status', $f['status']);
        }

        $loans = $q->get();
        $activeLoans = $loans->where('status', 'ACTIVE');

        return [
            'summary' => [
                ['key' => 'total', 'label' => 'Facilities Issued', 'value' => $loans->count(), 'format' => 'number', 'tone' => 'primary'],
                ['key' => 'principal', 'label' => 'Total Disbursed', 'value' => $this->pkr((int) $loans->where('status', '!=', 'REVERSED')->sum('principal_minor')), 'format' => 'money', 'tone' => 'indigo'],
                ['key' => 'recovered', 'label' => 'Total Recovered', 'value' => $this->pkr((int) $loans->where('status', '!=', 'REVERSED')->sum('total_repaid_minor')), 'format' => 'money', 'tone' => 'success'],
                ['key' => 'outstanding', 'label' => 'Outstanding Exposure', 'value' => $this->pkr((int) $activeLoans->sum('remaining_minor')), 'format' => 'money', 'tone' => 'warning'],
            ],
            'columns' => [
                ['key' => 'loan_number', 'label' => 'Ref #', 'type' => 'text'],
                ['key' => 'loan_type', 'label' => 'Facility', 'type' => 'text'],
                ['key' => 'repayment_mode', 'label' => 'Mode', 'type' => 'text'],
                ['key' => 'employee_code', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'employee_name', 'label' => 'Employee', 'type' => 'text'],
                ['key' => 'department', 'label' => 'Department', 'type' => 'text'],
                ['key' => 'disbursed_date', 'label' => 'Disbursed', 'type' => 'date'],
                ['key' => 'principal', 'label' => 'Principal', 'type' => 'money'],
                ['key' => 'installment', 'label' => 'Installment', 'type' => 'money'],
                ['key' => 'repaid', 'label' => 'Recovered', 'type' => 'money'],
                ['key' => 'remaining', 'label' => 'Remaining', 'type' => 'money'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ],
            'rows' => $loans->map(fn (EmployeeLoan $l) => [
                'loan_number' => $l->loan_number,
                'loan_type' => $l->loan_type === 'SALARY_ADVANCE' ? 'Salary Advance' : 'Employee Loan',
                'repayment_mode' => $l->repayment_mode ?: 'SALARY',
                'employee_code' => $l->employee?->employee_code ?? '—',
                'employee_name' => $l->employee?->name ?? '—',
                'department' => $l->employee?->department?->name ?? '—',
                'disbursed_date' => $l->disbursed_date?->toDateString() ?? '—',
                'principal' => $this->pkr($l->principal_minor),
                'installment' => $this->pkr($l->installment_minor),
                'repaid' => $this->pkr($l->total_repaid_minor),
                'remaining' => $this->pkr($l->remaining_minor),
                'status' => $l->status,
            ])->values()->all(),
        ];
    }

    // =========================================================================
    // Helpers
    // =========================================================================
    private function queryPayrollItems(array $f): Collection
    {
        $q = PayrollItem::with([
            'payrollRun:id,run_number,period_year,period_month,status,stage',
            'employee:id,employee_code,name,cnic,department_id,designation_id,designation,payment_mode,bank_name,bank_account_title,bank_account_number,iban',
            'employee.department:id,name',
            'employee.designationRef:id,title',
        ])->whereHas('payrollRun', function ($rq) use ($f) {
            $rq->where('status', '!=', 'REVERSED');
            if (! empty($f['payroll_run_id'])) {
                $rq->where('id', (int) $f['payroll_run_id']);
            } else {
                if (! empty($f['year'])) {
                    $rq->where('period_year', (int) $f['year']);
                }
                if (! empty($f['month'])) {
                    $rq->where('period_month', (int) $f['month']);
                }
            }
        });

        if (! empty($f['department_id'])) {
            $deptId = (int) $f['department_id'];
            $q->whereHas('employee', fn ($e) => $e->where('department_id', $deptId));
        }
        if (! empty($f['designation_id'])) {
            $desigId = (int) $f['designation_id'];
            $q->whereHas('employee', fn ($e) => $e->where('designation_id', $desigId));
        }
        if (! empty($f['employee_id'])) {
            $q->where('employee_id', (int) $f['employee_id']);
        }

        return $q->orderByDesc('payroll_run_id')->orderBy('employee_id')->get();
    }

    private function applyEmployeeFilters($q, array $f, bool $includeStatus = true): void
    {
        if (! empty($f['department_id'])) {
            $q->where('department_id', (int) $f['department_id']);
        }
        if (! empty($f['designation_id'])) {
            $q->where('designation_id', (int) $f['designation_id']);
        }
        if (! empty($f['location_id'])) {
            $q->where('location_id', (int) $f['location_id']);
        }
        if ($includeStatus && ! empty($f['status'])) {
            $q->where('status', $f['status']);
        }
        if (! empty($f['employment_type'])) {
            $q->where('employment_type', $f['employment_type']);
        }
        if (! empty($f['search'])) {
            $term = '%'.trim((string) $f['search']).'%';
            $q->where(fn ($sub) => $sub->where('name', 'like', $term)->orWhere('employee_code', 'like', $term)->orWhere('cnic', 'like', $term));
        }
    }

    private function applyAttendanceFilters($q, array $f, bool $includeStatus = true): void
    {
        if (! empty($f['department_id'])) {
            $deptId = (int) $f['department_id'];
            $q->whereHas('employee', fn ($e) => $e->where('department_id', $deptId));
        }
        if (! empty($f['designation_id'])) {
            $desigId = (int) $f['designation_id'];
            $q->whereHas('employee', fn ($e) => $e->where('designation_id', $desigId));
        }
        if (! empty($f['employee_id'])) {
            $q->where('employee_id', (int) $f['employee_id']);
        }
        if ($includeStatus && ! empty($f['status'])) {
            $q->where('status', $f['status']);
        }
    }

    private function pkr(int $minor): float
    {
        return round($minor / 100, 2);
    }

    private function csvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            $str = "'".$str;
        }

        return '"'.str_replace('"', '""', $str).'"';
    }
}
