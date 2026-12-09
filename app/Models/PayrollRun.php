<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class PayrollRun extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period_year' => 'integer',
            'period_month' => 'integer',
            'posting_date' => 'date',
            'total_gross_minor' => 'integer',
            'total_loan_deduction_minor' => 'integer',
            'total_net_payable_minor' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }

    public function paymentGlTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'payment_gl_transaction_id');
    }
}
