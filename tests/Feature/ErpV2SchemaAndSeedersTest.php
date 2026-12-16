<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\{FiscalPeriodStatus, SubledgerType, SystemAccountTag};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{ChartOfAccount, Company, FinancialYear, FiscalPeriod, Group, PostingRule, User};
use App\Tenancy\CompanyContext;
use Database\Seeders\{ChartOfAccountsSeeder, PostingRulesSeeder};
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ErpV2SchemaAndSeedersTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private FinancialYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'V2 Group', 'code' => 'V2']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'V2 Company', 'code' => 'V2CO']);
        $this->user = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->user->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);

        $this->year = FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
    }

    public function test_coa_and_posting_rules_seeders_are_hierarchical_and_idempotent(): void
    {
        ChartOfAccountsSeeder::seedForActiveCompany();
        ChartOfAccountsSeeder::seedForActiveCompany(); // Idempotent rerun

        PostingRulesSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany(); // Idempotent rerun

        // 6 roots + 18 groups + 21 leaf accounts = 45 accounts
        $this->assertSame(45, ChartOfAccount::count());
        $this->assertSame(6, ChartOfAccount::whereNull('parent_id')->count());

        $ap = ChartOfAccount::byTag(SystemAccountTag::AP_CONTROL);
        $this->assertSame('2010-01-001', $ap->account_code);
        $this->assertTrue($ap->is_control_account);
        $this->assertTrue($ap->is_postable);
        $this->assertSame(SubledgerType::VENDOR, $ap->required_subledger_type);
        $this->assertSame(3, $ap->level);
        $this->assertStringStartsWith('/', $ap->path);
        $this->assertStringEndsWith('/'.$ap->id.'/', $ap->path);

        $grni = ChartOfAccount::byTag(SystemAccountTag::GRNI_CLEARING);
        $this->assertTrue($grni->is_control_account);
        $this->assertSame(SubledgerType::VENDOR, $grni->required_subledger_type);

        $this->assertSame(12, PostingRule::count());
        $this->assertGreaterThanOrEqual(5, PostingRule::where('rule_code', 'PROC_VENDOR_INVOICE')->firstOrFail()->lines()->count());
    }

    public function test_money_value_object_prevents_floating_point_drift(): void
    {
        $a = Money::fromDecimal('0.10');
        $b = Money::fromDecimal('0.20');
        $sum = $a->add($b);

        $this->assertSame(30, $sum->minor);
        $this->assertSame('0.30', $sum->toDecimal());

        $line = Money::multiplyQuantityByUnitMinor('3.333', 1005); // 3.333 * 10.05 = 33.49665 -> 3350 minor
        $this->assertSame(3350, $line->minor);
        $this->assertSame('33.50', $line->toDecimal());
    }

    public function test_database_triggers_enforce_balance_period_lock_and_immutability(): void
    {
        ChartOfAccountsSeeder::seedForActiveCompany();

        $openPeriod = FiscalPeriod::create([
            'financial_year_id' => $this->year->id,
            'year' => 2026,
            'month' => 7,
            'start_date' => '2026-07-01',
            'end_date' => '2026-07-31',
            'status' => FiscalPeriodStatus::OPEN,
        ]);

        $lockedPeriod = FiscalPeriod::create([
            'financial_year_id' => $this->year->id,
            'year' => 2026,
            'month' => 8,
            'start_date' => '2026-08-01',
            'end_date' => '2026-08-31',
            'status' => FiscalPeriodStatus::LOCKED,
        ]);

        // 1. Unbalanced insert rejected by DB trigger
        $this->expectTriggerFailure(fn () => DB::table('transactions')->insert([
            'company_id' => $this->company->id,
            'financial_year_id' => $this->year->id,
            'fiscal_period_id' => $openPeriod->id,
            'journal_number' => 'JV_G26-001',
            'posting_date' => '2026-07-10',
            'event_type' => 'TEST',
            'posting_channel' => 'SYSTEM',
            'idempotency_key' => 'test:unbalanced:1',
            'payload_hash' => str_repeat('a', 64),
            'total_debit_minor' => 1000,
            'total_credit_minor' => 999,
            'created_by' => $this->user->id,
            'entry_hash' => str_repeat('b', 64),
            'posted_at' => now(),
            'created_at' => now(),
        ]));

        // 2. Insert into LOCKED fiscal period rejected by DB trigger
        $this->expectTriggerFailure(fn () => DB::table('transactions')->insert([
            'company_id' => $this->company->id,
            'financial_year_id' => $this->year->id,
            'fiscal_period_id' => $lockedPeriod->id,
            'journal_number' => 'JV_H26-001',
            'posting_date' => '2026-08-10',
            'event_type' => 'TEST',
            'posting_channel' => 'SYSTEM',
            'idempotency_key' => 'test:locked:1',
            'payload_hash' => str_repeat('a', 64),
            'total_debit_minor' => 1000,
            'total_credit_minor' => 1000,
            'created_by' => $this->user->id,
            'entry_hash' => str_repeat('b', 64),
            'posted_at' => now(),
            'created_at' => now(),
        ]));

        // 3. Valid balanced insert succeeds, then UPDATE & DELETE are blocked by DB triggers
        $txId = DB::table('transactions')->insertGetId([
            'company_id' => $this->company->id,
            'financial_year_id' => $this->year->id,
            'fiscal_period_id' => $openPeriod->id,
            'journal_number' => 'JV_G26-002',
            'posting_date' => '2026-07-10',
            'event_type' => 'TEST',
            'posting_channel' => 'SYSTEM',
            'idempotency_key' => 'test:valid:1',
            'payload_hash' => str_repeat('a', 64),
            'total_debit_minor' => 1000,
            'total_credit_minor' => 1000,
            'created_by' => $this->user->id,
            'entry_hash' => str_repeat('c', 64),
            'posted_at' => now(),
            'created_at' => now(),
        ]);

        $this->expectTriggerFailure(fn () => DB::table('transactions')->where('id', $txId)->update(['description' => 'Tampered']));
        $this->expectTriggerFailure(fn () => DB::table('transactions')->where('id', $txId)->delete());

        // 4. Ledger entry invalid polarity rejected, valid entry immutable
        $cash = ChartOfAccount::byTag(SystemAccountTag::CASH_MAIN);

        $this->expectTriggerFailure(fn () => DB::table('ledger_entries')->insert([
            'company_id' => $this->company->id,
            'transaction_id' => $txId,
            'fiscal_period_id' => $openPeriod->id,
            'line_no' => 1,
            'posting_date' => '2026-07-10',
            'account_id' => $cash->id,
            'entry_type' => 'D',
            'debit_minor' => 1000,
            'credit_minor' => 500, // Mixed polarity illegal!
            'created_at' => now(),
        ]));

        $entryId = DB::table('ledger_entries')->insertGetId([
            'company_id' => $this->company->id,
            'transaction_id' => $txId,
            'fiscal_period_id' => $openPeriod->id,
            'line_no' => 1,
            'posting_date' => '2026-07-10',
            'account_id' => $cash->id,
            'entry_type' => 'D',
            'debit_minor' => 1000,
            'credit_minor' => 0,
            'created_at' => now(),
        ]);

        $this->expectTriggerFailure(fn () => DB::table('ledger_entries')->where('id', $entryId)->update(['debit_minor' => 2000]));
        $this->expectTriggerFailure(fn () => DB::table('ledger_entries')->where('id', $entryId)->delete());
    }

    private function expectTriggerFailure(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected database trigger to reject invalid or mutating ledger operation.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }
}
