<?php

namespace Tests\Feature;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{FiscalPeriodStatus, PostingChannel, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\Exceptions\{
    ControlAccountViolationException,
    DirectLedgerWriteForbiddenException,
    IdempotencyConflictException,
    ImmutableLedgerException,
    LockedFiscalPeriodException,
    UnbalancedJournalException,
};
use App\Domain\Accounting\Services\{AccountingPostingService, FiscalPeriodService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ChartOfAccount, Company, CompanyLedgerChain, FinancialYear, Group, LedgerEntry, Supplier, Transaction, User};
use App\Tenancy\CompanyContext;
use Database\Seeders\{ChartOfAccountsSeeder, PostingRulesSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingEngineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private FinancialYear $year;

    private Supplier $supplier;

    private AccountingPostingService $engine;

    private FiscalPeriodService $periods;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'Engine Group', 'code' => 'ENG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Engine Co', 'code' => 'ENGCO']);
        $this->user = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->user->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);

        $this->year = FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);

        ChartOfAccountsSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany();

        $this->supplier = Supplier::create(['name' => 'Acme Supply', 'opening_balance' => 0, 'is_active' => true]);
        $this->engine = app(AccountingPostingService::class);
        $this->periods = app(FiscalPeriodService::class);
    }

    public function test_direct_model_inserts_into_transactions_and_ledger_entries_are_forbidden(): void
    {
        $period = $this->periods->resolveForDate('2026-07-15');

        $this->expectException(DirectLedgerWriteForbiddenException::class);
        Transaction::create([
            'financial_year_id' => $this->year->id,
            'fiscal_period_id' => $period->id,
            'journal_number' => 'JV_BYPASS-001',
            'posting_date' => '2026-07-15',
            'event_type' => 'BYPASS',
            'posting_channel' => PostingChannel::SYSTEM,
            'idempotency_key' => 'bypass:1',
            'payload_hash' => str_repeat('a', 64),
            'total_debit_minor' => 1000,
            'total_credit_minor' => 1000,
            'created_by' => $this->user->id,
            'entry_hash' => str_repeat('b', 64),
            'posted_at' => now(),
        ]);
    }

    public function test_zero_sum_invariant_rejects_unbalanced_journal_atomically(): void
    {
        $builder = JournalEntryBuilder::forEvent('MANUAL_JOURNAL', '2026-07-15', 'manual:unbalanced:1', $this->user->id)
            ->channel(PostingChannel::MANUAL)
            ->debit(SystemAccountTag::OPERATING_EXPENSE_DEFAULT, Money::fromDecimal('100.00'))
            ->credit(SystemAccountTag::CASH_MAIN, Money::fromDecimal('99.99'));

        try {
            $this->engine->post($builder);
            $this->fail('Expected UnbalancedJournalException.');
        } catch (UnbalancedJournalException $e) {
            $this->assertSame(10000, $e->debitMinor);
            $this->assertSame(9999, $e->creditMinor);
        }

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_control_account_and_subledger_rules_are_enforced(): void
    {
        // Manual posting to AP_CONTROL must be rejected
        $manualControl = JournalEntryBuilder::forEvent('MANUAL_JOURNAL', '2026-07-15', 'manual:ctrl:1', $this->user->id)
            ->channel(PostingChannel::MANUAL)
            ->debit(SystemAccountTag::OPERATING_EXPENSE_DEFAULT, 5000)
            ->credit(SystemAccountTag::AP_CONTROL, 5000, SubledgerType::VENDOR, $this->supplier->id);

        try {
            $this->engine->post($manualControl);
            $this->fail('Expected ControlAccountViolationException for manual posting to control account.');
        } catch (ControlAccountViolationException $e) {
            $this->assertStringContainsString('control account', strtolower($e->getMessage()));
        }

        // System posting to AP_CONTROL without VENDOR subledger_id must also be rejected
        $missingSubledger = JournalEntryBuilder::forEvent('VENDOR_BILL', '2026-07-15', 'sys:nosub:1', $this->user->id)
            ->channel(PostingChannel::SYSTEM)
            ->debit(SystemAccountTag::INVENTORY_ASSET, 5000)
            ->credit(SystemAccountTag::AP_CONTROL, 5000);

        $this->expectException(ControlAccountViolationException::class);
        $this->engine->post($missingSubledger);
    }

    public function test_idempotency_returns_same_transaction_on_retry_and_blocks_conflicting_payload(): void
    {
        $build = fn (int $amount) => JournalEntryBuilder::forEvent('EXPENSE_POSTED', '2026-07-15', 'expense:42:v1', $this->user->id)
            ->debit(SystemAccountTag::OPERATING_EXPENSE_DEFAULT, $amount)
            ->credit(SystemAccountTag::CASH_MAIN, $amount);

        $first = $this->engine->post($build(25000));
        $retry = $this->engine->post($build(25000));

        $this->assertSame($first->id, $retry->id);
        $this->assertSame(1, Transaction::count());
        $this->assertSame(2, LedgerEntry::count());

        // Same key with mutated amount must raise conflict
        $this->expectException(IdempotencyConflictException::class);
        $this->engine->post($build(26000));
    }

    public function test_immutability_and_reversal_mechanics_with_hash_chain(): void
    {
        $tx1 = $this->engine->post(
            JournalEntryBuilder::forEvent('VENDOR_PAYMENT_POSTED', '2026-07-16', 'pay:1:v1', $this->user->id)
                ->source('payment', 1)
                ->debit(SystemAccountTag::AP_CONTROL, 15000, SubledgerType::VENDOR, $this->supplier->id, 'Settle bill')
                ->credit(SystemAccountTag::BANK_MAIN, 15000, null, null, 'Bank transfer')
        );

        $this->assertFalse($tx1->is_reversed);
        $this->assertNull($tx1->prev_hash);
        $this->assertSame(64, strlen($tx1->entry_hash));

        // Eloquent update & delete blocked by observers
        try {
            $tx1->update(['description' => 'Edited']);
            $this->fail('Expected ImmutableLedgerException on update.');
        } catch (ImmutableLedgerException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        try {
            $tx1->entries->first()->delete();
            $this->fail('Expected ImmutableLedgerException on entry delete.');
        } catch (ImmutableLedgerException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Reverse transaction creates equal-and-opposite mirror entry linked via reversal_of_transaction_id
        $reversal = $this->engine->reverseTransaction($tx1->id, 'Entered wrong vendor', $this->user->id);

        $this->assertSame($tx1->id, $reversal->reversal_of_transaction_id);
        $this->assertSame($tx1->entry_hash, $reversal->prev_hash);
        $this->assertTrue($tx1->fresh()->is_reversed);

        // Net balance on AP_CONTROL for supplier is now 0
        $apAccount = ChartOfAccount::byTag(SystemAccountTag::AP_CONTROL);
        $netAp = LedgerEntry::where('account_id', $apAccount->id)
            ->where('subledger_type', SubledgerType::VENDOR->value)
            ->where('subledger_id', $this->supplier->id)
            ->selectRaw('SUM(debit_minor) - SUM(credit_minor) as net')
            ->value('net');
        $this->assertSame(0, (int) $netAp);

        // Company ledger chain cursor advanced to sequence 2
        $chain = CompanyLedgerChain::find($this->company->id);
        $this->assertSame(2, $chain->sequence_no);
        $this->assertSame($reversal->entry_hash, $chain->last_entry_hash);

        // Double reversal is blocked
        $this->expectException(ImmutableLedgerException::class);
        $this->engine->reverseTransaction($tx1->id, 'Second reversal attempt', $this->user->id);
    }

    public function test_fiscal_period_soft_close_and_lock_guards(): void
    {
        $period = $this->periods->resolveForDate('2026-07-20');
        $this->periods->softClose($period, $this->user->id);

        $normalBuilder = JournalEntryBuilder::forEvent('MANUAL_JOURNAL', '2026-07-20', 'fp:soft:1', $this->user->id)
            ->channel(PostingChannel::MANUAL)
            ->debit(SystemAccountTag::OPERATING_EXPENSE_DEFAULT, 1000)
            ->credit(SystemAccountTag::CASH_MAIN, 1000);

        // Normal posting rejected in SOFT_CLOSED
        try {
            $this->engine->post($normalBuilder);
            $this->fail('Expected LockedFiscalPeriodException on SOFT_CLOSED.');
        } catch (LockedFiscalPeriodException $e) {
            $this->assertStringContainsString('SOFT_CLOSED', $e->getMessage());
        }

        // Privileged adjusting posting succeeds in SOFT_CLOSED
        $adjusted = $this->engine->post($normalBuilder->allowSoftClosed(true));
        $this->assertSame(1000, $adjusted->total_debit_minor);

        // Reopen from SOFT_CLOSED works, then LOCK permanently blocks even allowSoftClosed
        $this->periods->reopen($period);
        $this->assertSame(FiscalPeriodStatus::OPEN, $period->fresh()->status);

        $this->periods->lock($period, $this->user->id);
        $this->assertSame(FiscalPeriodStatus::LOCKED, $period->fresh()->status);

        $lockedBuilder = JournalEntryBuilder::forEvent('MANUAL_JOURNAL', '2026-07-21', 'fp:locked:1', $this->user->id)
            ->channel(PostingChannel::MANUAL)
            ->allowSoftClosed(true)
            ->debit(SystemAccountTag::OPERATING_EXPENSE_DEFAULT, 1000)
            ->credit(SystemAccountTag::CASH_MAIN, 1000);

        $this->expectException(LockedFiscalPeriodException::class);
        $this->engine->post($lockedBuilder);
    }

    public function test_posting_rule_engine_builds_and_posts_balanced_entry(): void
    {
        $rules = app(PostingRuleEngine::class);

        $builder = $rules->buildFromRule(
            ruleCode: 'PROC_GOODS_RECEIPT',
            amounts: ['inventory_cost' => Money::fromDecimal('1250.50')],
            context: [
                'supplier_id' => $this->supplier->id,
                'source_document_type' => 'receiving_order',
                'source_document_id' => 99,
            ],
            postingDate: '2026-07-18',
            idempotencyKey: 'receiving_order:99:v1',
            createdBy: $this->user->id,
        );

        $tx = $this->engine->post($builder);

        $this->assertSame(125050, $tx->total_debit_minor);
        $this->assertSame(125050, $tx->total_credit_minor);
        $this->assertSame('GOODS_RECEIPT_POSTED', $tx->event_type);
        $this->assertCount(2, $tx->entries);
    }
}
