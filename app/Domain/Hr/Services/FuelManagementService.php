<?php

namespace App\Domain\Hr\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SystemAccountTag};
use App\Domain\Accounting\Services\AccountingPostingService;
use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Services\PayrollSessionService;
use App\Models\{
    Employee,
    HrFuelAllowance,
    HrFuelBill,
    HrFuelRate,
    HrPayrollAdjustment,
    PayrollSession,
};
use App\Services\FinancialYearService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FuelManagementService
{
    public const FUEL_TYPES = ['PETROL', 'DIESEL', 'HOBC'];

    public const SETTLEMENT_MODES = ['PAYROLL_ALLOWANCE', 'BILL_REIMBURSEMENT', 'HYBRID'];

    public function __construct(
        private readonly AccountingPostingService $accounting,
        private readonly PayrollSessionService $sessions,
    ) {}

    public function currentRate(): HrFuelRate
    {
        return HrFuelRate::currentForActiveCompany();
    }

    public function updateRates(array $data, ?int $userId = null): HrFuelRate
    {
        return DB::transaction(function () use ($data, $userId): HrFuelRate {
            $petrolMinor = Money::fromDecimal($data['petrol_rate'])->minor;
            $dieselMinor = Money::fromDecimal($data['diesel_rate'])->minor;
            $hobcMinor = Money::fromDecimal($data['hobc_rate'])->minor;

            if ($petrolMinor <= 0 || $dieselMinor <= 0 || $hobcMinor <= 0) {
                throw ValidationException::withMessages(['petrol_rate' => 'All fuel market rates must be greater than zero.']);
            }

            HrFuelRate::where('is_current', true)->update(['is_current' => false]);

            return HrFuelRate::create([
                'petrol_rate_minor' => $petrolMinor,
                'diesel_rate_minor' => $dieselMinor,
                'hobc_rate_minor' => $hobcMinor,
                'effective_date' => Carbon::parse($data['effective_date'] ?? now()->toDateString())->toDateString(),
                'remarks' => ! empty($data['remarks']) ? trim((string) $data['remarks']) : 'Market fuel rate revision',
                'is_current' => true,
                'updated_by' => $userId,
            ])->load('updater:id,name');
        });
    }

    public function saveAllowance(Employee $employee, array $data, ?int $userId = null): HrFuelAllowance
    {
        $fuelType = strtoupper((string) ($data['fuel_type'] ?? 'PETROL'));
        if (! in_array($fuelType, self::FUEL_TYPES, true)) {
            throw ValidationException::withMessages(['fuel_type' => 'Fuel type must be PETROL, DIESEL, or HOBC.']);
        }

        $mode = strtoupper((string) ($data['settlement_mode'] ?? 'HYBRID'));
        if (! in_array($mode, self::SETTLEMENT_MODES, true)) {
            $mode = 'HYBRID';
        }

        $liters = round((float) ($data['monthly_liters'] ?? 0), 2);
        if ($liters < 0 || $liters > 2000) {
            throw ValidationException::withMessages(['monthly_liters' => 'Monthly fuel limit must be between 0 and 2,000 liters.']);
        }

        $status = strtoupper((string) ($data['status'] ?? 'APPROVED'));
        if (! in_array($status, ['PENDING', 'APPROVED', 'SUSPENDED'], true)) {
            $status = 'APPROVED';
        }

        $allowance = HrFuelAllowance::updateOrCreate(
            ['employee_id' => $employee->id],
            [
                'fuel_type' => $fuelType,
                'monthly_liters' => $liters,
                'settlement_mode' => $mode,
                'vehicle_number' => ! empty($data['vehicle_number']) ? strtoupper(trim((string) $data['vehicle_number'])) : null,
                'vehicle_model' => ! empty($data['vehicle_model']) ? trim((string) $data['vehicle_model']) : null,
                'fuel_card_number' => ! empty($data['fuel_card_number']) ? trim((string) $data['fuel_card_number']) : null,
                'effective_date' => Carbon::parse($data['effective_date'] ?? now()->toDateString())->toDateString(),
                'status' => $status,
                'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
                'created_by' => $userId,
                'approved_by' => $status === 'APPROVED' ? $userId : null,
                'approved_at' => $status === 'APPROVED' ? now() : null,
            ]
        );

        return $allowance->fresh(['employee.department:id,code,name', 'employee.designationRef:id,title', 'approver:id,name']);
    }

    public function bulkAssignAllowances(array $employeeIds, array $data, ?int $userId = null): int
    {
        return DB::transaction(function () use ($employeeIds, $data, $userId): int {
            $employees = Employee::whereIn('id', $employeeIds)->get();
            foreach ($employees as $emp) {
                $this->saveAllowance($emp, $data, $userId);
            }

            return $employees->count();
        });
    }

    public function approveAllowance(HrFuelAllowance $allowance, ?int $userId = null): HrFuelAllowance
    {
        $allowance->update([
            'status' => 'APPROVED',
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);

        return $allowance->fresh(['employee.department:id,code,name', 'employee.designationRef:id,title', 'approver:id,name']);
    }

    public function setAllowanceStatus(HrFuelAllowance $allowance, string $status, ?int $userId = null): HrFuelAllowance
    {
        $status = strtoupper($status);
        if (! in_array($status, ['PENDING', 'APPROVED', 'SUSPENDED'], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid fuel allowance status.']);
        }

        $allowance->update([
            'status' => $status,
            'approved_by' => $status === 'APPROVED' ? ($allowance->approved_by ?? $userId) : $allowance->approved_by,
            'approved_at' => $status === 'APPROVED' ? ($allowance->approved_at ?? now()) : $allowance->approved_at,
        ]);

        return $allowance->fresh(['employee.department:id,code,name', 'employee.designationRef:id,title', 'approver:id,name']);
    }

    /**
     * Sync all APPROVED payroll-mode fuel entitlements into the active Payroll Session as FUEL adjustments.
     * Re-running after a Petrol/Diesel/HOBC rate update idempotently updates existing unapplied session lines!
     */
    public function syncAllowancesToPayrollSession(?int $sessionId = null, ?int $userId = null): array
    {
        return DB::transaction(function () use ($sessionId, $userId): array {
            $session = $this->sessions->resolveOrActive($sessionId, $userId);
            if (! $session) {
                throw ValidationException::withMessages([
                    'payroll_session_id' => 'No active payroll session is open. Open a payroll session before syncing fuel allowances.',
                ]);
            }
            $this->sessions->assertWritable($session, 'sync monthly fuel allowances');

            $rate = $this->currentRate();
            $allowances = HrFuelAllowance::with('employee')
                ->where('status', 'APPROVED')
                ->whereIn('settlement_mode', ['PAYROLL_ALLOWANCE', 'HYBRID'])
                ->where('monthly_liters', '>', 0)
                ->whereHas('employee', fn ($q) => $q->whereIn('status', ['ACTIVE', 'PROBATION']))
                ->get();

            $synced = 0;
            $totalMinor = 0;

            foreach ($allowances as $al) {
                $rateMinor = $rate->rateMinorFor($al->fuel_type);
                $amountMinor = (int) round($al->monthly_liters * $rateMinor);
                if ($amountMinor <= 0) {
                    continue;
                }

                $title = sprintf(
                    'Monthly Fuel Allowance (%.1fL %s @ PKR %.2f)',
                    $al->monthly_liters,
                    $al->fuel_type,
                    $rateMinor / 100
                );
                $marker = "fuel_allowance:{$al->id}:session:{$session->id}";

                $existingAdj = HrPayrollAdjustment::where('payroll_session_id', $session->id)
                    ->where('employee_id', $al->employee_id)
                    ->where('category', 'FUEL')
                    ->where('notes', $marker)
                    ->where('status', '!=', 'APPLIED')
                    ->first();

                if ($existingAdj) {
                    $existingAdj->update([
                        'title' => $title,
                        'amount_minor' => $amountMinor,
                        'status' => 'APPROVED',
                    ]);
                } else {
                    HrPayrollAdjustment::create([
                        'payroll_session_id' => $session->id,
                        'employee_id' => $al->employee_id,
                        'period_year' => $session->period_year,
                        'period_month' => $session->period_month,
                        'category' => 'FUEL',
                        'direction' => 'EARNING',
                        'title' => $title,
                        'amount_minor' => $amountMinor,
                        'is_recurring' => false,
                        'is_taxable' => false,
                        'status' => 'APPROVED',
                        'notes' => $marker,
                        'created_by' => $userId,
                        'approved_by' => $userId,
                    ]);
                }

                $synced++;
                $totalMinor += $amountMinor;
            }

            return [
                'session_id' => $session->id,
                'session_code' => $session->code,
                'session_name' => $session->name,
                'synced_count' => $synced,
                'total_amount_minor' => $totalMinor,
            ];
        });
    }

    /**
     * Live quota snapshot for an employee when submitting a Fuel Bill.
     */
    public function employeeQuotaSummary(Employee $employee, ?int $sessionId = null): array
    {
        $rate = $this->currentRate();
        $allowance = HrFuelAllowance::where('employee_id', $employee->id)->first();
        $session = $sessionId
            ? PayrollSession::find($sessionId)
            : PayrollSession::where('is_active', true)->first();

        $usedQuery = HrFuelBill::where('employee_id', $employee->id)
            ->where('status', '!=', 'REJECTED');

        if ($session) {
            $usedQuery->where('payroll_session_id', $session->id);
        } else {
            $usedQuery->whereYear('bill_date', now()->year)->whereMonth('bill_date', now()->month);
        }

        $usedLiters = round((float) $usedQuery->sum('total_liters'), 2);
        $fuelType = $allowance?->fuel_type ?? 'PETROL';
        $allowedLiters = $allowance && $allowance->status === 'APPROVED' ? (float) $allowance->monthly_liters : 0.0;
        $rateMinor = $rate->rateMinorFor($fuelType);

        return [
            'employee_id' => $employee->id,
            'employee_name' => $employee->name,
            'department_name' => $employee->department?->name ?? 'General',
            'has_approved_allowance' => $allowance && $allowance->status === 'APPROVED',
            'allowance_id' => $allowance?->id,
            'allowance_status' => $allowance?->status ?? 'NONE',
            'fuel_type' => $fuelType,
            'vehicle_number' => $allowance?->vehicle_number,
            'fuel_card_number' => $allowance?->fuel_card_number,
            'allowed_liters' => $allowedLiters,
            'used_liters' => $usedLiters,
            'remaining_liters' => round(max(0.0, $allowedLiters - $usedLiters), 2),
            'rate_per_liter_minor' => $rateMinor,
            'monthly_value_minor' => (int) round($allowedLiters * $rateMinor),
            'active_session_code' => $session?->code,
        ];
    }

    /**
     * Submit a multi-line Fuel Bill (1 or more fuel pump slips) with automatic quota tracking.
     */
    public function submitBill(Employee $employee, array $data, ?int $userId = null): HrFuelBill
    {
        return DB::transaction(function () use ($employee, $data, $userId): HrFuelBill {
            $itemsInput = array_values((array) ($data['items'] ?? []));
            if (empty($itemsInput)) {
                throw ValidationException::withMessages(['items' => 'Add at least one fuel receipt line item.']);
            }

            $rateModel = $this->currentRate();
            $allowance = HrFuelAllowance::where('employee_id', $employee->id)->first();
            $fuelType = strtoupper((string) ($data['fuel_type'] ?? $allowance?->fuel_type ?? 'PETROL'));
            if (! in_array($fuelType, self::FUEL_TYPES, true)) {
                $fuelType = 'PETROL';
            }

            $rateMinor = ! empty($data['rate_per_liter']) && (float) $data['rate_per_liter'] > 0
                ? Money::fromDecimal($data['rate_per_liter'])->minor
                : $rateModel->rateMinorFor($fuelType);

            $normalizedItems = [];
            $totalLiters = 0.0;
            $totalAmountMinor = 0;

            foreach ($itemsInput as $idx => $line) {
                $liters = isset($line['liters']) && $line['liters'] !== '' ? round((float) $line['liters'], 2) : 0.0;
                $amountMinor = isset($line['amount']) && $line['amount'] !== '' && (float) $line['amount'] > 0
                    ? Money::fromDecimal($line['amount'])->minor
                    : 0;

                if ($liters <= 0 && $amountMinor <= 0) {
                    throw ValidationException::withMessages(["items.{$idx}" => 'Each fuel receipt line requires either liters or bill amount.']);
                }

                if ($amountMinor === 0 && $liters > 0) {
                    $amountMinor = (int) round($liters * $rateMinor);
                } elseif ($liters === 0.0 && $amountMinor > 0 && $rateMinor > 0) {
                    $liters = round($amountMinor / $rateMinor, 2);
                }

                $totalLiters += $liters;
                $totalAmountMinor += $amountMinor;

                $normalizedItems[] = [
                    'receipt_no' => trim((string) ($line['receipt_no'] ?? '')),
                    'station' => trim((string) ($line['station'] ?? '')),
                    'odometer_km' => isset($line['odometer_km']) && $line['odometer_km'] !== '' ? (int) $line['odometer_km'] : null,
                    'liters' => $liters,
                    'amount_minor' => $amountMinor,
                    'description' => trim((string) ($line['description'] ?? '')),
                ];
            }

            $billDate = Carbon::parse($data['bill_date'] ?? now()->toDateString());
            $activeSession = ! empty($data['payroll_session_id'])
                ? PayrollSession::find((int) $data['payroll_session_id'])
                : PayrollSession::where('is_active', true)->first();

            $quota = $this->employeeQuotaSummary($employee, $activeSession?->id);
            $quotaLiters = (float) $quota['allowed_liters'];
            $exceedsQuota = $quotaLiters > 0 && (($quota['used_liters'] + $totalLiters) > ($quotaLiters + 0.01));

            $autoApprove = ! empty($data['auto_approve']);

            $bill = HrFuelBill::create([
                'company_id' => $employee->company_id,
                'payroll_session_id' => $activeSession?->id,
                'employee_id' => $employee->id,
                'fuel_allowance_id' => $allowance?->id,
                'bill_number' => $this->nextBillNumber($employee->company_id, (int) $billDate->year),
                'bill_date' => $billDate->toDateString(),
                'fuel_type' => $fuelType,
                'rate_per_liter_minor' => $rateMinor,
                'total_liters' => round($totalLiters, 2),
                'total_amount_minor' => $totalAmountMinor,
                'quota_liters_snapshot' => $quotaLiters,
                'exceeds_quota' => $exceedsQuota,
                'items_json' => $normalizedItems,
                'narration' => ! empty($data['narration']) ? trim((string) $data['narration']) : null,
                'status' => $autoApprove ? 'APPROVED' : 'PENDING',
                'created_by' => $userId,
                'approved_by' => $autoApprove ? $userId : null,
                'approved_at' => $autoApprove ? now() : null,
            ]);

            return $bill->fresh($this->billRelations());
        });
    }

    public function approveBill(HrFuelBill $bill, int $userId): HrFuelBill
    {
        if ($bill->status !== 'PENDING') {
            throw ValidationException::withMessages(['status' => 'Only PENDING fuel bills can be approved.']);
        }

        $bill->update([
            'status' => 'APPROVED',
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);

        return $bill->fresh($this->billRelations());
    }

    public function rejectBill(HrFuelBill $bill, string $reason): HrFuelBill
    {
        if (! in_array($bill->status, ['PENDING', 'APPROVED'], true)) {
            throw ValidationException::withMessages(['status' => 'Paid or already rejected fuel bills cannot be rejected.']);
        }

        $bill->update([
            'status' => 'REJECTED',
            'rejection_reason' => trim($reason),
        ]);

        return $bill->fresh($this->billRelations());
    }

    /**
     * Settle an APPROVED fuel bill via:
     * - PAYROLL: creates an approved one-off FUEL reimbursement adjustment in active Payroll Session.
     * - BANK / CASH: posts balanced double-entry GL expense reimbursement immediately (DR Operating Expense / CR Bank or Cash).
     */
    public function settleBill(HrFuelBill $bill, string $channel, string $paymentDate, ?string $reference, int $userId): HrFuelBill
    {
        return DB::transaction(function () use ($bill, $channel, $paymentDate, $reference, $userId): HrFuelBill {
            /** @var HrFuelBill $locked */
            $locked = HrFuelBill::query()->with('employee')->lockForUpdate()->findOrFail($bill->id);

            if (! in_array($locked->status, ['PENDING', 'APPROVED'], true)) {
                throw ValidationException::withMessages(['status' => 'Only PENDING or APPROVED fuel bills can be settled.']);
            }

            $channel = strtoupper($channel);
            if (! in_array($channel, ['PAYROLL', 'BANK', 'CASH'], true)) {
                throw ValidationException::withMessages(['payout_channel' => 'Select PAYROLL, BANK, or CASH settlement channel.']);
            }

            $payDateStr = Carbon::parse($paymentDate)->toDateString();

            if ($channel === 'PAYROLL') {
                $session = $this->sessions->resolveOrActive($locked->payroll_session_id, $userId);
                if (! $session) {
                    throw ValidationException::withMessages([
                        'payroll_session_id' => 'No active payroll session is open for payroll fuel reimbursement.',
                    ]);
                }
                $this->sessions->assertWritable($session, 'sync fuel bill to payroll');

                $adj = HrPayrollAdjustment::create([
                    'payroll_session_id' => $session->id,
                    'employee_id' => $locked->employee_id,
                    'period_year' => $session->period_year,
                    'period_month' => $session->period_month,
                    'category' => 'FUEL',
                    'direction' => 'EARNING',
                    'title' => sprintf('Fuel Bill Reimbursement (%s · %.1fL %s)', $locked->bill_number, $locked->total_liters, $locked->fuel_type),
                    'amount_minor' => $locked->total_amount_minor,
                    'is_recurring' => false,
                    'is_taxable' => false,
                    'status' => 'APPROVED',
                    'notes' => "Linked from fuel bill {$locked->bill_number}",
                    'created_by' => $userId,
                    'approved_by' => $userId,
                ]);

                $locked->update([
                    'payroll_session_id' => $session->id,
                    'payout_channel' => 'PAYROLL',
                    'payroll_adjustment_id' => $adj->id,
                    'status' => 'PAID',
                    'approved_by' => $locked->approved_by ?? $userId,
                    'approved_at' => $locked->approved_at ?? now(),
                    'paid_by' => $userId,
                    'paid_at' => now(),
                ]);

                return $locked->fresh($this->billRelations());
            }

            // Direct BANK or CASH GL reimbursement
            app(FinancialYearService::class)->lockActive();
            $creditTag = $channel === 'CASH' ? SystemAccountTag::CASH_MAIN : SystemAccountTag::BANK_MAIN;

            $builder = JournalEntryBuilder::forEvent(
                eventType: 'FUEL_BILL_REIMBURSED',
                postingDate: $payDateStr,
                idempotencyKey: "hr_fuel_bill:{$locked->id}:pay:v1",
                createdBy: $userId,
            )
                ->channel(PostingChannel::SYSTEM)
                ->source('hr_fuel_bill', $locked->id)
                ->description("Fuel reimbursement {$locked->bill_number} for {$locked->employee->name} ({$locked->total_liters}L {$locked->fuel_type})")
                ->auditSnapshot([
                    'bill_number' => $locked->bill_number,
                    'employee_id' => $locked->employee_id,
                    'fuel_type' => $locked->fuel_type,
                    'total_liters' => $locked->total_liters,
                    'total_amount_minor' => $locked->total_amount_minor,
                    'payout_channel' => $channel,
                    'reference' => $reference,
                ])
                ->debit(
                    SystemAccountTag::OPERATING_EXPENSE_DEFAULT,
                    $locked->total_amount_minor,
                    null,
                    null,
                    "Employee fuel expense {$locked->bill_number} ({$locked->employee->employee_code})"
                )
                ->credit(
                    $creditTag,
                    $locked->total_amount_minor,
                    null,
                    null,
                    "Fuel reimbursement paid via {$channel}".($reference ? " ({$reference})" : '')
                );

            $tx = $this->accounting->post($builder);

            $locked->update([
                'payout_channel' => $channel,
                'gl_transaction_id' => $tx->id,
                'status' => 'PAID',
                'approved_by' => $locked->approved_by ?? $userId,
                'approved_at' => $locked->approved_at ?? now(),
                'paid_by' => $userId,
                'paid_at' => now(),
            ]);

            return $locked->fresh($this->billRelations());
        });
    }

    public function billRelations(): array
    {
        return [
            'employee:id,employee_code,name,department_id,designation_id,designation',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'allowance:id,fuel_type,monthly_liters,vehicle_number,fuel_card_number',
            'payrollSession:id,code,name',
            'glTransaction.entries.account',
            'creator:id,name',
            'approver:id,name',
            'payer:id,name',
        ];
    }

    protected function nextBillNumber(int $companyId, int $year): string
    {
        $head = "FLB-{$year}-";
        $latest = HrFuelBill::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('bill_number', 'like', "{$head}%")
            ->orderByDesc('id')
            ->value('bill_number');
        $existingMax = ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) ? (int) $m[1] : 0;

        return \App\Support\Numbers::nextSequential('FLB', (string) $year, $head, 4, $existingMax, $companyId);
    }
}
