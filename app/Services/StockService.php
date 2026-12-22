<?php

namespace App\Services;

use App\Domain\Accounting\Services\{AccountingPostingService, ChartOfAccountsService, PostingRuleEngine};
use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Product, StockAdjustment, StockMovement};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockService
{
    public function move(Product $product, float $in, float $out, string $type, object $reference, string $number, float $cost, int $userId, ?string $notes = null, ?string $movementDate = null): void
    {
        $before = (float) $product->current_stock;
        $after = round($before + $in - $out, 3);
        if ($after < 0) {
            throw ValidationException::withMessages(['quantity' => "Only {$before} units of {$product->name} are available."]);
        }
        $product->update(['current_stock' => $after]);
        StockMovement::create([
            'product_id' => $product->id,
            'movement_date' => $movementDate ?: now()->toDateString(),
            'movement_type' => $type,
            'reference_type' => $reference::class,
            'reference_id' => $reference->id,
            'reference_number' => $number,
            'quantity_in' => $in,
            'quantity_out' => $out,
            'stock_before' => $before,
            'stock_after' => $after,
            'unit_cost' => $cost,
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }

    public function adjust(array $data, int $userId): StockAdjustment
    {
        return DB::transaction(function () use ($data, $userId) {
            app(FinancialYearService::class)->lockActive();
            app(ChartOfAccountsService::class)->ensureSeededForActiveCompany();

            $p = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
            $a = StockAdjustment::create([
                'product_id' => $p->id,
                'adjustment_date' => $data['adjustment_date'],
                'adjustment_type' => $data['adjustment_type'],
                'quantity' => $data['quantity'],
                'reason' => $data['reason'],
                'created_by' => $userId,
            ]);

            $increase = $data['adjustment_type'] === 'increase';
            $qty = (float) $data['quantity'];
            $avgCost = (float) $p->average_cost;
            $refNumber = 'ADJ-'.str_pad((string) $a->id, 6, '0', STR_PAD_LEFT);

            $this->move(
                $p,
                $increase ? $qty : 0,
                $increase ? 0 : $qty,
                $increase ? 'positive_adjustment' : 'negative_adjustment',
                $a,
                $refNumber,
                $avgCost,
                $userId,
                $data['reason'],
                $data['adjustment_date'],
            );

            $valueMinor = Money::multiplyQuantityByUnitMinor($qty, Money::fromDecimal($avgCost)->minor)->minor;
            if ($valueMinor > 0) {
                $isOpening = ! empty($data['is_opening_stock']) && $increase;
                if ($isOpening) {
                    $builder = \App\Domain\Accounting\DTO\JournalEntryBuilder::forEvent(
                        eventType: 'OPENING_STOCK_POSTED',
                        postingDate: $data['adjustment_date'],
                        idempotencyKey: "stock_adjustment:{$a->id}:v1",
                        createdBy: $userId,
                    )
                        ->channel(\App\Domain\Accounting\Enums\PostingChannel::SYSTEM)
                        ->source('stock_adjustment', $a->id)
                        ->description("Opening inventory {$refNumber} ({$p->sku}): {$data['reason']}")
                        ->debit(\App\Domain\Accounting\Enums\SystemAccountTag::INVENTORY_ASSET, $valueMinor, null, null, "Opening stock ({$p->sku})")
                        ->credit(\App\Domain\Accounting\Enums\SystemAccountTag::OPENING_EQUITY, $valueMinor, null, null, "Opening stock equity offset ({$p->sku})");
                    $tx = app(AccountingPostingService::class)->post($builder);
                } else {
                    $tx = app(AccountingPostingService::class)->post(
                        app(PostingRuleEngine::class)->buildFromRule(
                            ruleCode: $increase ? 'STOCK_ADJUST_IN' : 'STOCK_ADJUST_OUT',
                            amounts: ['adjustment_value' => $valueMinor],
                            context: [
                                'source_document_type' => 'stock_adjustment',
                                'source_document_id' => $a->id,
                                'description' => "Stock adjustment {$refNumber} ({$p->sku}): {$data['reason']}",
                                'audit_snapshot' => [
                                    'reference' => $refNumber,
                                    'product_id' => $p->id,
                                    'adjustment_type' => $data['adjustment_type'],
                                    'quantity' => $qty,
                                    'value_minor' => $valueMinor,
                                ],
                            ],
                            postingDate: $data['adjustment_date'],
                            idempotencyKey: "stock_adjustment:{$a->id}:v1",
                            createdBy: $userId,
                        )
                    );
                }
                $a->update(['gl_transaction_id' => $tx->id]);
            }

            return $a;
        });
    }
}
