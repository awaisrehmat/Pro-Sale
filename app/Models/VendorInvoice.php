<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class VendorInvoice extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'grni_matched_minor' => 'integer',
            'variance_minor' => 'integer',
            'tax_minor' => 'integer',
            'grand_total_minor' => 'integer',
            'paid_minor' => 'integer',
            'returned_minor' => 'integer',
            'due_minor' => 'integer',
        ];
    }

    public function receivingOrder(): BelongsTo
    {
        return $this->belongsTo(ReceivingOrder::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(VendorInvoiceItem::class);
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }
}
