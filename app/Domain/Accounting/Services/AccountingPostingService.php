<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\DTO\{JournalEntryBuilder, JournalLine};
use App\Domain\Accounting\Enums\{FiscalPeriodStatus, PostingChannel};
use App\Domain\Accounting\Exceptions\{
    ControlAccountViolationException,
    IdempotencyConflictException,
    ImmutableLedgerException,
    LockedFiscalPeriodException,
    UnbalancedJournalException,
};
use App\Models\{ChartOfAccount, CompanyLedgerChain, LedgerEntry, Transaction};
use App\Support\Numbers;
use App\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AccountingPostingService
{
    public function __construct(
        private readonly FiscalPeriodService $fiscalPeriods,
        private readonly LedgerWriteGuard $writeGuard,
    ) {}

    /**
     * Atomically validate and commit a balanced double-entry journal transaction.
     */
    public function post(JournalEntryBuilder $builder): Transaction
    {
        if ($builder->idempotencyKey === '') {
            throw new InvalidArgumentException('An idempotency key is required for every journal posting.');
        }

        $lines = $builder->lines();
        if (count($lines) < 2) {
            throw new UnbalancedJournalException(
                $builder->totalDebitMinor(),
                $builder->totalCreditMinor(),
                'A double-entry journal must contain at least 2 lines.'
            );
        }

        $totalDebit = $builder->totalDebitMinor();
        $totalCredit = $builder->totalCreditMinor();
        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw new UnbalancedJournalException($totalDebit, $totalCredit);
        }

        $companyId = app(CompanyContext::class)->requireId();
        $payloadHash = $builder->payloadHash();

        return DB::transaction(function () use ($builder, $lines, $totalDebit, $totalCredit, $companyId, $payloadHash) {
            // Lock Step 1: Lock fiscal period row so it cannot be concurrently locked mid-posting
            $period = $this->fiscalPeriods->resolveForDate($builder->postingDate, lock: true);

            if ($period->status === FiscalPeriodStatus::LOCKED) {
                throw new LockedFiscalPeriodException(
                    "Fiscal period {$period->year}-".str_pad((string) $period->month, 2, '0', STR_PAD_LEFT).' is LOCKED.'
                );
            }

            if ($period->status === FiscalPeriodStatus::SOFT_CLOSED && ! $builder->allowsSoftClosed()) {
                throw new LockedFiscalPeriodException(
                    "Fiscal period {$period->year}-".str_pad((string) $period->month, 2, '0', STR_PAD_LEFT).' is SOFT_CLOSED; adjusting permission is required.'
                );
            }

            // Lock Step 2: Check idempotency key (deterministic retry vs conflict detection)
            $existing = Transaction::query()
                ->where('idempotency_key', $builder->idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->payload_hash !== $payloadHash) {
                    throw new IdempotencyConflictException(
                        "Idempotency key '{$builder->idempotencyKey}' was already committed with a different payload."
                    );
                }

                return $existing->load('entries.account', 'fiscalPeriod');
            }

            // Validate every account against tenant COA, postable flag, control-account policy, and sub-ledger rules
            $accountIds = array_values(array_unique(array_map(fn (JournalLine $l) => $l->accountId, $lines)));
            $accounts = ChartOfAccount::whereIn('id', $accountIds)->get()->keyBy('id');

            foreach ($lines as $index => $line) {
                /** @var ChartOfAccount|null $account */
                $account = $accounts->get($line->accountId);
                if (! $account) {
                    throw new ControlAccountViolationException(
                        "Account ID {$line->accountId} on line ".($index + 1).' does not belong to the active company.'
                    );
                }
                if (! $account->is_active) {
                    throw new ControlAccountViolationException(
                        "Account {$account->account_code} ({$account->name}) is inactive and cannot receive postings."
                    );
                }
                if (! $account->is_postable) {
                    throw new ControlAccountViolationException(
                        "Account {$account->account_code} ({$account->name}) is a summary header account and is not postable."
                    );
                }
                if ($builder->postingChannel() === PostingChannel::MANUAL && $account->is_control_account) {
                    throw new ControlAccountViolationException(
                        "Direct manual posting to control account {$account->account_code} ({$account->name}) is forbidden."
                    );
                }
                if ($account->required_subledger_type !== null) {
                    if ($line->subledgerType !== $account->required_subledger_type || ! $line->subledgerId) {
                        throw new ControlAccountViolationException(
                            "Control account {$account->account_code} ({$account->name}) requires subledger_type={$account->required_subledger_type->value} with a valid subledger_id."
                        );
                    }
                }
            }

            // Lock Step 3: Sequential journal number
            $journalNumber = Numbers::next('JV', $builder->postingDate);

            // Lock Step 4: O(1) company hash-chain cursor lock
            CompanyLedgerChain::query()->insertOrIgnore([
                'company_id' => $companyId,
                'last_transaction_id' => null,
                'last_entry_hash' => null,
                'sequence_no' => 0,
                'updated_at' => now(),
            ]);

            $chain = CompanyLedgerChain::query()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->firstOrFail();

            $prevHash = $chain->last_entry_hash;
            $entryHash = hash('sha256', implode('|', [
                $prevHash ?? 'GENESIS',
                $companyId,
                $journalNumber,
                $builder->postingDate,
                $totalDebit,
                $payloadHash,
            ]));

            $snapshot = array_merge($builder->auditSnapshotData(), [
                'journal_number' => $journalNumber,
                'line_count' => count($lines),
                'total_debit_minor' => $totalDebit,
                'total_credit_minor' => $totalCredit,
                'period' => sprintf('%04d-%02d', $period->year, $period->month),
            ]);

            $now = now();

            $transaction = $this->writeGuard->withinEngine(function () use (
                $builder,
                $lines,
                $period,
                $journalNumber,
                $payloadHash,
                $totalDebit,
                $totalCredit,
                $snapshot,
                $prevHash,
                $entryHash,
                $now,
            ) {
                $tx = Transaction::create([
                    'financial_year_id' => $period->financial_year_id,
                    'fiscal_period_id' => $period->id,
                    'journal_number' => $journalNumber,
                    'posting_date' => $builder->postingDate,
                    'event_type' => $builder->eventType,
                    'posting_channel' => $builder->postingChannel(),
                    'idempotency_key' => $builder->idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'source_document_type' => $builder->sourceDocumentType(),
                    'source_document_id' => $builder->sourceDocumentId(),
                    'reversal_of_transaction_id' => $builder->reversalOfTransactionId(),
                    'currency_code' => $builder->currencyCode(),
                    'total_debit_minor' => $totalDebit,
                    'total_credit_minor' => $totalCredit,
                    'description' => $builder->descriptionText(),
                    'reversal_reason' => $builder->reversalReasonText(),
                    'created_by' => $builder->createdBy,
                    'approved_by' => $builder->approvedById(),
                    'audit_snapshot' => $snapshot,
                    'prev_hash' => $prevHash,
                    'entry_hash' => $entryHash,
                    'legacy_transaction_id' => $builder->getLegacyTransactionId(),
                    'posted_at' => $now,
                    'created_at' => $now,
                ]);

                foreach ($lines as $idx => $line) {
                    LedgerEntry::create([
                        'transaction_id' => $tx->id,
                        'fiscal_period_id' => $period->id,
                        'line_no' => $idx + 1,
                        'posting_date' => $builder->postingDate,
                        'account_id' => $line->accountId,
                        'entry_type' => $line->entryType,
                        'debit_minor' => $line->debitMinor(),
                        'credit_minor' => $line->creditMinor(),
                        'subledger_type' => $line->subledgerType,
                        'subledger_id' => $line->subledgerId,
                        'memo' => $line->memo,
                        'created_at' => $now,
                    ]);
                }

                return $tx;
            });

            $chain->update([
                'last_transaction_id' => $transaction->id,
                'last_entry_hash' => $entryHash,
                'sequence_no' => $chain->sequence_no + 1,
                'updated_at' => $now,
            ]);

            return $transaction->load('entries.account', 'fiscalPeriod');
        });
    }

    /**
     * Reverse a posted transaction by creating an equal-and-opposite immutable mirror transaction.
     */
    public function reverseTransaction(
        int $transactionId,
        string $reason,
        int $actorId,
        ?string $reversalDate = null,
        bool $allowSoftClosed = false,
    ): Transaction {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('A reversal reason is required.');
        }

        return DB::transaction(function () use ($transactionId, $trimmedReason, $actorId, $reversalDate, $allowSoftClosed) {
            $original = Transaction::query()
                ->with('entries')
                ->lockForUpdate()
                ->findOrFail($transactionId);

            if ($original->reversal_of_transaction_id !== null) {
                throw new ImmutableLedgerException(
                    "Transaction {$original->journal_number} is itself a reversal and cannot be reversed."
                );
            }

            if (Transaction::where('reversal_of_transaction_id', $original->id)->exists()) {
                throw new ImmutableLedgerException(
                    "Transaction {$original->journal_number} has already been reversed."
                );
            }

            $effectiveDate = $reversalDate ?: $original->posting_date->toDateString();

            $builder = JournalEntryBuilder::forEvent(
                eventType: 'REVERSAL',
                postingDate: $effectiveDate,
                idempotencyKey: "reversal:{$original->id}:v1",
                createdBy: $actorId,
            )
                ->reversalOf($original->id, $trimmedReason)
                ->currency($original->currency_code)
                ->description("Reversal of {$original->journal_number}: {$trimmedReason}")
                ->allowSoftClosed($allowSoftClosed)
                ->auditSnapshot([
                    'reversed_journal_number' => $original->journal_number,
                    'reversed_transaction_id' => $original->id,
                    'reversed_event_type' => $original->event_type,
                    'reason' => $trimmedReason,
                ]);

            if ($original->source_document_type && $original->source_document_id) {
                $builder->source($original->source_document_type, $original->source_document_id);
            }

            foreach ($original->entries as $entry) {
                $amountMinor = $entry->entry_type->value === 'D' ? $entry->debit_minor : $entry->credit_minor;
                $originalLine = new JournalLine(
                    accountId: $entry->account_id,
                    entryType: $entry->entry_type,
                    amountMinor: $amountMinor,
                    subledgerType: $entry->subledger_type,
                    subledgerId: $entry->subledger_id,
                    memo: $entry->memo,
                );
                $builder->addLine($originalLine->mirrored());
            }

            return $this->post($builder);
        });
    }
}
