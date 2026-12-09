<?php

namespace App\Console\Commands;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Services\{
    AccountingPostingService,
    ChartOfAccountsService,
    FiscalPeriodService,
    LedgerReconciliationService,
    PostingRuleEngine,
};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ChartOfAccount, Company, Expense, FinancialYear, Payment, Purchase, Sale, StockAdjustment, User};
use App\Tenancy\CompanyContext;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MigrateV2LedgerCommand extends Command
{
    protected $signature = 'erp:migrate-v2-ledger
        {--source=prosale-v1 : Source mode: prosale-v1 or legacy-db}
        {--connection=legacy_mysql : Database connection for legacy-db mode}
        {--company= : Specific company code to migrate (defaults to all active companies)}
        {--mapping= : Optional JSON file mapping legacy account codes to v2 account codes}
        {--dry-run : Validate and report without committing ledger entries}
        {--allow-suspense : Route unbalanced legacy batch deltas to MIGRATION_SUSPENSE}
        {--report= : Optional output path to save a JSON audit report}';

    protected $description = 'Validate, map, and idempotently migrate historical v1 or legacy ledger data into ERP v2.0 double-entry GL.';

    public function __construct(
        private readonly AccountingPostingService $accounting,
        private readonly PostingRuleEngine $rules,
        private readonly ChartOfAccountsService $coa,
        private readonly FiscalPeriodService $periods,
        private readonly LedgerReconciliationService $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $source = (string) $this->option('source');
        if (! in_array($source, ['prosale-v1', 'legacy-db'], true)) {
            $this->error("Invalid --source '{$source}'. Expected 'prosale-v1' or 'legacy-db'.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $allowSuspense = (bool) $this->option('allow-suspense');
        $customMapping = $this->loadMappingFile($this->option('mapping'));

        $companiesQuery = Company::where('is_active', true)->orderBy('id');
        if ($code = $this->option('company')) {
            $companiesQuery->where('code', $code);
        }
        $companies = $companiesQuery->get();

        if ($companies->isEmpty()) {
            $this->error('No matching active companies found.');

            return self::FAILURE;
        }

        $actorId = (int) (User::where('is_group_admin', true)->value('id') ?? User::value('id') ?? 0);
        if ($actorId <= 0) {
            $this->error('No user found to attribute migration entries. Seed an administrator first.');

            return self::FAILURE;
        }

        $context = app(CompanyContext::class);
        $originalCompany = $context->company();
        $overallReport = [
            'source' => $source,
            'dry_run' => $dryRun,
            'allow_suspense' => $allowSuspense,
            'ran_at' => now()->toIso8601String(),
            'companies' => [],
        ];
        $hasFlaggedIssues = false;

        try {
            foreach ($companies as $company) {
                $context->set($company);
                $this->coa->ensureSeededForActiveCompany();

                $this->info(($dryRun ? '[DRY-RUN] ' : '')."Migrating company {$company->code} ({$company->name}) via {$source}...");

                $companyReport = $source === 'prosale-v1'
                    ? $this->migrateProSaleV1($actorId, $dryRun)
                    : $this->migrateLegacyDatabase((string) $this->option('connection'), $customMapping, $actorId, $dryRun, $allowSuspense);

                if (! $dryRun) {
                    $companyReport['reconciliation'] = $this->reconciler->reconcileActiveCompany();
                }

                if (! empty($companyReport['unbalanced_batches']) || ! empty($companyReport['unmapped_accounts']) || ! empty($companyReport['invalid_entries'])) {
                    $hasFlaggedIssues = true;
                }

                $overallReport['companies'][$company->code] = $companyReport;
                $this->renderCompanySummary($company->code, $companyReport);
            }
        } finally {
            if ($originalCompany) {
                $context->set($originalCompany);
            } else {
                $context->clear();
            }
        }

        if ($reportPath = $this->option('report')) {
            $dir = dirname($reportPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($reportPath, json_encode($overallReport, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $this->info("Audit report written to {$reportPath}");
        }

        if ($hasFlaggedIssues) {
            $this->warn('Migration completed with flagged historical anomalies. Review unbalanced/unmapped items before locking periods.');

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Dry-run passed with zero anomalies.' : 'ERP v2.0 ledger migration completed cleanly.');

        return self::SUCCESS;
    }

    private function migrateProSaleV1(int $actorId, bool $dryRun): array
    {
        $stats = [
            'migrated' => 0,
            'skipped_already_linked' => 0,
            'unbalanced_batches' => [],
            'unmapped_accounts' => [],
            'invalid_entries' => [],
        ];

        // 1. Completed Purchases missing GL transaction
        foreach (Purchase::where('status', 'completed')->whereNull('gl_transaction_id')->orderBy('purchase_date')->orderBy('id')->cursor() as $purchase) {
            $totalMinor = Money::fromDecimal((float) $purchase->grand_total)->minor;
            if ($totalMinor <= 0) {
                continue;
            }
            if (! $dryRun) {
                $this->ensureFiscalPeriodForDate($purchase->purchase_date->toDateString());
                $tx = $this->accounting->post(
                    $this->rules->buildFromRule(
                        ruleCode: 'PROC_DIRECT_PURCHASE',
                        amounts: ['grand_total' => $totalMinor],
                        context: [
                            'channel' => PostingChannel::MIGRATION,
                            'supplier_id' => $purchase->supplier_id,
                            'source_document_type' => 'purchase',
                            'source_document_id' => $purchase->id,
                            'description' => "Backfilled purchase {$purchase->purchase_number}",
                        ],
                        postingDate: $purchase->purchase_date->toDateString(),
                        idempotencyKey: "purchase:{$purchase->id}:v1",
                        createdBy: $purchase->created_by ?: $actorId,
                    )
                );
                $purchase->update(['gl_transaction_id' => $tx->id]);
            }
            $stats['migrated']++;
        }

        // 2. Completed Sales missing GL transaction
        foreach (Sale::with('items')->where('status', 'completed')->whereNull('gl_transaction_id')->orderBy('sale_date')->orderBy('id')->cursor() as $sale) {
            $subtotalMinor = Money::fromDecimal((float) $sale->subtotal)->minor;
            $discountMinor = Money::fromDecimal((float) $sale->discount)->minor;
            $taxMinor = Money::fromDecimal((float) $sale->tax)->minor;
            $grandMinor = Money::fromDecimal((float) $sale->grand_total)->minor;
            $cogsMinor = 0;
            foreach ($sale->items as $item) {
                $cogsMinor += Money::multiplyQuantityByUnitMinor((float) $item->quantity, Money::fromDecimal((float) $item->unit_cost)->minor)->minor;
            }
            if ($grandMinor <= 0 && $cogsMinor <= 0) {
                continue;
            }
            if (! $dryRun) {
                $this->ensureFiscalPeriodForDate($sale->sale_date->toDateString());
                $tx = $this->accounting->post(
                    $this->rules->buildFromRule(
                        ruleCode: 'SALES_INVOICE_POST',
                        amounts: [
                            'grand_total' => $grandMinor,
                            'discount' => $discountMinor,
                            'subtotal' => $subtotalMinor,
                            'tax' => $taxMinor,
                            'cogs' => $cogsMinor,
                        ],
                        context: [
                            'channel' => PostingChannel::MIGRATION,
                            'customer_id' => $sale->customer_id,
                            'source_document_type' => 'sale',
                            'source_document_id' => $sale->id,
                            'description' => "Backfilled sale {$sale->sale_number}",
                        ],
                        postingDate: $sale->sale_date->toDateString(),
                        idempotencyKey: "sale:{$sale->id}:v1",
                        createdBy: $sale->created_by ?: $actorId,
                    )
                );
                $sale->update(['gl_transaction_id' => $tx->id]);
            }
            $stats['migrated']++;
        }

        // 3. Posted Expenses missing GL transaction
        foreach (Expense::with('category', 'payment')->where('status', 'posted')->whereNull('gl_transaction_id')->orderBy('expense_date')->orderBy('id')->cursor() as $expense) {
            $amountMinor = Money::fromDecimal((float) $expense->amount)->minor;
            if ($amountMinor <= 0) {
                continue;
            }
            if (! $dryRun) {
                $this->ensureFiscalPeriodForDate($expense->expense_date->toDateString());
                $tx = $this->accounting->post(
                    $this->rules->buildFromRule(
                        ruleCode: 'EXPENSE_POST',
                        amounts: ['amount' => $amountMinor],
                        context: [
                            'channel' => PostingChannel::MIGRATION,
                            'payment_method' => $expense->payment_method,
                            'expense_account_id' => $expense->category?->account_id,
                            'source_document_type' => 'expense',
                            'source_document_id' => $expense->id,
                            'description' => "Backfilled expense {$expense->expense_number}",
                        ],
                        postingDate: $expense->expense_date->toDateString(),
                        idempotencyKey: "expense:{$expense->id}:v1",
                        createdBy: $expense->created_by ?: $actorId,
                    )
                );
                $expense->update(['gl_transaction_id' => $tx->id]);
                if ($expense->payment) {
                    $expense->payment->update(['gl_transaction_id' => $tx->id]);
                }
            }
            $stats['migrated']++;
        }

        // 4. Non-reversed Supplier & Customer Payments missing GL transaction
        foreach (Payment::where('is_reversed', false)->whereIn('payment_type', ['supplier_payment', 'customer_payment'])->whereNull('gl_transaction_id')->orderBy('payment_date')->orderBy('id')->cursor() as $payment) {
            $amountMinor = Money::fromDecimal((float) $payment->amount)->minor;
            if ($amountMinor <= 0) {
                continue;
            }
            $isSupplier = $payment->payment_type === 'supplier_payment';
            if (! $dryRun) {
                $this->ensureFiscalPeriodForDate($payment->payment_date->toDateString());
                $tx = $this->accounting->post(
                    $this->rules->buildFromRule(
                        ruleCode: $isSupplier ? 'PROC_VENDOR_PAYMENT' : 'SALES_RECEIPT_POST',
                        amounts: ['amount' => $amountMinor],
                        context: [
                            'channel' => PostingChannel::MIGRATION,
                            'supplier_id' => $payment->supplier_id,
                            'customer_id' => $payment->customer_id,
                            'payment_method' => $payment->payment_method,
                            'source_document_type' => 'payment',
                            'source_document_id' => $payment->id,
                            'description' => "Backfilled voucher {$payment->payment_number}",
                        ],
                        postingDate: $payment->payment_date->toDateString(),
                        idempotencyKey: "payment:{$payment->id}:v1",
                        createdBy: $payment->created_by ?: $actorId,
                    )
                );
                $payment->update(['gl_transaction_id' => $tx->id]);
            }
            $stats['migrated']++;
        }

        // 5. Stock Adjustments missing GL transaction
        foreach (StockAdjustment::whereNull('gl_transaction_id')->orderBy('adjustment_date')->orderBy('id')->cursor() as $adj) {
            $product = \App\Models\Product::find($adj->product_id);
            $valueMinor = $product ? Money::multiplyQuantityByUnitMinor((float) $adj->quantity, Money::fromDecimal((float) $product->average_cost)->minor)->minor : 0;
            if ($valueMinor <= 0) {
                continue;
            }
            if (! $dryRun) {
                $this->ensureFiscalPeriodForDate($adj->adjustment_date->toDateString());
                $tx = $this->accounting->post(
                    $this->rules->buildFromRule(
                        ruleCode: $adj->adjustment_type === 'increase' ? 'STOCK_ADJUST_IN' : 'STOCK_ADJUST_OUT',
                        amounts: ['adjustment_value' => $valueMinor],
                        context: [
                            'channel' => PostingChannel::MIGRATION,
                            'source_document_type' => 'stock_adjustment',
                            'source_document_id' => $adj->id,
                            'description' => "Backfilled stock adjustment #{$adj->id}",
                        ],
                        postingDate: $adj->adjustment_date->toDateString(),
                        idempotencyKey: "stock_adjustment:{$adj->id}:v1",
                        createdBy: $adj->created_by ?: $actorId,
                    )
                );
                $adj->update(['gl_transaction_id' => $tx->id]);
            }
            $stats['migrated']++;
        }

        return $stats;
    }

    private function migrateLegacyDatabase(string $connectionName, array $customMapping, int $actorId, bool $dryRun, bool $allowSuspense): array
    {
        $conn = DB::connection($connectionName);
        $txTable = $conn->getSchemaBuilder()->hasTable('legacy_transactions') ? 'legacy_transactions' : 'transactions';
        $entriesTable = $conn->getSchemaBuilder()->hasTable('Ledger_Entries')
            ? 'Ledger_Entries'
            : ($conn->getSchemaBuilder()->hasTable('legacy_ledger_entries') ? 'legacy_ledger_entries' : 'ledger_entries');

        $accountsByLegacy = ChartOfAccount::whereNotNull('legacy_account_code')->get()->keyBy('legacy_account_code');
        $accountsByCode = ChartOfAccount::all()->keyBy('account_code');
        $suspenseAccount = ChartOfAccount::byTag(SystemAccountTag::MIGRATION_SUSPENSE);

        $stats = [
            'migrated' => 0,
            'suspense_adjusted' => 0,
            'unbalanced_batches' => [],
            'unmapped_accounts' => [],
            'invalid_entries' => [],
        ];

        $legacyTransactions = $conn->table($txTable)->orderBy('id')->get();
        $allEntries = $conn->table($entriesTable)->orderBy('id')->get()->groupBy(fn ($row) => $row->transaction_id ?? $row->TransactionId);

        foreach ($legacyTransactions as $legacyTx) {
            $txId = (int) $legacyTx->id;
            $postingDate = Carbon::parse($legacyTx->posting_date ?? $legacyTx->date ?? $legacyTx->created_at ?? now())->toDateString();
            $rows = $allEntries->get($txId, collect());

            if ($rows->isEmpty()) {
                $stats['invalid_entries'][] = ['legacy_transaction_id' => $txId, 'reason' => 'Transaction has zero ledger lines.'];
                continue;
            }

            $debitSum = 0;
            $creditSum = 0;
            $parsedLines = [];
            $batchInvalid = false;

            foreach ($rows as $row) {
                $entryType = strtoupper(trim((string) ($row->EntryType ?? $row->entry_type ?? '')));
                if (! in_array($entryType, ['D', 'C'], true)) {
                    $stats['invalid_entries'][] = [
                        'legacy_transaction_id' => $txId,
                        'legacy_entry_id' => $row->id ?? null,
                        'reason' => "Invalid EntryType '{$entryType}'.",
                    ];
                    $batchInvalid = true;
                    continue;
                }

                $legacyCode = trim((string) ($row->account_code ?? $row->AccountCode ?? ''));
                $mappedCode = $customMapping[$legacyCode] ?? null;
                $account = ($mappedCode ? $accountsByCode->get($mappedCode) : null)
                    ?? $accountsByLegacy->get($legacyCode)
                    ?? $accountsByCode->get($legacyCode);

                if (! $account || ! $account->is_postable) {
                    $stats['unmapped_accounts'][$legacyCode] = ($stats['unmapped_accounts'][$legacyCode] ?? 0) + 1;
                    $batchInvalid = true;
                    continue;
                }

                $rawAmount = $row->amount ?? $row->Amount ?? ($entryType === 'D' ? ($row->debit ?? $row->Debit ?? 0) : ($row->credit ?? $row->Credit ?? 0));
                $amountMinor = Money::fromDecimal((string) $rawAmount)->minor;
                if ($amountMinor <= 0) {
                    $stats['invalid_entries'][] = [
                        'legacy_transaction_id' => $txId,
                        'legacy_entry_id' => $row->id ?? null,
                        'reason' => "Non-positive amount '{$rawAmount}'.",
                    ];
                    $batchInvalid = true;
                    continue;
                }

                if ($entryType === 'D') {
                    $debitSum += $amountMinor;
                } else {
                    $creditSum += $amountMinor;
                }

                $subTypeRaw = strtoupper(trim((string) ($row->subledger_type ?? $row->SubledgerType ?? '')));
                $subType = $subTypeRaw !== '' ? SubledgerType::tryFrom($subTypeRaw) : null;
                $subId = isset($row->subledger_id) || isset($row->SubledgerId)
                    ? (int) ($row->subledger_id ?? $row->SubledgerId)
                    : null;

                $parsedLines[] = [
                    'account' => $account,
                    'entry_type' => $entryType,
                    'amount_minor' => $amountMinor,
                    'subledger_type' => $subType,
                    'subledger_id' => $subId ?: null,
                    'memo' => $row->memo ?? $row->Memo ?? $row->description ?? null,
                ];
            }

            if ($batchInvalid) {
                continue;
            }

            $delta = $debitSum - $creditSum;
            if ($delta !== 0) {
                if (! $allowSuspense) {
                    $stats['unbalanced_batches'][] = [
                        'legacy_transaction_id' => $txId,
                        'posting_date' => $postingDate,
                        'debit_minor' => $debitSum,
                        'credit_minor' => $creditSum,
                        'delta_minor' => $delta,
                    ];
                    continue;
                }

                // Finance-approved suspense balancing line
                $parsedLines[] = [
                    'account' => $suspenseAccount,
                    'entry_type' => $delta > 0 ? 'C' : 'D',
                    'amount_minor' => abs($delta),
                    'subledger_type' => null,
                    'subledger_id' => null,
                    'memo' => "Legacy migration suspense plug for TX #{$txId} (delta {$delta} minor)",
                ];
                $stats['suspense_adjusted']++;
            }

            if (! $dryRun) {
                $this->ensureFiscalPeriodForDate($postingDate);

                $builder = JournalEntryBuilder::forEvent(
                    eventType: 'LEGACY_MIGRATION',
                    postingDate: $postingDate,
                    idempotencyKey: "legacy_tx:{$txId}:v1",
                    createdBy: $actorId,
                )
                    ->channel(PostingChannel::MIGRATION)
                    ->legacyTransactionId($txId)
                    ->description((string) ($legacyTx->description ?? "Migrated legacy transaction #{$txId}"))
                    ->auditSnapshot([
                        'legacy_transaction_id' => $txId,
                        'original_delta_minor' => $delta,
                        'suspense_plugged' => $delta !== 0,
                    ]);

                foreach ($parsedLines as $line) {
                    if ($line['entry_type'] === 'D') {
                        $builder->debit($line['account'], $line['amount_minor'], $line['subledger_type'], $line['subledger_id'], $line['memo']);
                    } else {
                        $builder->credit($line['account'], $line['amount_minor'], $line['subledger_type'], $line['subledger_id'], $line['memo']);
                    }
                }

                $this->accounting->post($builder);
            }

            $stats['migrated']++;
        }

        return $stats;
    }

    private function ensureFiscalPeriodForDate(string $postingDate): void
    {
        $date = Carbon::parse($postingDate);
        $year = FinancialYear::whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->first();

        if (! $year) {
            $startYear = $date->month >= 7 ? $date->year : $date->year - 1;
            $start = Carbon::create($startYear, 7, 1)->startOfDay();
            $end = $start->copy()->addYear()->subDay();
            $year = FinancialYear::firstOrCreate(
                ['name' => $startYear.'-'.($startYear + 1)],
                ['start_date' => $start, 'end_date' => $end, 'status' => 'active']
            );
        }

        $this->periods->ensurePeriodsForYear($year);
    }

    private function loadMappingFile(?string $path): array
    {
        if (! $path) {
            return [];
        }
        if (! is_file($path)) {
            throw new \RuntimeException("Mapping file not found: {$path}");
        }

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function renderCompanySummary(string $companyCode, array $report): void
    {
        $this->table(
            ['Company', 'Migrated', 'Unbalanced Flagged', 'Unmapped Accounts', 'Invalid Entries', 'Suspense Plugs'],
            [[
                $companyCode,
                $report['migrated'] ?? 0,
                count($report['unbalanced_batches'] ?? []),
                count($report['unmapped_accounts'] ?? []),
                count($report['invalid_entries'] ?? []),
                $report['suspense_adjusted'] ?? 0,
            ]]
        );
    }
}
