<?php

namespace App\Services;

use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Expense, ExpenseCategory, Payment};
use App\Support\Numbers;
use App\Tenancy\FinancialYearContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseService
{
    public function create(array $data, int $userId): Expense
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            app(ChartOfAccountsService::class)->ensureSeededForActiveCompany();

            $category = ExpenseCategory::findOrFail($data['expense_category_id']);
            $expense = Expense::create([
                ...$data,
                'expense_number' => Numbers::next('EX', $data['expense_date']),
                'status' => 'posted',
                'created_by' => $userId,
            ]);

            $payment = Payment::create([
                'payment_number' => Numbers::next('PV', $data['expense_date']),
                'payment_date' => $data['expense_date'],
                'payment_type' => 'expense_payment',
                'expense_id' => $expense->id,
                'payee_name' => $data['payee_name'],
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            $amountMinor = Money::fromDecimal($data['amount'])->minor;
            $tx = app(AccountingPostingService::class)->post(
                app(PostingRuleEngine::class)->buildFromRule(
                    ruleCode: 'EXPENSE_POST',
                    amounts: ['amount' => $amountMinor],
                    context: [
                        'payment_method' => $data['payment_method'],
                        'expense_account_id' => $category->account_id,
                        'source_document_type' => 'expense',
                        'source_document_id' => $expense->id,
                        'description' => "Expense {$expense->expense_number} ({$category->name}) - {$expense->payee_name}",
                        'audit_snapshot' => [
                            'expense_number' => $expense->expense_number,
                            'payment_number' => $payment->payment_number,
                            'category' => $category->name,
                            'amount_minor' => $amountMinor,
                        ],
                    ],
                    postingDate: $data['expense_date'],
                    idempotencyKey: "expense:{$expense->id}:v1",
                    createdBy: $userId,
                )
            );

            $expense->update(['gl_transaction_id' => $tx->id]);
            $payment->update(['gl_transaction_id' => $tx->id]);

            return $expense->load('category', 'payment');
        });
    }

    public function cancel(Expense $expense, int $userId): Expense
    {
        return DB::transaction(function () use ($expense, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($expense->financial_year_id !== app(FinancialYearContext::class)->requireId()) {
                throw ValidationException::withMessages(['status' => 'An expense from a closed fiscal year cannot be cancelled.']);
            }
            if ($expense->status === 'cancelled') {
                throw ValidationException::withMessages(['status' => 'Expense is already cancelled.']);
            }

            if ($expense->gl_transaction_id) {
                $today = now()->toDateString();
                $start = $year->start_date->toDateString();
                $end = $year->end_date->toDateString();
                $reversalDate = $today < $start ? $start : ($today > $end ? $end : $today);
                app(AccountingPostingService::class)->reverseTransaction(
                    $expense->gl_transaction_id,
                    "Expense {$expense->expense_number} cancelled",
                    $userId,
                    $reversalDate,
                );
            }

            $expense->payment()->update(['is_reversed' => true]);
            $expense->update(['status' => 'cancelled', 'cancelled_by' => $userId, 'cancelled_at' => now()]);

            return $expense->fresh(['category', 'payment']);
        });
    }
}
