<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\DTO\JournalEntryBuilder;
use App\Domain\Accounting\Enums\{PostingChannel, SubledgerType};
use App\Domain\Accounting\Services\{
    AccountingPostingService,
    ChartOfAccountsService,
    FinancialStatementService,
    LedgerReconciliationService,
};
use App\Domain\Accounting\ValueObjects\Money;
use App\Http\Controllers\Controller;
use App\Models\{ChartOfAccount, Setting, Transaction};
use App\Support\TenantRule;
use Illuminate\Http\Request;

class GeneralLedgerController extends Controller
{
    public function transactions(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 20)));
        $query = Transaction::with('entries.account:id,account_code,name', 'fiscalPeriod:id,year,month,status', 'creator:id,name', 'reversal:id,reversal_of_transaction_id,journal_number')
            ->when($request->event_type, fn ($q, $v) => $q->where('event_type', $v))
            ->when($request->fiscal_period_id, fn ($q, $v) => $q->where('fiscal_period_id', $v))
            ->when($request->date_from, fn ($q, $v) => $q->whereDate('posting_date', '>=', $v))
            ->when($request->date_to, fn ($q, $v) => $q->whereDate('posting_date', '<=', $v))
            ->when($request->search, fn ($q, $s) => $q->where(fn ($x) => $x->where('journal_number', 'like', "%{$s}%")->orWhere('description', 'like', "%{$s}%")->orWhere('idempotency_key', 'like', "%{$s}%")))
            ->orderByDesc('posting_date')
            ->orderByDesc('id');

        return $this->ok($query->paginate($perPage), 'GL transactions retrieved.');
    }

    public function show(Transaction $transaction)
    {
        return $this->ok(
            $transaction->load('entries.account:id,account_code,name', 'fiscalPeriod', 'creator:id,name', 'approver:id,name', 'reversal', 'reversedTransaction'),
            'GL transaction retrieved.'
        );
    }

    public function postManualJournal(
        Request $request,
        AccountingPostingService $postingService,
        ChartOfAccountsService $coaService,
    ) {
        $coaService->ensureSeededForActiveCompany();

        $data = $request->validate([
            'posting_date' => ['required', 'date'],
            'idempotency_key' => ['required', 'string', 'max:191'],
            'description' => ['required', 'string', 'max:500'],
            'allow_soft_closed' => ['boolean'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.account_id' => ['required', 'integer', TenantRule::exists('chart_of_accounts')],
            'lines.*.entry_type' => ['required', 'in:D,C'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0'],
            'lines.*.subledger_type' => ['nullable', 'in:VENDOR,CUSTOMER,EMPLOYEE,BANK'],
            'lines.*.subledger_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);

        $allowSoftClosed = (bool) ($data['allow_soft_closed'] ?? false);
        if ($allowSoftClosed) {
            abort_unless($request->user()->can('fiscal_periods.post_soft_closed'), 403, 'Permission fiscal_periods.post_soft_closed is required.');
        }

        $currency = Setting::company()['currency'] ?? 'PKR';
        $builder = JournalEntryBuilder::forEvent('MANUAL_JOURNAL', $data['posting_date'], $data['idempotency_key'], $request->user()->id)
            ->channel(PostingChannel::MANUAL)
            ->currency($currency)
            ->description($data['description'])
            ->allowSoftClosed($allowSoftClosed)
            ->auditSnapshot(['manual_entry_by' => $request->user()->id, 'ip' => $request->ip()]);

        foreach ($data['lines'] as $line) {
            $money = Money::fromDecimal($line['amount'], $currency);
            $subType = ! empty($line['subledger_type']) ? SubledgerType::from($line['subledger_type']) : null;
            $subId = isset($line['subledger_id']) ? (int) $line['subledger_id'] : null;

            if ($line['entry_type'] === 'D') {
                $builder->debit((int) $line['account_id'], $money, $subType, $subId, $line['memo'] ?? null);
            } else {
                $builder->credit((int) $line['account_id'], $money, $subType, $subId, $line['memo'] ?? null);
            }
        }

        return $this->ok($postingService->post($builder), 'Manual journal posted.', 201);
    }

    public function reverse(Request $request, Transaction $transaction, AccountingPostingService $postingService)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'reversal_date' => ['nullable', 'date'],
            'allow_soft_closed' => ['boolean'],
        ]);

        $allowSoftClosed = (bool) ($data['allow_soft_closed'] ?? false);
        if ($allowSoftClosed) {
            abort_unless($request->user()->can('fiscal_periods.post_soft_closed'), 403);
        }

        $reversal = $postingService->reverseTransaction(
            $transaction->id,
            $data['reason'],
            $request->user()->id,
            $data['reversal_date'] ?? null,
            $allowSoftClosed,
        );

        return $this->ok($reversal, 'Transaction reversed successfully.', 201);
    }

    public function trialBalance(Request $request, FinancialStatementService $statements, ChartOfAccountsService $coaService)
    {
        $coaService->ensureSeededForActiveCompany();

        return $this->ok(
            $statements->trialBalance(
                $request->date_from,
                $request->date_to,
                $request->fiscal_period_id ? (int) $request->fiscal_period_id : null,
            ),
            'Trial balance retrieved.'
        );
    }

    public function accountLedger(Request $request, ChartOfAccount $account, FinancialStatementService $statements)
    {
        return $this->ok(
            $statements->accountLedger(
                $account,
                $request->date_from,
                $request->date_to,
                $request->subledger_type,
                $request->subledger_id ? (int) $request->subledger_id : null,
            ),
            'Account ledger retrieved.'
        );
    }

    public function incomeStatement(Request $request, FinancialStatementService $statements, ChartOfAccountsService $coaService)
    {
        $coaService->ensureSeededForActiveCompany();
        $data = $request->validate(['date_from' => 'required|date', 'date_to' => 'required|date']);

        return $this->ok($statements->incomeStatement($data['date_from'], $data['date_to']), 'Income statement retrieved.');
    }

    public function balanceSheet(Request $request, FinancialStatementService $statements, ChartOfAccountsService $coaService)
    {
        $coaService->ensureSeededForActiveCompany();
        $asOf = $request->as_of ?: now()->toDateString();

        return $this->ok($statements->balanceSheet($asOf), 'Balance sheet retrieved.');
    }

    public function reconciliation(LedgerReconciliationService $reconciler, ChartOfAccountsService $coaService)
    {
        $coaService->ensureSeededForActiveCompany();

        return $this->ok($reconciler->reconcileActiveCompany(), 'Ledger reconciliation completed.');
    }

    private function ok($data, string $message = 'GL data retrieved.', int $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
