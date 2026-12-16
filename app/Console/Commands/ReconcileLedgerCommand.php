<?php

namespace App\Console\Commands;

use App\Domain\Accounting\Services\LedgerReconciliationService;
use App\Models\Company;
use App\Tenancy\CompanyContext;
use Illuminate\Console\Command;

class ReconcileLedgerCommand extends Command
{
    protected $signature = 'erp:reconcile-ledger
        {--company= : Specific company code (defaults to all active companies)}
        {--json : Print raw JSON output}';

    protected $description = 'Verify double-entry zero-sum invariant, GRNI clearing, 1:1 sub-ledger controls, and SHA-256 hash chain integrity across companies.';

    public function __construct(
        private readonly LedgerReconciliationService $reconciler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $query = Company::where('is_active', true)->orderBy('id');
        if ($code = $this->option('company')) {
            $query->where('code', $code);
        }
        $companies = $query->get();

        if ($companies->isEmpty()) {
            $this->error('No active companies found.');

            return self::FAILURE;
        }

        $context = app(CompanyContext::class);
        $original = $context->company();
        $results = [];
        $allHealthy = true;

        try {
            foreach ($companies as $company) {
                $context->set($company);
                $report = $this->reconciler->reconcileActiveCompany();
                $results[$company->code] = $report;
                if (! $report['healthy']) {
                    $allHealthy = false;
                }
            }
        } finally {
            if ($original) {
                $context->set($original);
            } else {
                $context->clear();
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode(['healthy' => $allHealthy, 'companies' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $allHealthy ? self::SUCCESS : self::FAILURE;
        }

        $rows = [];
        foreach ($results as $code => $r) {
            $rows[] = [
                $code,
                $r['healthy'] ? 'HEALTHY' : 'ANOMALY',
                $r['zero_sum']['delta_minor'],
                $r['grni_reconciliation']['delta_minor'],
                $r['employee_loans_reconciliation']['delta_minor'],
                $r['control_subledger_missing_lines'],
                $r['hash_chain']['is_valid'] ? 'VALID ('.$r['hash_chain']['transaction_count'].')' : 'BROKEN',
            ];
        }

        $this->table(
            ['Company', 'Status', 'Zero-Sum Delta', 'GRNI Delta', 'Loans Delta', 'Missing Subledger', 'Hash Chain'],
            $rows
        );

        return $allHealthy ? self::SUCCESS : self::FAILURE;
    }
}
