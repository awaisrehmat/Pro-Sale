<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class SalesReturn extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'reversed_at' => 'datetime',
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'total_credit_minor' => 'integer',
            'total_cogs_minor' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class);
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
}
