<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ChartOfAccount, CompanyLedgerChain, EmployeeLoan, LedgerEntry, ReceivingOrderItem, Transaction};
use App\Tenancy\CompanyContext;

class LedgerReconciliationService
{
    public function reconcileActiveCompany(): array
    {
        $companyId = app(CompanyContext::class)->requireId();

        // 1. Global Zero-Sum Invariant
        $totals = LedgerEntry::query()
            ->selectRaw('COALESCE(SUM(debit_minor), 0) as d, COALESCE(SUM(credit_minor), 0) as c')
            ->first();
        $totalDebit = (int) $totals->d;
        $totalCredit = (int) $totals->c;
        $unbalancedTransactions = Transaction::query()
            ->whereColumn('total_debit_minor', '!=', 'total_credit_minor')
            ->count();

        // 2. GRNI Clearing Reconciliation (GL CR balance vs open uninvoiced ReceivingOrderItems)
        $grniAccount = ChartOfAccount::where('system_tag', SystemAccountTag::GRNI_CLEARING->value)->first();
        $glGrniCreditMinor = $grniAccount
            ? (int) LedgerEntry::where('account_id', $grniAccount->id)
                ->selectRaw('COALESCE(SUM(credit_minor) - SUM(debit_minor), 0) as net')
                ->value('net')
            : 0;

        $openGrnItems = ReceivingOrderItem::query()
            ->whereHas('receivingOrder', fn ($q) => $q->where('status', 'POSTED'))
            ->whereRaw('(received_qty - invoiced_qty - COALESCE(returned_qty, 0)) > 0')
            ->get();

        $expectedGrniMinor = 0;
        foreach ($openGrnItems as $item) {
            $openQty = max(0, round((float) $item->received_qty - (float) $item->invoiced_qty - (float) ($item->returned_qty ?? 0), 3));
            $expectedGrniMinor += Money::multiplyQuantityByUnitMinor($openQty, $item->po_unit_cost_minor)->minor;
        }
        $grniDelta = $glGrniCreditMinor - $expectedGrniMinor;

        // 3. Employee Loans Receivable 1:1 Control Reconciliation
        $loanAccount = ChartOfAccount::where('system_tag', SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE->value)->first();
        $glLoanDebitMinor = $loanAccount
            ? (int) LedgerEntry::where('account_id', $loanAccount->id)
                ->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')
                ->value('net')
            : 0;
        $expectedLoansMinor = (int) EmployeeLoan::where('status', 'ACTIVE')->sum('remaining_minor');
        $loanDelta = $glLoanDebitMinor - $expectedLoansMinor;

        // 4. Control Account Sub-Ledger Completeness
        $subledgerRequiredAccountIds = ChartOfAccount::whereNotNull('required_subledger_type')->pluck('id');
        $missingSubledgerLines = $subledgerRequiredAccountIds->isEmpty()
            ? 0
            : LedgerEntry::whereIn('account_id', $subledgerRequiredAccountIds)
                ->where(fn ($q) => $q->whereNull('subledger_type')->orWhereNull('subledger_id'))
                ->count();

        // 5. SHA-256 Hash Chain Integrity
        $chainBrokenAt = [];
        $expectedPrev = null;
        $lastTxId = null;
        $txCount = 0;

        foreach (Transaction::orderBy('id')->cursor() as $tx) {
            $txCount++;
            $expectedHash = hash('sha256', implode('|', [
                $expectedPrev ?? 'GENESIS',
                $companyId,
                $tx->journal_number,
                $tx->posting_date->toDateString(),
                $tx->total_debit_minor,
                $tx->payload_hash,
            ]));

            if ($tx->prev_hash !== $expectedPrev || $tx->entry_hash !== $expectedHash) {
                $chainBrokenAt[] = $tx->id;
            }
            $expectedPrev = $tx->entry_hash;
            $lastTxId = $tx->id;
        }

        $chainCursor = CompanyLedgerChain::find($companyId);
        $cursorValid = $txCount === 0
            || ($chainCursor && $chainCursor->last_transaction_id === $lastTxId && $chainCursor->last_entry_hash === $expectedPrev);

        $healthy = $totalDebit === $totalCredit
            && $unbalancedTransactions === 0
            && $grniDelta === 0
            && $loanDelta === 0
            && $missingSubledgerLines === 0
            && empty($chainBrokenAt)
            && $cursorValid;

        return [
            'healthy' => $healthy,
            'zero_sum' => [
                'total_debit_minor' => $totalDebit,
                'total_credit_minor' => $totalCredit,
                'delta_minor' => $totalDebit - $totalCredit,
                'unbalanced_transactions' => $unbalancedTransactions,
            ],
            'grni_reconciliation' => [
                'gl_grni_minor' => $glGrniCreditMinor,
                'open_receipts_minor' => $expectedGrniMinor,
                'delta_minor' => $grniDelta,
                'is_reconciled' => $grniDelta === 0,
            ],
            'employee_loans_reconciliation' => [
                'gl_loans_minor' => $glLoanDebitMinor,
                'subledger_remaining_minor' => $expectedLoansMinor,
                'delta_minor' => $loanDelta,
                'is_reconciled' => $loanDelta === 0,
            ],
            'control_subledger_missing_lines' => $missingSubledgerLines,
            'hash_chain' => [
                'transaction_count' => $txCount,
                'broken_transaction_ids' => $chainBrokenAt,
                'cursor_valid' => $cursorValid,
                'is_valid' => empty($chainBrokenAt) && $cursorValid,
            ],
        ];
    }
}
