<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Customer, Employee, HrDepartment, HrLocation, Project, ProjectEntry, ProjectMilestone, Supplier};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectAccountingService
{
    public function __construct(
        private readonly AccountingPostingService $accounting,
    ) {}

    public function overview(array $filters = []): array
    {
        $projects = Project::with([
            'customer:id,name',
            'department:id,code,name',
            'manager:id,employee_code,name',
            'location:id,name',
            'milestones',
        ])
            ->withCount(['milestones', 'entries'])
            ->when(! empty($filters['department_id']), fn ($q) => $q->where('department_id', (int) $filters['department_id']))
            ->when(! empty($filters['customer_id']), fn ($q) => $q->where('customer_id', (int) $filters['customer_id']))
            ->when(! empty($filters['project_type']), fn ($q) => $q->where('project_type', strtoupper((string) $filters['project_type'])))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', strtoupper((string) $filters['status'])))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $s = '%'.trim((string) $filters['search']).'%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $s)->orWhere('project_code', 'like', $s));
            })
            ->latest('id')
            ->get()
            ->map(function (Project $p) {
                $arr = $p->toArray();
                $profit = $p->actual_revenue_minor - $p->actual_cost_minor;
                $margin = $p->actual_revenue_minor > 0 ? round(($profit / $p->actual_revenue_minor) * 100, 1) : 0.0;
                $budgetUsedPct = $p->budget_cost_minor > 0 ? round(($p->actual_cost_minor / $p->budget_cost_minor) * 100, 1) : 0.0;
                $arr['net_profit_minor'] = $profit;
                $arr['margin_percent'] = $margin;
                $arr['budget_used_percent'] = $budgetUsedPct;

                return $arr;
            })
            ->values();

        $entries = ProjectEntry::currentFinancialYear()
            ->with([
                'project:id,project_code,name,customer_id',
                'supplier:id,name',
                'employee:id,employee_code,name',
                'glTransaction:id,journal_number',
                'creator:id,name',
            ])
            ->when(! empty($filters['project_id']), fn ($q) => $q->where('project_id', (int) $filters['project_id']))
            ->when(! empty($filters['entry_type']), fn ($q) => $q->where('entry_type', strtoupper((string) $filters['entry_type'])))
            ->latest('entry_date')
            ->latest('id')
            ->get();

        $milestones = ProjectMilestone::with([
            'project:id,project_code,name,customer_id,status',
            'glTransaction:id,journal_number',
        ])
            ->when(! empty($filters['project_id']), fn ($q) => $q->where('project_id', (int) $filters['project_id']))
            ->orderBy('due_date')
            ->latest('id')
            ->get();

        $all = Project::all(['status', 'contract_value_minor', 'budget_cost_minor', 'actual_revenue_minor', 'actual_cost_minor']);
        $totalRev = (int) $all->sum('actual_revenue_minor');
        $totalCost = (int) $all->sum('actual_cost_minor');
        $netProfit = $totalRev - $totalCost;

        return [
            'summary' => [
                'active_count' => $all->whereIn('status', ['PLANNING', 'ACTIVE'])->count(),
                'completed_count' => $all->where('status', 'COMPLETED')->count(),
                'total_contract_minor' => (int) $all->sum('contract_value_minor'),
                'total_budget_minor' => (int) $all->sum('budget_cost_minor'),
                'total_revenue_minor' => $totalRev,
                'total_cost_minor' => $totalCost,
                'net_profit_minor' => $netProfit,
                'overall_margin_percent' => $totalRev > 0 ? round(($netProfit / $totalRev) * 100, 1) : 0.0,
            ],
            'projects' => $projects,
            'entries' => $entries,
            'milestones' => $milestones,
            'lookups' => [
                'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
                'departments' => HrDepartment::orderBy('name')->get(['id', 'code', 'name']),
                'locations' => HrLocation::orderBy('name')->get(['id', 'name']),
                'employees' => Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->orderBy('name')->get(['id', 'employee_code', 'name', 'department_id']),
            ],
        ];
    }

    public function createProject(array $data, int $userId): Project
    {
        return Project::create([
            'project_code' => ! empty($data['project_code'])
                ? strtoupper(trim((string) $data['project_code']))
                : Numbers::next('PRJ', $data['start_date'] ?? now()->toDateString()),
            'name' => trim((string) $data['name']),
            'project_type' => strtoupper((string) ($data['project_type'] ?? 'CLIENT_CONTRACT')),
            'customer_id' => ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
            'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : null,
            'manager_employee_id' => ! empty($data['manager_employee_id']) ? (int) $data['manager_employee_id'] : null,
            'location_id' => ! empty($data['location_id']) ? (int) $data['location_id'] : null,
            'start_date' => $data['start_date'],
            'target_end_date' => $data['target_end_date'] ?? null,
            'contract_value_minor' => isset($data['contract_value']) ? Money::fromDecimal($data['contract_value'])->minor : 0,
            'budget_cost_minor' => isset($data['budget_cost']) ? Money::fromDecimal($data['budget_cost'])->minor : 0,
            'progress_percent' => min(100, max(0, (int) ($data['progress_percent'] ?? 0))),
            'status' => strtoupper((string) ($data['status'] ?? 'ACTIVE')),
            'description' => $data['description'] ?? null,
            'created_by' => $userId,
        ])->fresh(['customer:id,name', 'department:id,code,name', 'manager:id,employee_code,name', 'milestones']);
    }

    public function updateProject(Project $project, array $data): Project
    {
        $payload = [];
        foreach (['name', 'start_date', 'target_end_date', 'actual_end_date', 'description'] as $f) {
            if (array_key_exists($f, $data)) {
                $payload[$f] = $data[$f];
            }
        }
        foreach (['customer_id', 'department_id', 'manager_employee_id', 'location_id'] as $fk) {
            if (array_key_exists($fk, $data)) {
                $payload[$fk] = ! empty($data[$fk]) ? (int) $data[$fk] : null;
            }
        }
        if (array_key_exists('project_type', $data)) {
            $payload['project_type'] = strtoupper((string) $data['project_type']);
        }
        if (array_key_exists('contract_value', $data)) {
            $payload['contract_value_minor'] = Money::fromDecimal($data['contract_value'])->minor;
        }
        if (array_key_exists('budget_cost', $data)) {
            $payload['budget_cost_minor'] = Money::fromDecimal($data['budget_cost'])->minor;
        }
        if (array_key_exists('progress_percent', $data)) {
            $payload['progress_percent'] = min(100, max(0, (int) $data['progress_percent']));
        }
        if (array_key_exists('status', $data)) {
            $payload['status'] = strtoupper((string) $data['status']);
            if ($payload['status'] === 'COMPLETED' && ! $project->actual_end_date && empty($payload['actual_end_date'])) {
                $payload['actual_end_date'] = now()->toDateString();
            }
        }

        $project->update($payload);

        return $project->fresh(['customer:id,name', 'department:id,code,name', 'manager:id,employee_code,name', 'milestones']);
    }

    public function addMilestone(Project $project, array $data): ProjectMilestone
    {
        $ms = $project->milestones()->create([
            'title' => trim((string) $data['title']),
            'due_date' => $data['due_date'] ?? null,
            'weight_percent' => min(100, max(1, (int) ($data['weight_percent'] ?? 25))),
            'billing_amount_minor' => isset($data['billing_amount']) ? Money::fromDecimal($data['billing_amount'])->minor : 0,
            'status' => strtoupper((string) ($data['status'] ?? 'PENDING')),
            'notes' => $data['notes'] ?? null,
        ]);

        $this->recalculateProjectProgress($project);

        return $ms->fresh(['project:id,project_code,name']);
    }

    public function updateMilestoneStatus(ProjectMilestone $milestone, string $status): ProjectMilestone
    {
        $status = strtoupper($status);
        if (! in_array($status, ['PENDING', 'IN_PROGRESS', 'COMPLETED'], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid milestone status. Use Bill Milestone to bill.']);
        }
        if ($milestone->status === 'BILLED') {
            throw ValidationException::withMessages(['status' => 'Billed milestones cannot be downgraded.']);
        }

        $milestone->update([
            'status' => $status,
            'completed_date' => $status === 'COMPLETED' ? now()->toDateString() : null,
        ]);

        $this->recalculateProjectProgress($milestone->project);

        return $milestone->fresh(['project']);
    }

    /**
     * Bill a milestone directly to General Ledger & Project Revenue Ledger!
     */
    public function billMilestone(ProjectMilestone $milestone, array $data, int $userId): ProjectEntry
    {
        return DB::transaction(function () use ($milestone, $data, $userId) {
            $lockedMs = ProjectMilestone::query()->with('project')->lockForUpdate()->findOrFail($milestone->id);
            if ($lockedMs->status === 'BILLED') {
                throw ValidationException::withMessages(['status' => 'This milestone has already been billed.']);
            }
            $amountMinor = isset($data['amount']) && (float) $data['amount'] > 0
                ? Money::fromDecimal($data['amount'])->minor
                : (int) $lockedMs->billing_amount_minor;

            if ($amountMinor <= 0) {
                throw ValidationException::withMessages(['amount' => 'Milestone billing amount must be positive.']);
            }

            $entry = $this->recordEntry($lockedMs->project, [
                'entry_type' => 'REVENUE',
                'category' => 'MILESTONE_BILLING',
                'entry_date' => $data['billing_date'] ?? now()->toDateString(),
                'description' => "Milestone billed: {$lockedMs->title} ({$lockedMs->project->project_code})",
                'amount' => $amountMinor / 100,
                'payment_method' => $data['payment_method'] ?? ($lockedMs->project->customer_id ? 'ar_invoice' : 'bank_transfer'),
                'reference_no' => $data['reference_no'] ?? "MS-{$lockedMs->id}",
            ], $userId);

            $lockedMs->update([
                'status' => 'BILLED',
                'completed_date' => $lockedMs->completed_date ?? now()->toDateString(),
                'billing_amount_minor' => $amountMinor,
                'gl_transaction_id' => $entry->gl_transaction_id,
            ]);

            $this->recalculateProjectProgress($lockedMs->project);

            return $entry;
        });
    }

    /**
     * Post a Project Cost or Revenue entry atomically to the double-entry General Ledger.
     */
    public function recordEntry(Project $project, array $data, int $userId): ProjectEntry
    {
        return DB::transaction(function () use ($project, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            ChartOfAccountsSeeder::seedForActiveCompany();

            $lockedProject = Project::query()->lockForUpdate()->findOrFail($project->id);
            $type = strtoupper((string) $data['entry_type']);
            $amountMinor = Money::fromDecimal($data['amount'])->minor;
            if ($amountMinor <= 0) {
                throw ValidationException::withMessages(['amount' => 'Entry amount must be positive.']);
            }

            $method = strtolower((string) ($data['payment_method'] ?? 'bank_transfer'));
            $entryDate = (string) $data['entry_date'];

            if ($type === 'REVENUE' && $method === 'ar_invoice' && ! $lockedProject->customer_id) {
                throw ValidationException::withMessages(['payment_method' => 'Assign a Customer to this project before billing via AR Invoice, or choose Bank/Cash receipt.']);
            }
            if ($type === 'COST' && $method === 'ap_credit' && empty($data['supplier_id'])) {
                throw ValidationException::withMessages(['supplier_id' => 'Supplier is required when posting a project cost on Vendor Credit (AP).']);
            }

            $entry = ProjectEntry::create([
                'project_id' => $lockedProject->id,
                'entry_number' => Numbers::next('PE', $entryDate),
                'entry_type' => $type,
                'category' => strtoupper((string) ($data['category'] ?? ($type === 'REVENUE' ? 'MILESTONE_BILLING' : 'MATERIAL'))),
                'entry_date' => $entryDate,
                'description' => trim((string) $data['description']),
                'amount_minor' => $amountMinor,
                'payment_method' => $method,
                'supplier_id' => ! empty($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                'employee_id' => ! empty($data['employee_id']) ? (int) $data['employee_id'] : null,
                'reference_no' => $data['reference_no'] ?? null,
                'status' => 'POSTED',
                'created_by' => $userId,
            ]);

            $builder = JournalEntryBuilder::forEvent(
                eventType: $type === 'REVENUE' ? 'PROJECT_REVENUE_POSTED' : 'PROJECT_COST_POSTED',
                postingDate: $entryDate,
                idempotencyKey: "project_entry:{$entry->id}:post:v1",
                createdBy: $userId,
            )
                ->channel(PostingChannel::SYSTEM)
                ->source('project_entry', $entry->id)
                ->description("{$lockedProject->project_code} · {$entry->description}")
                ->auditSnapshot([
                    'project_code' => $lockedProject->project_code,
                    'entry_number' => $entry->entry_number,
                    'entry_type' => $type,
                    'category' => $entry->category,
                    'amount_minor' => $amountMinor,
                    'payment_method' => $method,
                ]);

            if ($type === 'COST') {
                $builder->debit(
                    SystemAccountTag::OPERATING_EXPENSE_DEFAULT,
                    $amountMinor,
                    null,
                    null,
                    "Project cost [{$lockedProject->project_code}] ({$entry->category})"
                );

                if ($method === 'ap_credit') {
                    $builder->credit(
                        SystemAccountTag::AP_CONTROL,
                        $amountMinor,
                        SubledgerType::VENDOR,
                        (int) $entry->supplier_id,
                        "Vendor credit for project {$lockedProject->project_code}"
                    );
                } else {
                    $builder->credit(
                        SystemAccountTag::forPaymentMethod($method),
                        $amountMinor,
                        null,
                        null,
                        "Project cost disbursement [{$lockedProject->project_code}]"
                    );
                }

                $lockedProject->increment('actual_cost_minor', $amountMinor);
            } else {
                if ($method === 'ar_invoice') {
                    $builder->debit(
                        SystemAccountTag::AR_CONTROL,
                        $amountMinor,
                        SubledgerType::CUSTOMER,
                        (int) $lockedProject->customer_id,
                        "Project AR billing [{$lockedProject->project_code}]"
                    );
                } else {
                    $builder->debit(
                        SystemAccountTag::forPaymentMethod($method),
                        $amountMinor,
                        null,
                        null,
                        "Project revenue receipt [{$lockedProject->project_code}]"
                    );
                }

                $builder->credit(
                    SystemAccountTag::SALES_REVENUE,
                    $amountMinor,
                    null,
                    null,
                    "Project revenue [{$lockedProject->project_code}] ({$entry->category})"
                );

                $lockedProject->increment('actual_revenue_minor', $amountMinor);
            }

            $tx = $this->accounting->post($builder);
            $entry->update(['gl_transaction_id' => $tx->id]);

            return $entry->fresh(['project', 'supplier:id,name', 'employee:id,employee_code,name', 'glTransaction:id,journal_number']);
        });
    }

    public function reverseEntry(ProjectEntry $entry, string $reason, int $userId): ProjectEntry
    {
        return DB::transaction(function () use ($entry, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = ProjectEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($locked->status !== 'POSTED') {
                throw ValidationException::withMessages(['status' => 'Only a POSTED project entry can be reversed.']);
            }

            $project = Project::query()->lockForUpdate()->findOrFail($locked->project_id);

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $reversalDate);

                // If this entry came from billing a milestone, revert milestone status so it can be re-billed cleanly
                $linkedMilestones = ProjectMilestone::query()
                    ->where('project_id', $project->id)
                    ->where('gl_transaction_id', $locked->gl_transaction_id)
                    ->lockForUpdate()
                    ->get();
                foreach ($linkedMilestones as $ms) {
                    $ms->update([
                        'status' => 'COMPLETED',
                        'billed_at' => null,
                        'gl_transaction_id' => null,
                    ]);
                }
            }

            if ($locked->entry_type === 'COST') {
                $project->update(['actual_cost_minor' => max(0, $project->actual_cost_minor - $locked->amount_minor)]);
            } else {
                $project->update(['actual_revenue_minor' => max(0, $project->actual_revenue_minor - $locked->amount_minor)]);
            }

            $locked->update(['status' => 'REVERSED']);
            $this->recalculateProjectProgress($project);

            return $locked->fresh(['project', 'glTransaction']);
        });
    }

    private function recalculateProjectProgress(Project $project): void
    {
        $milestones = $project->milestones()->get();
        if ($milestones->isEmpty()) {
            return;
        }
        $totalWeight = max(1, (int) $milestones->sum('weight_percent'));
        $doneWeight = (int) $milestones->whereIn('status', ['COMPLETED', 'BILLED'])->sum('weight_percent');
        $pct = min(100, (int) round(($doneWeight / $totalWeight) * 100));
        $project->update(['progress_percent' => $pct]);
    }
}
