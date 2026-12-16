<?php

namespace App\Models;

use App\Models\Concerns\{BelongsToCompany, BelongsToFinancialYear};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class EmployeeLoan extends Model
{
    use BelongsToCompany, BelongsToFinancialYear;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'disbursed_date' => 'date',
            'principal_minor' => 'integer',
            'installment_minor' => 'integer',
            'remaining_minor' => 'integer',
            'total_repaid_minor' => 'integer',
            'target_period_year' => 'integer',
            'target_period_month' => 'integer',
        ];
    }

    public function payrollSession(): BelongsTo
    {
        return $this->belongsTo(PayrollSession::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(EmployeeLoanRepayment::class)->latest('repayment_date')->latest('id');
    }
}
