<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\{AccountClass, NormalBalance};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ChartOfAccount, LedgerEntry};

class FinancialStatementService
{
    public function trialBalance(?string $from = null, ?string $to = null, ?int $fiscalPeriodId = null, bool $excludeClosing = false): array
    {
        $aggregates = LedgerEntry::query()
            ->when($excludeClosing, fn ($q) => $q->whereHas('transaction', fn ($t) => $t->where('event_type', '!=', 'YEAR_END_CLOSING')))
            ->when($fiscalPeriodId, fn ($q, $id) => $q->where('fiscal_period_id', $id))
            ->when($from, fn ($q, $d) => $q->whereDate('posting_date', '>=', $d))
            ->when($to, fn ($q, $d) => $q->whereDate('posting_date', '<=', $d))
            ->selectRaw('account_id, SUM(debit_minor) as debit_minor, SUM(credit_minor) as credit_minor')
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        $accounts = ChartOfAccount::where('is_postable', true)
            ->orderBy('account_code')
            ->get();

        $totalDebit = 0;
        $totalCredit = 0;
        $rows = [];

        foreach ($accounts as $account) {
            $agg = $aggregates->get($account->id);
            $debit = (int) ($agg->debit_minor ?? 0);
            $credit = (int) ($agg->credit_minor ?? 0);
            if ($debit === 0 && $credit === 0) {
                continue;
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
            $net = $account->normal_balance === NormalBalance::DEBIT ? $debit - $credit : $credit - $debit;

            $rows[] = [
                'account_id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'account_class' => $account->account_class->value,
                'normal_balance' => $account->normal_balance->value,
                'debit_minor' => $debit,
                'credit_minor' => $credit,
                'net_minor' => $net,
                'debit' => Money::fromMinor($debit)->toDecimal(),
                'credit' => Money::fromMinor($credit)->toDecimal(),
                'net' => Money::fromMinor($net)->toDecimal(),
            ];
        }

        return [
            'rows' => $rows,
            'summary' => [
                'total_debit_minor' => $totalDebit,
                'total_credit_minor' => $totalCredit,
                'delta_minor' => $totalDebit - $totalCredit,
                'is_balanced' => $totalDebit === $totalCredit,
                'total_debit' => Money::fromMinor($totalDebit)->toDecimal(),
                'total_credit' => Money::fromMinor($totalCredit)->toDecimal(),
            ],
            'period' => ['from' => $from, 'to' => $to, 'fiscal_period_id' => $fiscalPeriodId],
        ];
    }

    public function accountLedger(
        ChartOfAccount $account,
        ?string $from = null,
        ?string $to = null,
        ?string $subledgerType = null,
        ?int $subledgerId = null,
    ): array {
        $openingMinor = 0;
        if ($from) {
            $prior = LedgerEntry::where('account_id', $account->id)
                ->when($subledgerType, fn ($q, $t) => $q->where('subledger_type', $t))
                ->when($subledgerId, fn ($q, $id) => $q->where('subledger_id', $id))
                ->whereDate('posting_date', '<', $from)
                ->selectRaw('COALESCE(SUM(debit_minor), 0) as d, COALESCE(SUM(credit_minor), 0) as c')
                ->first();
            $openingMinor = $account->normal_balance === NormalBalance::DEBIT
                ? (int) $prior->d - (int) $prior->c
                : (int) $prior->c - (int) $prior->d;
        }

        $entries = LedgerEntry::with('transaction:id,journal_number,event_type,description,source_document_type,source_document_id,reversal_of_transaction_id')
            ->where('account_id', $account->id)
            ->when($subledgerType, fn ($q, $t) => $q->where('subledger_type', $t))
            ->when($subledgerId, fn ($q, $id) => $q->where('subledger_id', $id))
            ->when($from, fn ($q, $d) => $q->whereDate('posting_date', '>=', $d))
            ->when($to, fn ($q, $d) => $q->whereDate('posting_date', '<=', $d))
            ->orderBy('posting_date')
            ->orderBy('id')
            ->get();

        $running = $openingMinor;
        $rows = $entries->map(function (LedgerEntry $entry) use ($account, &$running) {
            $delta = $account->normal_balance === NormalBalance::DEBIT
                ? $entry->debit_minor - $entry->credit_minor
                : $entry->credit_minor - $entry->debit_minor;
            $running += $delta;

            return [
                'id' => $entry->id,
                'posting_date' => $entry->posting_date->toDateString(),
                'journal_number' => $entry->transaction?->journal_number,
                'event_type' => $entry->transaction?->event_type,
                'entry_type' => $entry->entry_type->value,
                'debit_minor' => $entry->debit_minor,
                'credit_minor' => $entry->credit_minor,
                'running_balance_minor' => $running,
                'debit' => Money::fromMinor($entry->debit_minor)->toDecimal(),
                'credit' => Money::fromMinor($entry->credit_minor)->toDecimal(),
                'running_balance' => Money::fromMinor($running)->toDecimal(),
                'subledger_type' => $entry->subledger_type?->value,
                'subledger_id' => $entry->subledger_id,
                'memo' => $entry->memo,
            ];
        })->values();

        return [
            'account' => $account,
            'opening_balance_minor' => $openingMinor,
            'opening_balance' => Money::fromMinor($openingMinor)->toDecimal(),
            'closing_balance_minor' => $running,
            'closing_balance' => Money::fromMinor($running)->toDecimal(),
            'entries' => $rows,
        ];
    }

    public function incomeStatement(string $from, string $to): array
    {
        $tb = $this->trialBalance($from, $to, null, true);
        $rows = collect($tb['rows']);

        $revenue = $this->classNet($rows, AccountClass::REVENUE, NormalBalance::CREDIT);
        $cogs = $this->classNet($rows, AccountClass::COGS, NormalBalance::DEBIT);
        $expenses = $this->classNet($rows, AccountClass::EXPENSE, NormalBalance::DEBIT);
        $grossProfit = $revenue - $cogs;
        $netProfit = $grossProfit - $expenses;

        return [
            'period' => ['from' => $from, 'to' => $to],
            'revenue_accounts' => $rows->where('account_class', AccountClass::REVENUE->value)->values(),
            'cogs_accounts' => $rows->where('account_class', AccountClass::COGS->value)->values(),
            'expense_accounts' => $rows->where('account_class', AccountClass::EXPENSE->value)->values(),
            'summary' => [
                'revenue_minor' => $revenue,
                'cogs_minor' => $cogs,
                'gross_profit_minor' => $grossProfit,
                'operating_expenses_minor' => $expenses,
                'net_profit_minor' => $netProfit,
                'revenue' => Money::fromMinor($revenue)->toDecimal(),
                'cogs' => Money::fromMinor($cogs)->toDecimal(),
                'gross_profit' => Money::fromMinor($grossProfit)->toDecimal(),
                'operating_expenses' => Money::fromMinor($expenses)->toDecimal(),
                'net_profit' => Money::fromMinor($netProfit)->toDecimal(),
            ],
        ];
    }

    public function balanceSheet(string $asOf): array
    {
        $tb = $this->trialBalance(null, $asOf);
        $rows = collect($tb['rows']);

        $assets = $this->classNet($rows, AccountClass::ASSET, NormalBalance::DEBIT);
        $liabilities = $this->classNet($rows, AccountClass::LIABILITY, NormalBalance::CREDIT);
        $equity = $this->classNet($rows, AccountClass::EQUITY, NormalBalance::CREDIT);
        $currentEarnings = $this->classNet($rows, AccountClass::REVENUE, NormalBalance::CREDIT)
            - $this->classNet($rows, AccountClass::COGS, NormalBalance::DEBIT)
            - $this->classNet($rows, AccountClass::EXPENSE, NormalBalance::DEBIT);

        $totalLiabilitiesAndEquity = $liabilities + $equity + $currentEarnings;

        return [
            'as_of' => $asOf,
            'assets' => $rows->where('account_class', AccountClass::ASSET->value)->values(),
            'liabilities' => $rows->where('account_class', AccountClass::LIABILITY->value)->values(),
            'equity' => $rows->where('account_class', AccountClass::EQUITY->value)->values(),
            'summary' => [
                'total_assets_minor' => $assets,
                'total_liabilities_minor' => $liabilities,
                'total_equity_minor' => $equity,
                'current_earnings_minor' => $currentEarnings,
                'total_liabilities_and_equity_minor' => $totalLiabilitiesAndEquity,
                'is_balanced' => $assets === $totalLiabilitiesAndEquity,
                'total_assets' => Money::fromMinor($assets)->toDecimal(),
                'total_liabilities' => Money::fromMinor($liabilities)->toDecimal(),
                'total_equity' => Money::fromMinor($equity)->toDecimal(),
                'current_earnings' => Money::fromMinor($currentEarnings)->toDecimal(),
                'total_liabilities_and_equity' => Money::fromMinor($totalLiabilitiesAndEquity)->toDecimal(),
            ],
        ];
    }

    private function classNet($rows, AccountClass $class, NormalBalance $classNormal): int
    {
        return (int) $rows->where('account_class', $class->value)->sum(function (array $row) use ($classNormal) {
            return $classNormal === NormalBalance::DEBIT
                ? $row['debit_minor'] - $row['credit_minor']
                : $row['credit_minor'] - $row['debit_minor'];
        });
    }
}
