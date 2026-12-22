<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class PurchaseReturn extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'reversed_at' => 'datetime',
            'total_inventory_minor' => 'integer',
            'total_variance_minor' => 'integer',
            'total_return_minor' => 'integer',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function receivingOrder(): BelongsTo
    {
        return $this->belongsTo(ReceivingOrder::class);
    }

    public function vendorInvoice(): BelongsTo
    {
        return $this->belongsTo(VendorInvoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }

    public function reversalTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'reversal_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
