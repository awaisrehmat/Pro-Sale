<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, FixedAsset, FixedAssetDepreciationLine, FixedAssetDepreciationRun, HrDepartment, HrLocation, Supplier};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Carbon\Carbon;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FixedAssetService
{
    public function __construct(
        private readonly AccountingPostingService $accounting,
    ) {}

    public function ensureAccounts(): void
    {
        ChartOfAccountsSeeder::seedForActiveCompany();
    }

    public function overview(array $filters = []): array
    {
        $assets = FixedAsset::with([
            'department:id,code,name',
            'location:id,name',
            'custodian:id,employee_code,name',
            'supplier:id,name',
            'acquisitionGlTransaction:id,journal_number',
            'disposalGlTransaction:id,journal_number',
        ])
            ->when(! empty($filters['category']), fn ($q) => $q->where('category', strtoupper((string) $filters['category'])))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', strtoupper((string) $filters['status'])))
            ->when(! empty($filters['method']), fn ($q) => $q->where('depreciation_method', strtoupper((string) $filters['method'])))
            ->when(! empty($filters['department_id']), fn ($q) => $q->where('department_id', (int) $filters['department_id']))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $s = '%'.trim((string) $filters['search']).'%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $s)
                    ->orWhere('asset_code', 'like', $s)
                    ->orWhere('serial_number', 'like', $s));
            })
            ->latest('id')
            ->get();

        $runs = FixedAssetDepreciationRun::currentFinancialYear()
            ->with([
                'glTransaction:id,journal_number',
                'creator:id,name',
                'lines.asset:id,asset_code,name,category',
            ])
            ->latest('period_year')
            ->latest('period_month')
            ->latest('id')
            ->get();

        $all = FixedAsset::all(['status', 'acquisition_cost_minor', 'accumulated_depreciation_minor', 'net_book_value_minor', 'disposal_gain_loss_minor']);
        $activePool = $all->whereIn('status', ['ACTIVE', 'FULLY_DEPRECIATED']);
        $disposedPool = $all->where('status', 'DISPOSED');

        return [
            'summary' => [
                'active_count' => $activePool->count(),
                'total_cost_minor' => (int) $activePool->sum('acquisition_cost_minor'),
                'total_accumulated_dep_minor' => (int) $activePool->sum('accumulated_depreciation_minor'),
                'total_nbv_minor' => (int) $activePool->sum('net_book_value_minor'),
                'disposed_count' => $disposedPool->count(),
                'net_disposal_gain_loss_minor' => (int) $disposedPool->sum('disposal_gain_loss_minor'),
                'runs_posted' => $runs->where('status', 'POSTED')->count(),
            ],
            'assets' => $assets,
            'runs' => $runs,
            'lookups' => [
                'departments' => HrDepartment::orderBy('name')->get(['id', 'code', 'name']),
                'locations' => HrLocation::orderBy('name')->get(['id', 'name']),
                'employees' => Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->orderBy('name')->get(['id', 'employee_code', 'name', 'department_id']),
                'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            ],
        ];
    }

    /**
     * Capitalize & register a new Fixed Asset with atomic balanced GL acquisition entry.
     */
    public function registerAsset(array $data, int $userId): FixedAsset
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->ensureAccounts();

            $costMinor = Money::fromDecimal($data['acquisition_cost'])->minor;
            $salvageMinor = isset($data['salvage_value']) ? Money::fromDecimal($data['salvage_value'])->minor : 0;
            $openingAccumMinor = isset($data['opening_accumulated_depreciation'])
                ? Money::fromDecimal($data['opening_accumulated_depreciation'])->minor
                : 0;

            if ($costMinor <= 0) {
                throw ValidationException::withMessages(['acquisition_cost' => 'Acquisition cost must be positive.']);
            }
            if ($salvageMinor >= $costMinor) {
                throw ValidationException::withMessages(['salvage_value' => 'Salvage value must be less than acquisition cost.']);
            }
            if ($openingAccumMinor > ($costMinor - $salvageMinor)) {
                throw ValidationException::withMessages(['opening_accumulated_depreciation' => 'Opening accumulated depreciation cannot exceed depreciable cost.']);
            }

            $funding = strtolower((string) ($data['funding_source'] ?? 'bank_transfer'));
            if ($funding === 'vendor_credit' && empty($data['supplier_id'])) {
                throw ValidationException::withMessages(['supplier_id' => 'Supplier is required when capitalizing an asset on Vendor Credit (AP).']);
            }

            $method = strtoupper((string) ($data['depreciation_method'] ?? 'STRAIGHT_LINE'));
            $lifeMonths = max(1, (int) ($data['useful_life_months'] ?? 60));
            $annualRate = isset($data['annual_rate_percent']) && (float) $data['annual_rate_percent'] > 0
                ? (float) $data['annual_rate_percent']
                : round(1200 / $lifeMonths, 2);

            $acqDate = (string) $data['acquisition_date'];
            $inServiceDate = (string) ($data['in_service_date'] ?? $acqDate);
            $nbvMinor = $costMinor - $openingAccumMinor;
            if ($openingAccumMinor > 0 && $funding !== 'opening_balance') {
                throw ValidationException::withMessages([
                    'opening_accumulated_depreciation' => 'Opening accumulated depreciation is only permitted when funding source is Opening Balance (historical capitalization).',
                ]);
            }

            $status = $nbvMinor <= $salvageMinor ? 'FULLY_DEPRECIATED' : 'ACTIVE';

            $asset = FixedAsset::create([
                'asset_code' => ! empty($data['asset_code'])
                    ? strtoupper(trim((string) $data['asset_code']))
                    : Numbers::next('FA', $acqDate),
                'name' => trim((string) $data['name']),
                'category' => strtoupper((string) ($data['category'] ?? 'OFFICE_EQUIPMENT')),
                'serial_number' => $data['serial_number'] ?? null,
                'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : null,
                'location_id' => ! empty($data['location_id']) ? (int) $data['location_id'] : null,
                'custodian_employee_id' => ! empty($data['custodian_employee_id']) ? (int) $data['custodian_employee_id'] : null,
                'supplier_id' => ! empty($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                'acquisition_date' => $acqDate,
                'in_service_date' => $inServiceDate,
                'funding_source' => $funding,
                'acquisition_cost_minor' => $costMinor,
                'salvage_value_minor' => $salvageMinor,
                'useful_life_months' => $lifeMonths,
                'depreciation_method' => $method,
                'annual_rate_percent' => $annualRate,
                'accumulated_depreciation_minor' => $openingAccumMinor,
                'net_book_value_minor' => $nbvMinor,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            // Balanced GL Capitalization Journal
            $builder = JournalEntryBuilder::forEvent(
                eventType: 'FIXED_ASSET_CAPITALIZED',
                postingDate: $acqDate,
                idempotencyKey: "fixed_asset:{$asset->id}:capitalize:v1",
                createdBy: $userId,
            )
                ->channel(PostingChannel::SYSTEM)
                ->source('fixed_asset', $asset->id)
                ->description("Fixed asset capitalization {$asset->asset_code}: {$asset->name}")
                ->auditSnapshot([
                    'asset_code' => $asset->asset_code,
                    'category' => $asset->category,
                    'funding_source' => $funding,
                    'cost_minor' => $costMinor,
                    'opening_accum_dep_minor' => $openingAccumMinor,
                ])
                ->debit(
                    SystemAccountTag::FIXED_ASSET_COST,
                    $costMinor,
                    null,
                    null,
                    "Capitalize {$asset->asset_code} ({$asset->name})"
                );

            if ($funding === 'opening_balance') {
                $netOpeningEquity = $costMinor - $openingAccumMinor;
                if ($netOpeningEquity > 0) {
                    $builder->credit(
                        SystemAccountTag::OPENING_EQUITY,
                        $netOpeningEquity,
                        null,
                        null,
                        "Opening net book value of {$asset->asset_code}"
                    );
                }
                if ($openingAccumMinor > 0) {
                    $builder->credit(
                        SystemAccountTag::ACCUMULATED_DEPRECIATION,
                        $openingAccumMinor,
                        null,
                        null,
                        "Opening accumulated depreciation ({$asset->asset_code})"
                    );
                }
            } elseif ($funding === 'vendor_credit') {
                $builder->credit(
                    SystemAccountTag::AP_CONTROL,
                    $costMinor,
                    SubledgerType::VENDOR,
                    (int) $asset->supplier_id,
                    "Vendor credit for fixed asset {$asset->asset_code}"
                );
            } else {
                $builder->credit(
                    SystemAccountTag::forPaymentMethod($funding),
                    $costMinor,
                    null,
                    null,
                    "Payment for fixed asset {$asset->asset_code}"
                );
            }

            $tx = $this->accounting->post($builder);
            $asset->update(['acquisition_gl_transaction_id' => $tx->id]);

            return $asset->fresh(['department:id,code,name', 'location:id,name', 'custodian:id,employee_code,name', 'supplier:id,name', 'acquisitionGlTransaction:id,journal_number']);
        });
    }

    /**
     * Calculate monthly depreciation preview for every eligible active asset without posting yet.
     */
    public function previewMonthlyDepreciation(int $year, int $month): array
    {
        $periodEnd = Carbon::createFromDate($year, $month, 1)->endOfMonth()->toDateString();

        $alreadyDepreciatedIds = FixedAssetDepreciationLine::where('period_year', $year)
            ->where('period_month', $month)
            ->where('status', 'POSTED')
            ->pluck('fixed_asset_id')
            ->all();

        $eligible = FixedAsset::where('status', 'ACTIVE')
            ->whereDate('in_service_date', '<=', $periodEnd)
            ->whereNotIn('id', $alreadyDepreciatedIds)
            ->orderBy('asset_code')
            ->get();

        $lines = [];
        $totalMinor = 0;

        foreach ($eligible as $asset) {
            $depMinor = $this->computeMonthlyChargeMinor($asset);
            if ($depMinor <= 0) {
                continue;
            }
            $totalMinor += $depMinor;
            $lines[] = [
                'fixed_asset_id' => $asset->id,
                'asset_code' => $asset->asset_code,
                'name' => $asset->name,
                'category' => $asset->category,
                'method' => $asset->depreciation_method,
                'annual_rate_percent' => $asset->annual_rate_percent,
                'opening_nbv_minor' => $asset->net_book_value_minor,
                'depreciation_minor' => $depMinor,
                'closing_nbv_minor' => $asset->net_book_value_minor - $depMinor,
                'accumulated_after_minor' => $asset->accumulated_depreciation_minor + $depMinor,
            ];
        }

        return [
            'period_year' => $year,
            'period_month' => $month,
            'assets_count' => count($lines),
            'total_depreciation_minor' => $totalMinor,
            'lines' => $lines,
        ];
    }

    /**
     * Execute & post monthly depreciation batch atomically to General Ledger:
     * DR Depreciation Expense (6030-01-001) / CR Accumulated Depreciation (1500-02-001).
     */
    public function runMonthlyDepreciation(int $year, int $month, string $postingDate, int $userId, ?string $notes = null): FixedAssetDepreciationRun
    {
        return DB::transaction(function () use ($year, $month, $postingDate, $userId, $notes) {
            app(FinancialYearService::class)->lockActive();
            $this->ensureAccounts();

            $preview = $this->previewMonthlyDepreciation($year, $month);
            if ($preview['assets_count'] === 0 || $preview['total_depreciation_minor'] <= 0) {
                throw ValidationException::withMessages([
                    'period_month' => sprintf('No eligible active assets remain to depreciate for %04d-%02d.', $year, $month),
                ]);
            }

            $run = FixedAssetDepreciationRun::create([
                'run_number' => Numbers::next('DEP', $postingDate),
                'period_year' => $year,
                'period_month' => $month,
                'posting_date' => $postingDate,
                'assets_count' => $preview['assets_count'],
                'total_depreciation_minor' => $preview['total_depreciation_minor'],
                'status' => 'POSTED',
                'notes' => $notes,
                'created_by' => $userId,
            ]);

            $actualCount = 0;
            $actualTotalMinor = 0;

            foreach ($preview['lines'] as $row) {
                /** @var FixedAsset $asset */
                $asset = FixedAsset::query()->lockForUpdate()->findOrFail($row['fixed_asset_id']);
                $depMinor = $this->computeMonthlyChargeMinor($asset);
                if ($depMinor <= 0) {
                    continue;
                }
                $newAccum = $asset->accumulated_depreciation_minor + $depMinor;
                $newNbv = max($asset->salvage_value_minor, $asset->acquisition_cost_minor - $newAccum);

                $run->lines()->create([
                    'fixed_asset_id' => $asset->id,
                    'period_year' => $year,
                    'period_month' => $month,
                    'method' => $asset->depreciation_method,
                    'opening_nbv_minor' => $asset->net_book_value_minor,
                    'depreciation_minor' => $depMinor,
                    'closing_nbv_minor' => $newNbv,
                    'accumulated_after_minor' => $newAccum,
                    'status' => 'POSTED',
                ]);

                $asset->update([
                    'accumulated_depreciation_minor' => $newAccum,
                    'net_book_value_minor' => $newNbv,
                    'last_depreciated_at' => $postingDate,
                    'status' => $newNbv <= $asset->salvage_value_minor ? 'FULLY_DEPRECIATED' : 'ACTIVE',
                ]);

                $actualCount++;
                $actualTotalMinor += $depMinor;
            }

            if ($actualCount === 0 || $actualTotalMinor <= 0) {
                throw ValidationException::withMessages([
                    'period_month' => sprintf('No eligible active assets remain to depreciate for %04d-%02d.', $year, $month),
                ]);
            }

            $run->update([
                'assets_count' => $actualCount,
                'total_depreciation_minor' => $actualTotalMinor,
            ]);

            $periodLabel = sprintf('%04d-%02d', $year, $month);
            $builder = JournalEntryBuilder::forEvent(
                eventType: 'FIXED_ASSET_DEPRECIATION',
                postingDate: $postingDate,
                idempotencyKey: "fixed_asset_dep_run:{$run->id}:post:v1",
                createdBy: $userId,
            )
                ->channel(PostingChannel::SYSTEM)
                ->source('fixed_asset_depreciation_run', $run->id)
                ->description("Monthly fixed asset depreciation {$run->run_number} ({$periodLabel}) — {$run->assets_count} asset(s)")
                ->auditSnapshot([
                    'run_number' => $run->run_number,
                    'period' => $periodLabel,
                    'assets_count' => $run->assets_count,
                    'total_depreciation_minor' => $run->total_depreciation_minor,
                ])
                ->debit(
                    SystemAccountTag::DEPRECIATION_EXPENSE,
                    $run->total_depreciation_minor,
                    null,
                    null,
                    "Monthly depreciation expense ({$periodLabel})"
                )
                ->credit(
                    SystemAccountTag::ACCUMULATED_DEPRECIATION,
                    $run->total_depreciation_minor,
                    null,
                    null,
                    "Accumulated depreciation charge ({$periodLabel})"
                );

            $tx = $this->accounting->post($builder);
            $run->update(['gl_transaction_id' => $tx->id]);

            return $run->fresh(['lines.asset:id,asset_code,name', 'glTransaction:id,journal_number', 'creator:id,name']);
        });
    }

    /**
     * Reverse a posted monthly depreciation run (mirror GL reversal + restore asset NBV/Accumulated Depreciation).
     */
    public function reverseDepreciationRun(FixedAssetDepreciationRun $run, string $reason, int $userId): FixedAssetDepreciationRun
    {
        return DB::transaction(function () use ($run, $reason, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $locked = FixedAssetDepreciationRun::query()->with('lines')->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== 'POSTED') {
                throw ValidationException::withMessages(['status' => 'Only a POSTED depreciation run can be reversed.']);
            }

            foreach ($locked->lines as $line) {
                $asset = FixedAsset::query()->lockForUpdate()->findOrFail($line->fixed_asset_id);
                if ($asset->status === 'DISPOSED') {
                    throw ValidationException::withMessages(['status' => "Cannot reverse run: asset {$asset->asset_code} has already been disposed."]);
                }
                $restoredAccum = max(0, $asset->accumulated_depreciation_minor - $line->depreciation_minor);
                $restoredNbv = min($asset->acquisition_cost_minor, $asset->acquisition_cost_minor - $restoredAccum);
                $asset->update([
                    'accumulated_depreciation_minor' => $restoredAccum,
                    'net_book_value_minor' => $restoredNbv,
                    'status' => $restoredNbv > $asset->salvage_value_minor ? 'ACTIVE' : 'FULLY_DEPRECIATED',
                ]);
                $line->update(['status' => 'REVERSED']);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);

            if ($locked->gl_transaction_id) {
                $this->accounting->reverseTransaction($locked->gl_transaction_id, $reason, $userId, $reversalDate);
            }

            $locked->update(['status' => 'REVERSED']);

            return $locked->fresh(['lines.asset', 'glTransaction']);
        });
    }

    /**
     * Retire / Dispose / Sell a Fixed Asset with exact IFRS zero-sum Gain/Loss GL derecognition.
     */
    public function disposeAsset(FixedAsset $asset, array $data, int $userId): FixedAsset
    {
        return DB::transaction(function () use ($asset, $data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $this->ensureAccounts();

            $locked = FixedAsset::query()->lockForUpdate()->findOrFail($asset->id);
            if ($locked->status === 'DISPOSED') {
                throw ValidationException::withMessages(['status' => "Asset {$locked->asset_code} is already disposed."]);
            }

            $disposalType = strtoupper((string) ($data['disposal_type'] ?? 'SOLD'));
            $disposalDate = (string) $data['disposal_date'];
            $proceedsMinor = isset($data['sale_proceeds']) ? Money::fromDecimal($data['sale_proceeds'])->minor : 0;
            if ($disposalType !== 'SOLD') {
                $proceedsMinor = 0;
            }
            $payMethod = (string) ($data['payment_method'] ?? 'bank_transfer');

            $costMinor = (int) $locked->acquisition_cost_minor;
            $accumMinor = (int) $locked->accumulated_depreciation_minor;
            $nbvMinor = $costMinor - $accumMinor;
            $gainLossMinor = $proceedsMinor - $nbvMinor; // >0 Gain, <0 Loss

            $builder = JournalEntryBuilder::forEvent(
                eventType: 'FIXED_ASSET_DISPOSED',
                postingDate: $disposalDate,
                idempotencyKey: "fixed_asset:{$locked->id}:dispose:v1",
                createdBy: $userId,
            )
                ->channel(PostingChannel::SYSTEM)
                ->source('fixed_asset', $locked->id)
                ->description("Fixed asset {$disposalType} {$locked->asset_code} ({$locked->name})")
                ->auditSnapshot([
                    'asset_code' => $locked->asset_code,
                    'disposal_type' => $disposalType,
                    'cost_minor' => $costMinor,
                    'accumulated_dep_minor' => $accumMinor,
                    'nbv_minor' => $nbvMinor,
                    'proceeds_minor' => $proceedsMinor,
                    'gain_loss_minor' => $gainLossMinor,
                ]);

            if ($proceedsMinor > 0) {
                $builder->debit(
                    SystemAccountTag::forPaymentMethod($payMethod),
                    $proceedsMinor,
                    null,
                    null,
                    "Sale proceeds for {$locked->asset_code}"
                );
            }

            if ($accumMinor > 0) {
                $builder->debit(
                    SystemAccountTag::ACCUMULATED_DEPRECIATION,
                    $accumMinor,
                    null,
                    null,
                    "Derecognize accumulated depreciation ({$locked->asset_code})"
                );
            }

            if ($gainLossMinor < 0) {
                $builder->debit(
                    SystemAccountTag::ASSET_DISPOSAL_LOSS,
                    abs($gainLossMinor),
                    null,
                    null,
                    "Loss on disposal of {$locked->asset_code}"
                );
            }

            $builder->credit(
                SystemAccountTag::FIXED_ASSET_COST,
                $costMinor,
                null,
                null,
                "Derecognize fixed asset cost ({$locked->asset_code})"
            );

            if ($gainLossMinor > 0) {
                $builder->credit(
                    SystemAccountTag::ASSET_DISPOSAL_GAIN,
                    $gainLossMinor,
                    null,
                    null,
                    "Gain on disposal of {$locked->asset_code}"
                );
            }

            $tx = $this->accounting->post($builder);

            $locked->update([
                'status' => 'DISPOSED',
                'net_book_value_minor' => 0,
                'disposal_type' => $disposalType,
                'disposal_date' => $disposalDate,
                'disposal_proceeds_minor' => $proceedsMinor,
                'disposal_gain_loss_minor' => $gainLossMinor,
                'disposal_payment_method' => $proceedsMinor > 0 ? $payMethod : null,
                'disposal_gl_transaction_id' => $tx->id,
                'disposal_notes' => $data['disposal_notes'] ?? null,
            ]);

            return $locked->fresh(['department', 'location', 'custodian', 'disposalGlTransaction:id,journal_number']);
        });
    }

    public function computeMonthlyChargeMinor(FixedAsset $asset): int
    {
        $remainingDepreciable = max(0, (int) $asset->net_book_value_minor - (int) $asset->salvage_value_minor);
        if ($remainingDepreciable <= 0) {
            return 0;
        }

        if ($asset->depreciation_method === 'DECLINING_BALANCE') {
            $rate = max(0.01, (float) $asset->annual_rate_percent);
            $monthly = (int) round(($asset->net_book_value_minor * ($rate / 100)) / 12);
        } else {
            // STRAIGHT_LINE
            $depreciableBase = max(0, (int) $asset->acquisition_cost_minor - (int) $asset->salvage_value_minor);
            $life = max(1, (int) $asset->useful_life_months);
            $monthly = (int) round($depreciableBase / $life);
        }

        return min($remainingDepreciable, max(0, $monthly));
    }
}
