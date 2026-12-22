<?php

namespace App\Services;

use App\Models\{Company, Customer, Expense, FinancialYear, FinancialYearAccountBalance, FinancialYearPartyBalance, FinancialYearStockBalance, Payment, Product, Purchase, Sale, StockMovement, Supplier};
use App\Tenancy\FinancialYearContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinancialYearService
{
    public function ensureCurrent(Company $company): FinancialYear
    {
        $active = FinancialYear::where('status', 'active')->orderByDesc('start_date')->first();
        if ($active) {
            app(\App\Domain\Accounting\Services\FiscalPeriodService::class)->ensurePeriodsForYear($active);
            app(FinancialYearContext::class)->set($active);

            return $active;
        }

        $startYear = now()->month >= 7 ? now()->year : now()->year - 1;
        $start = Carbon::create($startYear, 7, 1)->startOfDay();
        $end = $start->copy()->addYear()->subDay();
        $existing = FinancialYear::whereDate('start_date', $start)->whereDate('end_date', $end)->first();
        if ($existing && $existing->status === 'closed') {
            throw ValidationException::withMessages(['financial_year' => 'The current calendar period is already closed and no later fiscal year is open.']);
        }

        $year = $existing ?: DB::transaction(function () use ($startYear, $start, $end) {
            $locked = FinancialYear::where('status', 'active')->orderByDesc('start_date')->lockForUpdate()->first();
            if ($locked) {
                return $locked;
            }

            $created = FinancialYear::firstOrCreate(
                ['name' => $startYear.'-'.($startYear + 1)],
                ['start_date' => $start, 'end_date' => $end, 'status' => 'active']
            );
            $this->seedOpeningBalances($created);

            return $created;
        });

        app(\App\Domain\Accounting\Services\FiscalPeriodService::class)->ensurePeriodsForYear($year);
        app(FinancialYearContext::class)->set($year);

        return $year;
    }

    public function calculateStockPosition(FinancialYear $year, ?Collection $products = null): Collection
    {
        $stockOpenings = FinancialYearStockBalance::where('financial_year_id', $year->id)->get()->keyBy('product_id');
        $stockMovements = StockMovement::where('financial_year_id', $year->id)
            ->orderBy('movement_date')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        if ($products === null) {
            $query = Product::query()->orderBy('name');
            if ($year->status !== 'active') {
                $relevantIds = $stockOpenings->keys()->merge($stockMovements->keys())->unique()->values()->all();
                $query->where(function ($nested) use ($year, $relevantIds) {
                    $nested->whereDate('created_at', '<=', $year->end_date);
                    if (! empty($relevantIds)) {
                        $nested->orWhereIn('id', $relevantIds);
                    }
                });
            }
            $products = $query->get();
        }

        return $products->map(function (Product $product) use ($stockOpenings, $stockMovements) {
            $opening = $stockOpenings->get($product->id);
            $movements = $stockMovements->get($product->id, collect());

            $openingQty = (float) ($opening?->opening_quantity ?? 0);
            $quantity = $openingQty;
            $cost = (float) ($opening?->opening_unit_cost ?? ($movements->isEmpty() ? $product->average_cost : 0));

            foreach ($movements as $movement) {
                $in = (float) $movement->quantity_in;
                $out = (float) $movement->quantity_out;

                if ($in > 0 && in_array($movement->movement_type, ['purchase', 'sales_return', 'material_issuance_return'], true)) {
                    $totalQty = $quantity + $in;
                    $cost = $totalQty > 0
                        ? round((($quantity * $cost) + ($in * (float) $movement->unit_cost)) / $totalQty, 2)
                        : $cost;
                } elseif ($out > 0 && in_array($movement->movement_type, ['purchase_cancellation', 'purchase_return', 'sales_return_reversal'], true)) {
                    $afterQty = round($quantity - $out, 3);
                    $cost = $afterQty > 0
                        ? max(0, round((($quantity * $cost) - ($out * (float) $movement->unit_cost)) / $afterQty, 2))
                        : $cost;
                } elseif ($in > 0 && $quantity <= 0 && (float) $movement->unit_cost > 0) {
                    $cost = (float) $movement->unit_cost;
                }

                $quantity = round($quantity + $in - $out, 3);
            }

            if ($movements->isEmpty() && $opening === null) {
                $cost = (float) $product->average_cost;
            }

            return [
                'product_id' => $product->id,
                'product' => $product->name,
                'sku' => $product->sku,
                'unit' => $product->unit,
                'sale_price' => (float) $product->sale_price,
                'minimum_stock' => (float) $product->minimum_stock_level,
                'opening_quantity' => $openingQty,
                'closing_quantity' => $quantity,
                'unit_cost' => round($cost, 2),
                'closing_value' => round($quantity * round($cost, 2), 2),
            ];
        });
    }

    public function preview(FinancialYear $year): array
    {
        $partyOpenings = FinancialYearPartyBalance::where('financial_year_id', $year->id)->get()
            ->groupBy('party_type')
            ->map(fn ($items) => $items->pluck('opening_balance', 'party_id'));

        $supplierOpenings = $partyOpenings->get('supplier', collect());
        $customerOpenings = $partyOpenings->get('customer', collect());

        $purchasesBySupplier = Purchase::where('financial_year_id', $year->id)
            ->where('status', 'completed')
            ->selectRaw('supplier_id, SUM(grand_total) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $viNetBySupplier = \App\Models\VendorInvoice::where('financial_year_id', $year->id)
            ->where('status', 'POSTED')
            ->selectRaw('supplier_id, SUM(due_minor) as due_minor')
            ->groupBy('supplier_id')
            ->pluck('due_minor', 'supplier_id')
            ->map(fn ($m) => round(((int) $m) / 100, 2));

        $paymentsBySupplier = Payment::where('financial_year_id', $year->id)
            ->where('payment_type', 'supplier_payment')
            ->where('is_reversed', false)
            ->selectRaw('supplier_id, SUM(amount) as total')
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id');

        $salesByCustomer = Sale::where('financial_year_id', $year->id)
            ->where('status', 'completed')
            ->selectRaw('customer_id, SUM(grand_total) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');

        $arCreditsByCustomer = \App\Models\SalesReturn::where('financial_year_id', $year->id)
            ->where('status', 'POSTED')
            ->where('refund_mode', 'AR_CREDIT')
            ->selectRaw('customer_id, SUM(total_credit_minor) as credit_minor')
            ->groupBy('customer_id')
            ->pluck('credit_minor', 'customer_id')
            ->map(fn ($m) => round(((int) $m) / 100, 2));

        $paymentsByCustomer = Payment::where('financial_year_id', $year->id)
            ->where('payment_type', 'customer_payment')
            ->where('is_reversed', false)
            ->selectRaw('customer_id, SUM(amount) as total')
            ->groupBy('customer_id')
            ->pluck('total', 'customer_id');

        $supplierQuery = Supplier::query()->orderBy('name');
        if ($year->status !== 'active') {
            $supplierIds = $supplierOpenings->keys()->merge($purchasesBySupplier->keys())->merge($viNetBySupplier->keys())->merge($paymentsBySupplier->keys())->unique()->values()->all();
            $supplierQuery->where(function ($nested) use ($year, $supplierIds) {
                $nested->whereDate('created_at', '<=', $year->end_date);
                if (! empty($supplierIds)) {
                    $nested->orWhereIn('id', $supplierIds);
                }
            });
        }
        $supplierBalances = $supplierQuery->get()->map(function ($supplier) use ($year, $supplierOpenings, $purchasesBySupplier, $viNetBySupplier, $paymentsBySupplier) {
            $hasOpening = $supplierOpenings->has($supplier->id);
            $opening = $hasOpening
                ? (float) $supplierOpenings->get($supplier->id)
                : ($year->status === 'active' ? (float) $supplier->opening_balance : 0.0);
            $purchases = (float) ($purchasesBySupplier->get($supplier->id) ?? 0) + (float) ($viNetBySupplier->get($supplier->id) ?? 0);
            $paid = (float) ($paymentsBySupplier->get($supplier->id) ?? 0);

            return [
                'party_id' => $supplier->id,
                'party' => $supplier->name,
                'opening' => round($opening, 2),
                'movement' => round($purchases - $paid, 2),
                'closing' => round($opening + $purchases - $paid, 2),
            ];
        });

        $customerQuery = Customer::query()->orderBy('name');
        if ($year->status !== 'active') {
            $customerIds = $customerOpenings->keys()->merge($salesByCustomer->keys())->merge($arCreditsByCustomer->keys())->merge($paymentsByCustomer->keys())->unique()->values()->all();
            $customerQuery->where(function ($nested) use ($year, $customerIds) {
                $nested->whereDate('created_at', '<=', $year->end_date);
                if (! empty($customerIds)) {
                    $nested->orWhereIn('id', $customerIds);
                }
            });
        }
        $customerBalances = $customerQuery->get()->map(function ($customer) use ($year, $customerOpenings, $salesByCustomer, $arCreditsByCustomer, $paymentsByCustomer) {
            $hasOpening = $customerOpenings->has($customer->id);
            $opening = $hasOpening
                ? (float) $customerOpenings->get($customer->id)
                : ($year->status === 'active' ? (float) $customer->opening_balance : 0.0);
            $sales = (float) ($salesByCustomer->get($customer->id) ?? 0) - (float) ($arCreditsByCustomer->get($customer->id) ?? 0);
            $received = (float) ($paymentsByCustomer->get($customer->id) ?? 0);

            return [
                'party_id' => $customer->id,
                'party' => $customer->name,
                'opening' => round($opening, 2),
                'movement' => round($sales - $received, 2),
                'closing' => round($opening + $sales - $received, 2),
            ];
        });

        $stockBalances = $this->calculateStockPosition($year)->map(fn ($row) => [
            'product_id' => $row['product_id'],
            'product' => $row['product'],
            'sku' => $row['sku'],
            'closing_quantity' => $row['closing_quantity'],
            'unit_cost' => $row['unit_cost'],
            'closing_value' => $row['closing_value'],
        ]);

        $accountOpenings = FinancialYearAccountBalance::where('financial_year_id', $year->id)
            ->pluck('opening_balance', 'account_key');

        $accountFlows = Payment::where('financial_year_id', $year->id)
            ->where('is_reversed', false)
            ->selectRaw("payment_method, SUM(CASE WHEN payment_type = 'customer_payment' THEN amount ELSE 0 END) as received, SUM(CASE WHEN payment_type != 'customer_payment' THEN amount ELSE 0 END) as paid")
            ->groupBy('payment_method')
            ->get()
            ->keyBy('payment_method');

        $accounts = collect(['cash', 'bank_transfer', 'card', 'other'])->map(function ($method) use ($accountOpenings, $accountFlows) {
            $opening = (float) ($accountOpenings->get($method) ?? 0);
            $flow = $accountFlows->get($method);
            $received = (float) ($flow->received ?? 0);
            $paid = (float) ($flow->paid ?? 0);

            return [
                'account_key' => $method,
                'opening' => round($opening, 2),
                'received' => round($received, 2),
                'paid' => round($paid, 2),
                'closing' => round($opening + $received - $paid, 2),
            ];
        });

        return [
            'supplier_balances' => $supplierBalances,
            'customer_balances' => $customerBalances,
            'stock_balances' => $stockBalances,
            'account_balances' => $accounts,
            'summary' => [
                'supplier_payables' => round((float) $supplierBalances->sum('closing'), 2),
                'customer_receivables' => round((float) $customerBalances->sum('closing'), 2),
                'inventory_quantity' => round((float) $stockBalances->sum('closing_quantity'), 3),
                'inventory_value' => round((float) $stockBalances->sum('closing_value'), 2),
                'cash_bank_balance' => round((float) $accounts->sum('closing'), 2),
                'purchases' => round((float) $purchasesBySupplier->sum(), 2),
                'sales' => round((float) $salesByCustomer->sum(), 2),
                'expenses' => round((float) Expense::where('financial_year_id', $year->id)->where('status', 'posted')->sum('amount'), 2),
            ],
        ];
    }

    public function close(FinancialYear $year, int $userId): FinancialYear
    {
        return DB::transaction(function () use ($year, $userId) {
            $year = FinancialYear::query()->lockForUpdate()->findOrFail($year->id);
            if ($year->status !== 'active') {
                throw ValidationException::withMessages(['financial_year' => 'This fiscal year is already closed.']);
            }
            if (today()->lt($year->end_date)) {
                throw ValidationException::withMessages(['financial_year' => 'This fiscal year cannot be closed before '.$year->end_date->format('d M Y').'.']);
            }

            $preview = $this->preview($year);
            $nextStart = $year->end_date->copy()->addDay();
            $nextEnd = $nextStart->copy()->addYear()->subDay();
            $year->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $userId, 'closing_summary' => $preview['summary']]);
            $next = FinancialYear::create(['name' => $nextStart->year.'-'.$nextEnd->year, 'start_date' => $nextStart, 'end_date' => $nextEnd, 'status' => 'active']);

            foreach ($preview['supplier_balances'] as $row) {
                FinancialYearPartyBalance::create(['financial_year_id' => $next->id, 'party_type' => 'supplier', 'party_id' => $row['party_id'], 'opening_balance' => $row['closing']]);
                Supplier::whereKey($row['party_id'])->update(['opening_balance' => $row['closing']]);
            }
            foreach ($preview['customer_balances'] as $row) {
                FinancialYearPartyBalance::create(['financial_year_id' => $next->id, 'party_type' => 'customer', 'party_id' => $row['party_id'], 'opening_balance' => $row['closing']]);
                Customer::whereKey($row['party_id'])->update(['opening_balance' => $row['closing']]);
            }
            foreach ($preview['stock_balances'] as $row) {
                FinancialYearStockBalance::create(['financial_year_id' => $next->id, 'product_id' => $row['product_id'], 'opening_quantity' => $row['closing_quantity'], 'opening_unit_cost' => $row['unit_cost'], 'opening_value' => $row['closing_value']]);
            }
            foreach ($preview['account_balances'] as $row) {
                FinancialYearAccountBalance::create(['financial_year_id' => $next->id, 'account_key' => $row['account_key'], 'opening_balance' => $row['closing']]);
            }

            $periodService = app(\App\Domain\Accounting\Services\FiscalPeriodService::class);
            $this->postYearEndClosingJournal($year, $userId);
            $periodService->lockAllForFinancialYear($year, $userId);
            $periodService->ensurePeriodsForYear($next);

            app(FinancialYearContext::class)->set($next);

            return $year->fresh(['closedBy:id,name']);
        });
    }

    /**
     * Post a balanced YEAR_END_CLOSING journal transferring net P&L (Revenue, COGS, Expenses)
     * into Retained Earnings (3020-01-001) on the fiscal year end date before locking periods.
     */
    private function postYearEndClosingJournal(FinancialYear $year, int $userId): void
    {
        app(\App\Domain\Accounting\Services\ChartOfAccountsService::class)->ensureSeededForActiveCompany();

        $pnlClasses = [
            \App\Domain\Accounting\Enums\AccountClass::REVENUE->value,
            \App\Domain\Accounting\Enums\AccountClass::COGS->value,
            \App\Domain\Accounting\Enums\AccountClass::EXPENSE->value,
        ];

        $accounts = \App\Models\ChartOfAccount::where('is_postable', true)
            ->whereIn('account_class', $pnlClasses)
            ->get()
            ->keyBy('id');

        if ($accounts->isEmpty()) {
            return;
        }

        $aggregates = \App\Models\LedgerEntry::query()
            ->join('transactions', 'transactions.id', '=', 'ledger_entries.transaction_id')
            ->whereIn('ledger_entries.account_id', $accounts->keys())
            ->whereDate('ledger_entries.posting_date', '>=', $year->start_date->toDateString())
            ->whereDate('ledger_entries.posting_date', '<=', $year->end_date->toDateString())
            ->where('transactions.event_type', '!=', 'YEAR_END_CLOSING')
            ->selectRaw('ledger_entries.account_id, COALESCE(SUM(ledger_entries.debit_minor), 0) as d, COALESCE(SUM(ledger_entries.credit_minor), 0) as c')
            ->groupBy('ledger_entries.account_id')
            ->get();

        $builder = \App\Domain\Accounting\DTO\JournalEntryBuilder::forEvent(
            eventType: 'YEAR_END_CLOSING',
            postingDate: $year->end_date->toDateString(),
            idempotencyKey: "fy_close:{$year->id}:v1",
            createdBy: $userId,
        )
            ->channel(\App\Domain\Accounting\Enums\PostingChannel::CLOSING)
            ->allowSoftClosed(true)
            ->source('financial_year', $year->id)
            ->description("Fiscal Year {$year->name} closing entry to Retained Earnings")
            ->auditSnapshot(['financial_year_id' => $year->id, 'financial_year' => $year->name]);

        $netCreditToRetained = 0;
        $lineCount = 0;

        foreach ($aggregates as $agg) {
            $debit = (int) $agg->d;
            $credit = (int) $agg->c;
            $diff = $credit - $debit; // positive = net credit balance (e.g. Revenue), negative = net debit balance (e.g. COGS/Expense)
            if ($diff === 0) {
                continue;
            }
            $acc = $accounts->get((int) $agg->account_id);
            if (! $acc) {
                continue;
            }
            if ($diff > 0) {
                $builder->debit($acc, $diff, null, null, "Close {$acc->account_code} ({$year->name})");
                $netCreditToRetained += $diff;
            } else {
                $abs = abs($diff);
                $builder->credit($acc, $abs, null, null, "Close {$acc->account_code} ({$year->name})");
                $netCreditToRetained -= $abs;
            }
            $lineCount++;
        }

        if ($lineCount === 0) {
            return;
        }

        if ($netCreditToRetained > 0) {
            $builder->credit(
                \App\Domain\Accounting\Enums\SystemAccountTag::RETAINED_EARNINGS,
                $netCreditToRetained,
                null,
                null,
                "Net profit transferred to Retained Earnings ({$year->name})"
            );
        } elseif ($netCreditToRetained < 0) {
            $builder->debit(
                \App\Domain\Accounting\Enums\SystemAccountTag::RETAINED_EARNINGS,
                abs($netCreditToRetained),
                null,
                null,
                "Net loss transferred to Retained Earnings ({$year->name})"
            );
        }

        app(\App\Domain\Accounting\Services\AccountingPostingService::class)->post($builder);
    }

    public function updateAccountOpenings(FinancialYear $year, array $balances): array
    {
        DB::transaction(function () use ($year, $balances) {
            $locked = $this->lockActive();
            if ($locked->id !== $year->id) {
                throw ValidationException::withMessages(['financial_year' => 'Only the current open fiscal year can be adjusted.']);
            }
            foreach ($balances as $row) {
                FinancialYearAccountBalance::updateOrCreate(['financial_year_id' => $year->id, 'account_key' => $row['account_key']], ['opening_balance' => $row['opening_balance']]);
            }
        });

        return $this->preview($year);
    }

    public function lockActive(): FinancialYear
    {
        $year = FinancialYear::query()->lockForUpdate()->findOrFail(app(FinancialYearContext::class)->requireId());
        if ($year->status !== 'active') {
            throw ValidationException::withMessages(['financial_year' => 'The fiscal year was closed before this entry could be posted. Refresh and use the new session.']);
        }

        return $year;
    }

    public function partyOpening(FinancialYear $year, string $type, int $partyId, float $fallback = 0): float
    {
        $value = FinancialYearPartyBalance::where('financial_year_id', $year->id)->where('party_type', $type)->where('party_id', $partyId)->value('opening_balance');

        return $value === null ? ($year->status === 'active' ? $fallback : 0.0) : (float) $value;
    }

    private function seedOpeningBalances(FinancialYear $year): void
    {
        foreach (Supplier::all() as $supplier) {
            FinancialYearPartyBalance::firstOrCreate(['financial_year_id' => $year->id, 'party_type' => 'supplier', 'party_id' => $supplier->id], ['opening_balance' => (float) $supplier->opening_balance]);
        }
        foreach (Customer::all() as $customer) {
            FinancialYearPartyBalance::firstOrCreate(['financial_year_id' => $year->id, 'party_type' => 'customer', 'party_id' => $customer->id], ['opening_balance' => (float) $customer->opening_balance]);
        }
        foreach (Product::all() as $product) {
            FinancialYearStockBalance::firstOrCreate(['financial_year_id' => $year->id, 'product_id' => $product->id], ['opening_quantity' => (float) $product->current_stock, 'opening_unit_cost' => (float) $product->average_cost, 'opening_value' => round((float) $product->current_stock * (float) $product->average_cost, 2)]);
        }
        foreach (['cash', 'bank_transfer', 'card', 'other'] as $method) {
            FinancialYearAccountBalance::firstOrCreate(['financial_year_id' => $year->id, 'account_key' => $method], ['opening_balance' => 0]);
        }
    }
}
