<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{BankReconciliation, BankReconciliationItem, ChartOfAccount, LedgerEntry};
use App\Services\FinancialYearService;
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BankReconciliationService
{
    public function __construct(
        private readonly ChartOfAccountsService $coa,
        private readonly ActivityAuditService $audit,
    ) {}

    /**
     * List bank, cash & clearing accounts eligible for reconciliation along with live book balances.
     */
    public function accounts(): array
    {
        $this->coa->ensureSeededForActiveCompany();

        $tags = [
            SystemAccountTag::BANK_MAIN->value,
            SystemAccountTag::CASH_MAIN->value,
            SystemAccountTag::CARD_CLEARING->value,
            SystemAccountTag::OTHER_CLEARING->value,
        ];

        $accounts = ChartOfAccount::where('is_postable', true)
            ->where(function ($q) use ($tags) {
                $q->whereIn('system_tag', $tags)
                    ->orWhere('account_code', 'like', '1010%');
            })
            ->orderBy('account_code')
            ->get(['id', 'account_code', 'name', 'system_tag']);

        $balances = LedgerEntry::whereIn('account_id', $accounts->pluck('id'))
            ->selectRaw('account_id, COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')
            ->groupBy('account_id')
            ->pluck('net', 'account_id');

        $lastRecs = BankReconciliation::where('status', 'FINALIZED')
            ->whereIn('account_id', $accounts->pluck('id'))
            ->orderByDesc('statement_date')
            ->get()
            ->groupBy('account_id');

        return $accounts->map(function (ChartOfAccount $acc) use ($balances, $lastRecs) {
            $last = $lastRecs->get($acc->id)?->first();

            return [
                'id' => $acc->id,
                'account_code' => $acc->account_code,
                'name' => $acc->name,
                'system_tag' => $acc->system_tag,
                'book_balance_minor' => (int) ($balances[$acc->id] ?? 0),
                'last_reconciled_date' => $last?->statement_date?->toDateString(),
                'last_reconciled_balance_minor' => $last?->statement_closing_minor,
            ];
        })->values()->all();
    }

    /**
     * Load reconciliation workspace for an account up to a statement date.
     */
    public function workspace(int $accountId, string $statementDate): array
    {
        $this->coa->ensureSeededForActiveCompany();
        $account = ChartOfAccount::findOrFail($accountId);

        $entries = LedgerEntry::with('transaction:id,journal_number,event_type,description')
            ->where('account_id', $account->id)
            ->whereDate('posting_date', '<=', $statementDate)
            ->orderBy('posting_date')
            ->orderBy('id')
            ->get();

        $clearedItems = BankReconciliationItem::with('reconciliation:id,reconciliation_number,status,statement_date')
            ->whereIn('ledger_entry_id', $entries->pluck('id'))
            ->get()
            ->keyBy('ledger_entry_id');

        $draft = BankReconciliation::with('items')
            ->where('account_id', $account->id)
            ->where('status', 'DRAFT')
            ->orderByDesc('id')
            ->first();

        $bookBalanceMinor = 0;
        $priorFinalizedClearedMinor = 0;
        $rows = [];

        foreach ($entries as $e) {
            $net = (int) $e->debit_minor - (int) $e->credit_minor;
            $bookBalanceMinor += $net;

            $match = $clearedItems->get($e->id);
            $isFinalized = $match && $match->reconciliation?->status === 'FINALIZED';
            $isInDraft = $match && $draft && $match->bank_reconciliation_id === $draft->id;

            if ($isFinalized) {
                $priorFinalizedClearedMinor += $net;
                continue; // Previously finalized items are already reconciled
            }

            $rows[] = [
                'ledger_entry_id' => $e->id,
                'posting_date' => $e->posting_date->toDateString(),
                'journal_number' => $e->transaction?->journal_number ?? '-',
                'event_type' => $e->transaction?->event_type ?? '-',
                'description' => $e->memo ?: ($e->transaction?->description ?? '-'),
                'debit_minor' => (int) $e->debit_minor,
                'credit_minor' => (int) $e->credit_minor,
                'net_minor' => $net,
                'is_cleared' => (bool) $isInDraft,
            ];
        }

        $history = BankReconciliation::with(['creator:id,name', 'finalizer:id,name'])
            ->withCount('items')
            ->where('account_id', $account->id)
            ->orderByDesc('statement_date')
            ->orderByDesc('id')
            ->limit(24)
            ->get();

        return [
            'account' => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
            ],
            'statement_date' => $statementDate,
            'book_balance_minor' => $bookBalanceMinor,
            'prior_cleared_balance_minor' => $priorFinalizedClearedMinor,
            'draft' => $draft,
            'unreconciled_entries' => $rows,
            'history' => $history,
        ];
    }

    /**
     * Save or update a DRAFT reconciliation and its matched GL entries without mutating ledger_entries.
     */
    public function saveDraft(array $data, int $userId): BankReconciliation
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();

            $account = ChartOfAccount::findOrFail($data['account_id']);
            $statementDate = $data['statement_date'];
            $statementClosingMinor = isset($data['statement_closing_minor'])
                ? (int) $data['statement_closing_minor']
                : Money::fromDecimal((float) $data['statement_closing'])->minor;

            $draft = BankReconciliation::query()
                ->where('account_id', $account->id)
                ->where('status', 'DRAFT')
                ->lockForUpdate()
                ->first();

            if (! $draft) {
                $draft = BankReconciliation::create([
                    'account_id' => $account->id,
                    'reconciliation_number' => Numbers::next('BR', $statementDate),
                    'statement_date' => $statementDate,
                    'statement_closing_minor' => $statementClosingMinor,
                    'status' => 'DRAFT',
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $userId,
                ]);
            } else {
                $draft->update([
                    'statement_date' => $statementDate,
                    'statement_closing_minor' => $statementClosingMinor,
                    'notes' => $data['notes'] ?? $draft->notes,
                ]);
            }

            $selectedIds = collect($data['cleared_entry_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();

            // Verify selected entries belong to this account up to statement_date and are not finalized elsewhere
            if ($selectedIds->isNotEmpty()) {
                $validEntries = LedgerEntry::where('account_id', $account->id)
                    ->whereDate('posting_date', '<=', $statementDate)
                    ->whereIn('id', $selectedIds)
                    ->pluck('id');

                if ($validEntries->count() !== $selectedIds->count()) {
                    throw ValidationException::withMessages([
                        'cleared_entry_ids' => 'One or more selected entries do not belong to this account or fall after the statement date.',
                    ]);
                }

                $alreadyFinalized = BankReconciliationItem::whereIn('ledger_entry_id', $selectedIds)
                    ->where('bank_reconciliation_id', '!=', $draft->id)
                    ->exists();
                if ($alreadyFinalized) {
                    throw ValidationException::withMessages([
                        'cleared_entry_ids' => 'One or more selected entries are already reconciled in another statement.',
                    ]);
                }
            }

            // Replace draft cleared items cleanly
            $draft->items()->delete();
            foreach ($selectedIds as $entryId) {
                $draft->items()->create([
                    'ledger_entry_id' => $entryId,
                    'cleared_date' => $statementDate,
                    'cleared_by' => $userId,
                ]);
            }

            $this->recalculateTotals($draft);

            return $draft->fresh(['account:id,account_code,name', 'items', 'creator:id,name']);
        });
    }

    /**
     * Finalize a DRAFT reconciliation (strictly requires difference_minor === 0).
     */
    public function finalize(BankReconciliation $reconciliation, int $userId, ?string $ip = null): BankReconciliation
    {
        return DB::transaction(function () use ($reconciliation, $userId, $ip) {
            app(FinancialYearService::class)->lockActive();
            $locked = BankReconciliation::query()->with('account')->lockForUpdate()->findOrFail($reconciliation->id);

            if ($locked->status === 'FINALIZED') {
                throw ValidationException::withMessages(['status' => 'Bank reconciliation is already finalized.']);
            }

            $this->recalculateTotals($locked);
            $locked->refresh();

            if ($locked->difference_minor !== 0) {
                $diff = number_format($locked->difference_minor / 100, 2);
                throw ValidationException::withMessages([
                    'difference' => "Cannot finalize reconciliation while statement difference is non-zero ({$diff}). Match entries or post missing bank charges/receipts first.",
                ]);
            }

            $locked->update([
                'status' => 'FINALIZED',
                'finalized_by' => $userId,
                'finalized_at' => now(),
            ]);

            $this->audit->log(
                module: 'ACCOUNTING',
                action: 'BANK_RECONCILIATION_FINALIZED',
                description: "Finalized bank reconciliation {$locked->reconciliation_number} for {$locked->account?->name} as of {$locked->statement_date->toDateString()}",
                userId: $userId,
                subjectType: 'bank_reconciliation',
                subjectId: $locked->id,
                subjectLabel: $locked->reconciliation_number,
                ipAddress: $ip,
                metadata: [
                    'account_code' => $locked->account?->account_code,
                    'statement_closing_minor' => $locked->statement_closing_minor,
                    'book_balance_minor' => $locked->book_balance_minor,
                ],
            );

            return $locked->fresh(['account:id,account_code,name', 'items', 'finalizer:id,name']);
        });
    }

    private function recalculateTotals(BankReconciliation $rec): void
    {
        $allEntries = LedgerEntry::where('account_id', $rec->account_id)
            ->whereDate('posting_date', '<=', $rec->statement_date->toDateString())
            ->get(['id', 'debit_minor', 'credit_minor']);

        $clearedIds = BankReconciliationItem::whereIn('ledger_entry_id', $allEntries->pluck('id'))
            ->whereHas('reconciliation', fn ($q) => $q->where('id', $rec->id)->orWhere('status', 'FINALIZED'))
            ->pluck('ledger_entry_id')
            ->flip();

        $bookMinor = 0;
        $clearedMinor = 0;
        $unrecDeposits = 0;
        $unrecPayments = 0;

        foreach ($allEntries as $e) {
            $net = (int) $e->debit_minor - (int) $e->credit_minor;
            $bookMinor += $net;
            if (isset($clearedIds[$e->id])) {
                $clearedMinor += $net;
            } else {
                $unrecDeposits += (int) $e->debit_minor;
                $unrecPayments += (int) $e->credit_minor;
            }
        }

        $rec->update([
            'book_balance_minor' => $bookMinor,
            'cleared_balance_minor' => $clearedMinor,
            'unreconciled_deposits_minor' => $unrecDeposits,
            'unreconciled_payments_minor' => $unrecPayments,
            'difference_minor' => $rec->statement_closing_minor - $clearedMinor,
        ]);
    }
}
