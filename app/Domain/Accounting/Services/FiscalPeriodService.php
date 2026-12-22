<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\FiscalPeriodStatus;
use App\Domain\Accounting\Exceptions\LockedFiscalPeriodException;
use App\Models\{FinancialYear, FiscalPeriod};
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FiscalPeriodService
{
    public function ensurePeriodsForYear(FinancialYear $year): Collection
    {
        $cursor = $year->start_date->copy()->startOfMonth();
        $end = $year->end_date->copy()->endOfMonth();
        $periods = collect();

        while ($cursor->lte($end)) {
            $periodStart = $cursor->copy()->startOfMonth();
            $periodEnd = $cursor->copy()->endOfMonth();
            $defaultStatus = $year->status === 'closed'
                ? FiscalPeriodStatus::LOCKED
                : FiscalPeriodStatus::OPEN;

            $period = FiscalPeriod::firstOrCreate(
                ['year' => $periodStart->year, 'month' => $periodStart->month],
                [
                    'financial_year_id' => $year->id,
                    'start_date' => $periodStart->toDateString(),
                    'end_date' => $periodEnd->toDateString(),
                    'status' => $defaultStatus,
                ]
            );
            $periods->push($period);
            $cursor->addMonth();
        }

        return $periods;
    }

    public function resolveForDate(string $postingDate, bool $lock = false): FiscalPeriod
    {
        $date = Carbon::parse($postingDate)->toDateString();

        $query = FiscalPeriod::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date);

        if ($lock) {
            $query->lockForUpdate();
        }

        $period = $query->first();
        if ($period) {
            return $period;
        }

        $year = FinancialYear::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->first();

        if (! $year) {
            throw new LockedFiscalPeriodException("No fiscal year or period covers posting date {$date}.");
        }

        $this->ensurePeriodsForYear($year);

        $retry = FiscalPeriod::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date);

        if ($lock) {
            $retry->lockForUpdate();
        }

        $resolved = $retry->first();
        if (! $resolved) {
            throw new LockedFiscalPeriodException("Unable to resolve fiscal period for posting date {$date}.");
        }

        return $resolved;
    }

    public function softClose(FiscalPeriod $period, int $userId): FiscalPeriod
    {
        return DB::transaction(function () use ($period, $userId) {
            $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($locked->status === FiscalPeriodStatus::LOCKED) {
                throw new LockedFiscalPeriodException("Fiscal period {$locked->year}-{$locked->month} is permanently LOCKED.");
            }
            $locked->update([
                'status' => FiscalPeriodStatus::SOFT_CLOSED,
                'soft_closed_by' => $userId,
                'soft_closed_at' => now(),
            ]);

            return $locked->fresh();
        });
    }

    public function reopen(FiscalPeriod $period): FiscalPeriod
    {
        return DB::transaction(function () use ($period) {
            $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($locked->status === FiscalPeriodStatus::LOCKED) {
                throw new LockedFiscalPeriodException("Fiscal period {$locked->year}-{$locked->month} is permanently LOCKED and cannot be reopened.");
            }
            $locked->update([
                'status' => FiscalPeriodStatus::OPEN,
            ]);

            return $locked->fresh();
        });
    }

    public function lock(FiscalPeriod $period, int $userId): FiscalPeriod
    {
        return DB::transaction(function () use ($period, $userId) {
            $locked = FiscalPeriod::query()->lockForUpdate()->findOrFail($period->id);
            $locked->update([
                'status' => FiscalPeriodStatus::LOCKED,
                'locked_by' => $userId,
                'locked_at' => now(),
            ]);

            return $locked->fresh();
        });
    }

    public function lockAllForFinancialYear(FinancialYear $year, int $userId): void
    {
        $this->ensurePeriodsForYear($year);
        FiscalPeriod::where('financial_year_id', $year->id)
            ->where('status', '!=', FiscalPeriodStatus::LOCKED->value)
            ->update([
                'status' => FiscalPeriodStatus::LOCKED->value,
                'locked_by' => $userId,
                'locked_at' => now(),
            ]);
    }
}
