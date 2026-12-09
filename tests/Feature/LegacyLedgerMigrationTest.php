<?php

namespace Tests\Feature;

use App\Domain\Accounting\Enums\SystemAccountTag;
use App\Models\{ChartOfAccount, Company, FinancialYear, Group, Purchase, Supplier, Transaction, User};
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Database\Seeders\{ChartOfAccountsSeeder, PostingRulesSeeder};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class LegacyLedgerMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $group = Group::create(['name' => 'Mig Group', 'code' => 'MIG']);
        $this->company = Company::create(['group_id' => $group->id, 'name' => 'Mig Co', 'code' => 'MAIN']);
        $this->user = User::factory()->create(['group_id' => $group->id, 'is_group_admin' => true, 'is_active' => true]);
        $this->user->companies()->attach($this->company);
        app(CompanyContext::class)->set($this->company);

        $year = FinancialYear::create([
            'name' => '2026-2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'active',
        ]);
        app(FinancialYearContext::class)->set($year);

        ChartOfAccountsSeeder::seedForActiveCompany();
        PostingRulesSeeder::seedForActiveCompany();

        $this->supplier = Supplier::create(['name' => 'Legacy Vendor', 'opening_balance' => 0, 'is_active' => true]);
    }

    public function test_prosale_v1_backfill_is_idempotent_and_reconciles(): void
    {
        // Insert an unlinked historical v1 purchase directly (simulating pre-v2 data)
        $purchase = Purchase::create([
            'purchase_number' => 'PO_G26-999',
            'purchase_date' => '2026-07-10',
            'supplier_id' => $this->supplier->id,
            'payment_method' => 'cash',
            'subtotal' => 250.00,
            'discount' => 0,
            'additional_cost' => 0,
            'grand_total' => 250.00,
            'paid_amount' => 0,
            'due_amount' => 250.00,
            'payment_status' => 'unpaid',
            'status' => 'completed',
            'created_by' => $this->user->id,
        ]);

        // Dry run creates 0 transactions
        $this->artisan('erp:migrate-v2-ledger', ['--source' => 'prosale-v1', '--dry-run' => true])
            ->assertExitCode(0);
        $this->assertSame(0, Transaction::count());

        // Live run backfills cleanly and links gl_transaction_id
        $this->artisan('erp:migrate-v2-ledger', ['--source' => 'prosale-v1'])
            ->assertExitCode(0);
        $this->assertSame(1, Transaction::count());
        $this->assertNotNull($purchase->fresh()->gl_transaction_id);

        // Second run is 100% idempotent
        $this->artisan('erp:migrate-v2-ledger', ['--source' => 'prosale-v1'])
            ->assertExitCode(0);
        $this->assertSame(1, Transaction::count());

        // Reconciliation command reports HEALTHY
        $this->artisan('erp:reconcile-ledger')
            ->assertExitCode(0);
    }

    public function test_legacy_db_migration_flags_unbalanced_batches_and_supports_suspense_plug(): void
    {
        // Create simulated legacy_transactions and legacy_ledger_entries tables on test connection
        Schema::create('legacy_transactions', function (Blueprint $table) {
            $table->id();
            $table->date('posting_date');
            $table->string('description')->nullable();
        });
        Schema::create('legacy_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('TransactionId');
            $table->string('AccountCode', 40);
            $table->string('EntryType', 5);
            $table->decimal('Amount', 15, 2);
            $table->string('SubledgerType', 20)->nullable();
            $table->unsignedBigInteger('SubledgerId')->nullable();
        });

        // Batch 1: Balanced legacy expense (100.00 DR 6020 / 100.00 CR 1010)
        DB::table('legacy_transactions')->insert(['id' => 101, 'posting_date' => '2026-07-05', 'description' => 'Balanced legacy bill']);
        DB::table('legacy_ledger_entries')->insert([
            ['TransactionId' => 101, 'AccountCode' => '6020', 'EntryType' => 'D', 'Amount' => 100.00, 'SubledgerType' => null, 'SubledgerId' => null],
            ['TransactionId' => 101, 'AccountCode' => '1010', 'EntryType' => 'C', 'Amount' => 100.00, 'SubledgerType' => null, 'SubledgerId' => null],
        ]);

        // Batch 2: Unbalanced legacy batch (200.00 DR 6020 / 150.00 CR 1010 -> delta +50.00)
        DB::table('legacy_transactions')->insert(['id' => 102, 'posting_date' => '2026-07-06', 'description' => 'Corrupt legacy batch']);
        DB::table('legacy_ledger_entries')->insert([
            ['TransactionId' => 102, 'AccountCode' => '6020', 'EntryType' => 'D', 'Amount' => 200.00, 'SubledgerType' => null, 'SubledgerId' => null],
            ['TransactionId' => 102, 'AccountCode' => '1010', 'EntryType' => 'C', 'Amount' => 150.00, 'SubledgerType' => null, 'SubledgerId' => null],
        ]);

        $reportFile = storage_path('logs/test-v2-migration-report.json');
        @unlink($reportFile);

        // Without --allow-suspense: migrates batch 101, flags batch 102, exits non-zero, writes JSON audit report
        $this->artisan('erp:migrate-v2-ledger', [
            '--source' => 'legacy-db',
            '--connection' => config('database.default'),
            '--report' => $reportFile,
        ])->assertExitCode(1);

        $this->assertSame(1, Transaction::count());
        $this->assertFileExists($reportFile);
        $report = json_decode((string) file_get_contents($reportFile), true);
        $this->assertCount(1, $report['companies']['MAIN']['unbalanced_batches']);
        $this->assertSame(5000, $report['companies']['MAIN']['unbalanced_batches'][0]['delta_minor']);
        @unlink($reportFile);

        // With --allow-suspense: batch 101 is idempotently skipped/reused, batch 102 posts balanced via MIGRATION_SUSPENSE
        $this->artisan('erp:migrate-v2-ledger', [
            '--source' => 'legacy-db',
            '--connection' => config('database.default'),
            '--allow-suspense' => true,
        ])->assertExitCode(0);

        $this->assertSame(2, Transaction::count());
        $suspense = ChartOfAccount::byTag(SystemAccountTag::MIGRATION_SUSPENSE);
        $this->assertDatabaseHas('ledger_entries', [
            'account_id' => $suspense->id,
            'entry_type' => 'C',
            'credit_minor' => 5000,
        ]);

        $this->artisan('erp:reconcile-ledger')->assertExitCode(0);
    }
}
