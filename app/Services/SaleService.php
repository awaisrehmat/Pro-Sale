<?php

namespace App\Services;

use App\Models\{Payment, Product, Sale};
use App\Support\Numbers;
use App\Tenancy\FinancialYearContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(private StockService $stock) {}

    public function create(array $data, int $userId): Sale
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            $subtotal = 0.0;
            foreach ($data['items'] as $index => $item) {
                $gross = round((float) $item['quantity'] * (float) $item['unit_price'], 2);
                $itemDiscount = round((float) ($item['discount'] ?? 0), 2);
                if ($itemDiscount > $gross) {
                    throw ValidationException::withMessages(["items.{$index}.discount" => 'Item discount cannot exceed line gross amount.']);
                }
                $subtotal = round($subtotal + ($gross - $itemDiscount), 2);
            }

            $headerDiscount = round((float) ($data['discount'] ?? 0), 2);
            if ($headerDiscount > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'Discount cannot exceed subtotal.']);
            }

            $tax = round((float) ($data['tax'] ?? 0), 2);
            $total = round($subtotal - $headerDiscount + $tax, 2);
            $paid = round((float) ($data['paid_amount'] ?? 0), 2);
            if ($paid > $total) {
                throw ValidationException::withMessages(['paid_amount' => 'Paid amount cannot exceed grand total.']);
            }

            $due = round($total - $paid, 2);
            $sale = Sale::create([
                ...Arr::except($data, 'items'),
                'sale_number' => Numbers::next('SI', $data['sale_date']),
                'subtotal' => $subtotal,
                'discount' => $headerDiscount,
                'tax' => $tax,
                'grand_total' => $total,
                'paid_amount' => $paid,
                'due_amount' => $due,
                'payment_status' => $paid <= 0 ? 'unpaid' : ($due > 0 ? 'partial' : 'paid'),
                'status' => 'completed',
                'created_by' => $userId,
            ]);

            foreach ($data['items'] as $item) {
                $p = Product::query()->lockForUpdate()->where('is_active', true)->findOrFail($item['product_id']);
                $qty = (float) $item['quantity'];
                if ($qty > (float) $p->current_stock) {
                    throw ValidationException::withMessages(['items' => "Only {$p->current_stock} units of {$p->name} are available."]);
                }
                $itemDiscount = round((float) ($item['discount'] ?? 0), 2);
                $line = round($qty * (float) $item['unit_price'] - $itemDiscount, 2);
                $sale->items()->create([
                    'product_id' => $p->id,
                    'quantity' => $qty,
                    'unit_price' => $item['unit_price'],
                    'discount' => $itemDiscount,
                    'line_total' => $line,
                    'unit_cost' => $p->average_cost,
                ]);
                $this->stock->move($p, 0, $qty, 'sale', $sale, $sale->sale_number, (float) $p->average_cost, $userId, null, $data['sale_date']);
            }

            if ($paid > 0) {
                Payment::create([
                    'payment_number' => Numbers::next('RV', $data['sale_date']),
                    'payment_date' => $data['sale_date'],
                    'payment_type' => 'customer_payment',
                    'customer_id' => $sale->customer_id,
                    'sale_id' => $sale->id,
                    'amount' => $paid,
                    'payment_method' => $data['payment_method'],
                    'created_by' => $userId,
                ]);
            }

            return $sale->load('customer', 'items.product', 'payments');
        });
    }

    public function cancel(Sale $sale, int $userId): Sale
    {
        return DB::transaction(function () use ($sale, $userId) {
            $year = app(FinancialYearService::class)->lockActive();
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($sale->financial_year_id !== app(FinancialYearContext::class)->requireId()) {
                throw ValidationException::withMessages(['status' => 'A sale from a closed financial year cannot be cancelled.']);
            }
            if ($sale->status === 'cancelled') {
                throw ValidationException::withMessages(['status' => 'Sale is already cancelled.']);
            }

            $today = now()->toDateString();
            $start = $year->start_date->toDateString();
            $end = $year->end_date->toDateString();
            $movementDate = $today < $start ? $start : ($today > $end ? $end : $today);

            foreach ($sale->items as $item) {
                $p = Product::query()->lockForUpdate()->findOrFail($item->product_id);
                $this->stock->move($p, (float) $item->quantity, 0, 'sale_cancellation', $sale, $sale->sale_number, (float) $item->unit_cost, $userId, null, $movementDate);
            }

            $sale->payments()->update(['is_reversed' => true]);
            $sale->update(['status' => 'cancelled']);

            return $sale->fresh(['customer', 'items.product', 'payments']);
        });
    }
}
