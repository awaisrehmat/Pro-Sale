<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\{NormalBalance, SystemAccountTag};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{
    ChartOfAccount,
    Customer,
    Employee,
    LedgerEntry,
    Supplier,
    Transaction,
};
use App\Tenancy\FinancialYearContext;
use Illuminate\Validation\ValidationException;

class AccountingExecutiveService
{
    public function __construct(
        private readonly FinancialStatementService $statements,
        private readonly LedgerReconciliationService $reconciliation,
        private readonly ChartOfAccountsService $coa,
    ) {}

    /**
     * Finance Executive Dashboard snapshot.
     */
    public function dashboard(): array
    {
        $this->coa->ensureSeededForActiveCompany();
        $fy = app(FinancialYearContext::class)->financialYear();
        $from = $fy?->start_date?->toDateString() ?? now()->startOfYear()->toDateString();
        $to = now()->toDateString();
        if ($fy && $fy->end_date && $to > $fy->end_date->toDateString()) {
            $to = $fy->end_date->toDateString();
        }
        if ($to < $from) {
            $to = $from;
        }

        $bs = $this->statements->balanceSheet($to);
        $is = $this->statements->incomeStatement($from, $to);
        $cf = $this->cashFlowStatement($from, $to);
        $recon = $this->reconciliation->reconcileActiveCompany();

        $cashMinor = $this->tagBalanceMinor(SystemAccountTag::CASH_MAIN);
        $bankMinor = $this->tagBalanceMinor(SystemAccountTag::BANK_MAIN);
        $arMinor = $this->tagBalanceMinor(SystemAccountTag::AR_CONTROL);
        $apMinor = $this->tagBalanceMinor(SystemAccountTag::AP_CONTROL);
        $grniMinor = $this->tagBalanceMinor(SystemAccountTag::GRNI_CLEARING);
        $loansMinor = $this->tagBalanceMinor(SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE);
        $netSalaryMinor = $this->tagBalanceMinor(SystemAccountTag::NET_SALARY_PAYABLE);
        $inventoryMinor = $this->tagBalanceMinor(SystemAccountTag::INVENTORY_ASSET);

        $recentJournals = Transaction::with('creator:id,name')
            ->orderByDesc('posting_date')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'journal_number', 'posting_date', 'event_type', 'description', 'total_debit_minor', 'posting_channel', 'created_by']);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'kpis' => [
                'liquidity_minor' => $cashMinor + $bankMinor,
                'cash_minor' => $cashMinor,
                'bank_minor' => $bankMinor,
                'total_assets_minor' => $bs['summary']['total_assets_minor'],
                'total_liabilities_minor' => $bs['summary']['total_liabilities_minor'],
                'net_profit_minor' => $is['summary']['net_profit_minor'],
                'revenue_minor' => $is['summary']['revenue_minor'],
                'open_ar_minor' => $arMinor,
                'open_ap_grni_minor' => $apMinor + $grniMinor,
                'inventory_minor' => $inventoryMinor,
                'gl_healthy' => $recon['healthy'],
                'tx_count' => $recon['hash_chain']['transaction_count'],
            ],
            'balance_sheet_summary' => $bs['summary'],
            'income_summary' => $is['summary'],
            'cash_flow_summary' => $cf['summary'],
            'subledger_controls' => [
                ['key' => 'CUSTOMER', 'label' => 'Accounts Receivable (AR)', 'tag' => 'AR_CONTROL', 'balance_minor' => $arMinor],
                ['key' => 'VENDOR', 'label' => 'Accounts Payable (AP)', 'tag' => 'AP_CONTROL', 'balance_minor' => $apMinor],
                ['key' => 'GRNI', 'label' => 'GRNI Clearing Liability', 'tag' => 'GRNI_CLEARING', 'balance_minor' => $grniMinor],
                ['key' => 'EMPLOYEE_LOANS', 'label' => 'Employee Loans Receivable', 'tag' => 'EMPLOYEE_LOANS_RECEIVABLE', 'balance_minor' => $loansMinor],
                ['key' => 'NET_SALARY', 'label' => 'Net Salary Payable', 'tag' => 'NET_SALARY_PAYABLE', 'balance_minor' => $netSalaryMinor],
            ],
            'reconciliation' => $recon,
            'recent_journals' => $recentJournals,
        ];
    }

    /**
     * Direct-Method Cash Flow Statement reconciling Opening Cash + Net Cash Change === Closing Cash.
     */
    public function cashFlowStatement(string $from, string $to): array
    {
        $this->coa->ensureSeededForActiveCompany();

        $cashTags = [
            SystemAccountTag::CASH_MAIN->value,
            SystemAccountTag::BANK_MAIN->value,
            SystemAccountTag::CARD_CLEARING->value,
            SystemAccountTag::OTHER_CLEARING->value,
        ];
        $cashAccounts = ChartOfAccount::whereIn('system_tag', $cashTags)->get();
        $cashIds = $cashAccounts->pluck('id')->all();

        if (empty($cashIds)) {
            return [
                'period' => ['from' => $from, 'to' => $to],
                'operating' => [],
                'investing' => [],
                'financing' => [],
                'summary' => [
                    'opening_cash_minor' => 0,
                    'operating_net_minor' => 0,
                    'investing_net_minor' => 0,
                    'financing_net_minor' => 0,
                    'net_change_minor' => 0,
                    'closing_cash_minor' => 0,
                    'is_reconciled' => true,
                ],
            ];
        }

        $prior = LedgerEntry::whereIn('account_id', $cashIds)
            ->whereDate('posting_date', '<', $from)
            ->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')
            ->value('net');
        $openingCashMinor = (int) $prior;

        $entries = LedgerEntry::with('transaction:id,event_type,description')
            ->whereIn('account_id', $cashIds)
            ->whereDate('posting_date', '>=', $from)
            ->whereDate('posting_date', '<=', $to)
            ->get();

        $buckets = [
            'operating' => [],
            'investing' => [],
            'financing' => [],
        ];

        foreach ($entries as $entry) {
            $eventType = (string) ($entry->transaction?->event_type ?? 'OTHER');
            $netMinor = (int) $entry->debit_minor - (int) $entry->credit_minor;
            if ($netMinor === 0) {
                continue;
            }

            [$section, $label] = $this->classifyCashFlowEvent($eventType);
            if (! isset($buckets[$section][$label])) {
                $buckets[$section][$label] = [
                    'label' => $label,
                    'inflow_minor' => 0,
                    'outflow_minor' => 0,
                    'net_minor' => 0,
                ];
            }
            if ($netMinor > 0) {
                $buckets[$section][$label]['inflow_minor'] += $netMinor;
            } else {
                $buckets[$section][$label]['outflow_minor'] += abs($netMinor);
            }
            $buckets[$section][$label]['net_minor'] += $netMinor;
        }

        $operating = array_values($buckets['operating']);
        $investing = array_values($buckets['investing']);
        $financing = array_values($buckets['financing']);

        $opNet = (int) collect($operating)->sum('net_minor');
        $invNet = (int) collect($investing)->sum('net_minor');
        $finNet = (int) collect($financing)->sum('net_minor');
        $netChange = $opNet + $invNet + $finNet;
        $closingComputed = $openingCashMinor + $netChange;

        $closingLedger = (int) LedgerEntry::whereIn('account_id', $cashIds)
            ->whereDate('posting_date', '<=', $to)
            ->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as net')
            ->value('net');

        return [
            'period' => ['from' => $from, 'to' => $to],
            'operating' => $operating,
            'investing' => $investing,
            'financing' => $financing,
            'summary' => [
                'opening_cash_minor' => $openingCashMinor,
                'operating_net_minor' => $opNet,
                'investing_net_minor' => $invNet,
                'financing_net_minor' => $finNet,
                'net_change_minor' => $netChange,
                'closing_cash_minor' => $closingComputed,
                'ledger_closing_cash_minor' => $closingLedger,
                'is_reconciled' => $closingComputed === $closingLedger,
            ],
        ];
    }

    /**
     * Party-level sub-ledger balances for a controlled account, reconciled 1:1 against the GL control account.
     */
    public function subledgerSummary(string $controlKey): array
    {
        $this->coa->ensureSeededForActiveCompany();
        [$tag, $partyKind, $title] = $this->resolveSubledgerControl($controlKey);

        $account = ChartOfAccount::where('system_tag', $tag->value)->first();
        if (! $account) {
            return [
                'control_key' => strtoupper($controlKey),
                'title' => $title,
                'account' => null,
                'control_balance_minor' => 0,
                'subledger_sum_minor' => 0,
                'delta_minor' => 0,
                'is_reconciled' => true,
                'rows' => [],
            ];
        }

        $isDebitNormal = $account->normal_balance === NormalBalance::DEBIT;

        $controlTotals = LedgerEntry::where('account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit_minor), 0) as d, COALESCE(SUM(credit_minor), 0) as c')
            ->first();
        $controlBalanceMinor = $isDebitNormal
            ? (int) $controlTotals->d - (int) $controlTotals->c
            : (int) $controlTotals->c - (int) $controlTotals->d;

        $grouped = LedgerEntry::where('account_id', $account->id)
            ->whereNotNull('subledger_id')
            ->selectRaw('subledger_id, COUNT(*) as entry_count, COALESCE(SUM(debit_minor), 0) as debit_minor, COALESCE(SUM(credit_minor), 0) as credit_minor, MAX(posting_date) as last_date')
            ->groupBy('subledger_id')
            ->get();

        $partyIds = $grouped->pluck('subledger_id')->all();
        $partyMap = $this->loadPartyNames($partyKind, $partyIds);

        $rows = [];
        $subSum = 0;

        foreach ($grouped as $g) {
            $debit = (int) $g->debit_minor;
            $credit = (int) $g->credit_minor;
            $bal = $isDebitNormal ? $debit - $credit : $credit - $debit;
            $subSum += $bal;
            $party = $partyMap[$g->subledger_id] ?? ['code' => '#'.$g->subledger_id, 'name' => ucfirst($partyKind).' #'.$g->subledger_id];

            $rows[] = [
                'party_id' => (int) $g->subledger_id,
                'party_code' => $party['code'],
                'party_name' => $party['name'],
                'entry_count' => (int) $g->entry_count,
                'last_date' => $g->last_date,
                'debit_minor' => $debit,
                'credit_minor' => $credit,
                'balance_minor' => $bal,
            ];
        }

        usort($rows, fn ($a, $b) => abs($b['balance_minor']) <=> abs($a['balance_minor']));

        return [
            'control_key' => strtoupper($controlKey),
            'title' => $title,
            'account' => [
                'id' => $account->id,
                'account_code' => $account->account_code,
                'name' => $account->name,
                'normal_balance' => $account->normal_balance->value,
            ],
            'control_balance_minor' => $controlBalanceMinor,
            'subledger_sum_minor' => $subSum,
            'delta_minor' => $controlBalanceMinor - $subSum,
            'is_reconciled' => $controlBalanceMinor === $subSum,
            'rows' => $rows,
        ];
    }

    /**
     * Drill-down ledger entries for a single party within a sub-ledger control account.
     */
    public function subledgerPartyEntries(string $controlKey, int $partyId, ?string $from = null, ?string $to = null): array
    {
        $this->coa->ensureSeededForActiveCompany();
        [$tag, $partyKind] = $this->resolveSubledgerControl($controlKey);

        $account = ChartOfAccount::where('system_tag', $tag->value)->firstOrFail();
        $subType = match ($partyKind) {
            'customer' => 'CUSTOMER',
            'supplier' => 'VENDOR',
            default => 'EMPLOYEE',
        };

        $ledger = $this->statements->accountLedger($account, $from, $to, $subType, $partyId);
        $partyMap = $this->loadPartyNames($partyKind, [$partyId]);
        $ledger['party'] = $partyMap[$partyId] ?? ['code' => '#'.$partyId, 'name' => ucfirst($partyKind).' #'.$partyId];

        return $ledger;
    }

    /**
     * Formula-safe CSV export for statutory financial statements.
     */
    public function statementToCsv(string $type, array $payload): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");

        if ($type === 'trial-balance') {
            fputcsv($out, ['Account Code', 'Account Name', 'Class', 'Normal', 'Debit', 'Credit', 'Net']);
            foreach ($payload['rows'] as $r) {
                fputcsv($out, [
                    $this->safeCsv($r['account_code']),
                    $this->safeCsv($r['name']),
                    $this->safeCsv($r['account_class']),
                    $this->safeCsv($r['normal_balance']),
                    $r['debit'],
                    $r['credit'],
                    $r['net'],
                ]);
            }
            fputcsv($out, ['', 'TOTAL', '', '', $payload['summary']['total_debit'], $payload['summary']['total_credit'], '0.00']);
        } elseif ($type === 'income-statement') {
            fputcsv($out, ['Section', 'Account Code', 'Account Name', 'Amount']);
            foreach (['Revenue' => 'revenue_accounts', 'COGS' => 'cogs_accounts', 'Operating Expenses' => 'expense_accounts'] as $sec => $key) {
                foreach ($payload[$key] as $r) {
                    fputcsv($out, [$sec, $this->safeCsv($r['account_code']), $this->safeCsv($r['name']), $r['net']]);
                }
            }
            fputcsv($out, ['SUMMARY', '', 'Gross Profit', $payload['summary']['gross_profit']]);
            fputcsv($out, ['SUMMARY', '', 'Net Profit', $payload['summary']['net_profit']]);
        } elseif ($type === 'balance-sheet') {
            fputcsv($out, ['Section', 'Account Code', 'Account Name', 'Balance']);
            foreach (['Assets' => 'assets', 'Liabilities' => 'liabilities', 'Equity' => 'equity'] as $sec => $key) {
                foreach ($payload[$key] as $r) {
                    fputcsv($out, [$sec, $this->safeCsv($r['account_code']), $this->safeCsv($r['name']), $r['net']]);
                }
            }
            fputcsv($out, ['Equity', 'CURRENT', 'Current Period Earnings', $payload['summary']['current_earnings']]);
            fputcsv($out, ['SUMMARY', '', 'Total Assets', $payload['summary']['total_assets']]);
            fputcsv($out, ['SUMMARY', '', 'Total Liabilities & Equity', $payload['summary']['total_liabilities_and_equity']]);
        } else {
            fputcsv($out, ['Section', 'Activity', 'Cash Inflow', 'Cash Outflow', 'Net Cash Flow']);
            foreach (['Operating' => 'operating', 'Investing' => 'investing', 'Financing' => 'financing'] as $sec => $key) {
                foreach ($payload[$key] as $r) {
                    fputcsv($out, [
                        $sec,
                        $this->safeCsv($r['label']),
                        number_format($r['inflow_minor'] / 100, 2, '.', ''),
                        number_format($r['outflow_minor'] / 100, 2, '.', ''),
                        number_format($r['net_minor'] / 100, 2, '.', ''),
                    ]);
                }
            }
            fputcsv($out, ['SUMMARY', 'Opening Cash', '', '', number_format($payload['summary']['opening_cash_minor'] / 100, 2, '.', '')]);
            fputcsv($out, ['SUMMARY', 'Net Change in Cash', '', '', number_format($payload['summary']['net_change_minor'] / 100, 2, '.', '')]);
            fputcsv($out, ['SUMMARY', 'Closing Cash', '', '', number_format($payload['summary']['closing_cash_minor'] / 100, 2, '.', '')]);
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private function safeCsv(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            if (! ($str[0] === '-' && is_numeric($str))) {
                $str = "'".$str;
            }
        }

        return $str;
    }

    private function tagBalanceMinor(SystemAccountTag $tag): int
    {
        $account = ChartOfAccount::where('system_tag', $tag->value)->first();
        if (! $account) {
            return 0;
        }
        $agg = LedgerEntry::where('account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit_minor), 0) as d, COALESCE(SUM(credit_minor), 0) as c')
            ->first();

        return $account->normal_balance === NormalBalance::DEBIT
            ? (int) $agg->d - (int) $agg->c
            : (int) $agg->c - (int) $agg->d;
    }

    private function classifyCashFlowEvent(string $eventType): array
    {
        $upper = strtoupper($eventType);

        if (str_contains($upper, 'SALES_RECEIPT') || str_contains($upper, 'CUSTOMER')) {
            return ['operating', 'Cash Receipts from Customers'];
        }
        if (str_contains($upper, 'SALES_RETURN')) {
            return ['operating', 'Customer Cash / Bank Refunds'];
        }
        if (str_contains($upper, 'VENDOR_PAYMENT') || str_contains($upper, 'PURCHASE')) {
            return ['operating', 'Cash Paid to Suppliers & Vendors'];
        }
        if (str_contains($upper, 'PAYROLL') || str_contains($upper, 'FINAL_SETTLEMENT')) {
            return ['operating', 'Salaries & Final Settlement Payouts'];
        }
        if (str_contains($upper, 'LOAN')) {
            return ['operating', 'Employee Loans & Advances (Net)'];
        }
        if (str_contains($upper, 'EXPENSE') || str_contains($upper, 'FUEL')) {
            return ['operating', 'Operating & Fuel Expenses Paid'];
        }
        if (str_contains($upper, 'ASSET') || str_contains($upper, 'CAPEX')) {
            return ['investing', 'Capital Equipment & Asset Flows'];
        }
        if (str_contains($upper, 'EQUITY') || str_contains($upper, 'OPENING') || str_contains($upper, 'CAPITAL')) {
            return ['financing', 'Owner Equity & Opening Balances'];
        }

        return ['operating', 'Other Operating Cash Movements'];
    }

    private function resolveSubledgerControl(string $key): array
    {
        return match (strtoupper(trim($key))) {
            'CUSTOMER', 'AR' => [SystemAccountTag::AR_CONTROL, 'customer', 'Customer Accounts Receivable Sub-Ledger'],
            'VENDOR', 'AP' => [SystemAccountTag::AP_CONTROL, 'supplier', 'Vendor Accounts Payable Sub-Ledger'],
            'GRNI' => [SystemAccountTag::GRNI_CLEARING, 'supplier', 'GRNI Clearing Liability Sub-Ledger'],
            'EMPLOYEE_LOANS', 'LOANS' => [SystemAccountTag::EMPLOYEE_LOANS_RECEIVABLE, 'employee', 'Employee Loans & Advances Sub-Ledger'],
            'NET_SALARY', 'PAYROLL' => [SystemAccountTag::NET_SALARY_PAYABLE, 'employee', 'Employee Net Salary Payable Sub-Ledger'],
            default => throw ValidationException::withMessages(['control' => "Unknown sub-ledger control key: {$key}."]),
        };
    }

    private function loadPartyNames(string $kind, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        if ($kind === 'customer') {
            return Customer::whereIn('id', $ids)->get(['id', 'name', 'phone'])
                ->mapWithKeys(fn ($c) => [$c->id => ['code' => 'CUST-'.$c->id, 'name' => $c->name]])
                ->all();
        }
        if ($kind === 'supplier') {
            return Supplier::whereIn('id', $ids)->get(['id', 'name', 'phone'])
                ->mapWithKeys(fn ($s) => [$s->id => ['code' => 'SUP-'.$s->id, 'name' => $s->name]])
                ->all();
        }

        return Employee::whereIn('id', $ids)->get(['id', 'employee_code', 'name'])
            ->mapWithKeys(fn ($e) => [$e->id => ['code' => $e->employee_code, 'name' => $e->name]])
            ->all();
    }
}
