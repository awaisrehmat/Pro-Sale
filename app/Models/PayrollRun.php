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
            'hr_approved_at' => 'datetime',
            'finance_approved_at' => 'datetime',
            'distributed_at' => 'datetime',
            'total_gross_minor' => 'integer',
            'total_allowances_minor' => 'integer',
            'total_overtime_minor' => 'integer',
            'total_bonuses_arrears_minor' => 'integer',
            'total_attendance_deduction_minor' => 'integer',
            'total_loan_deduction_minor' => 'integer',
            'total_tax_minor' => 'integer',
            'total_eobi_minor' => 'integer',
            'total_pf_employee_minor' => 'integer',
            'total_pf_employer_minor' => 'integer',
            'total_other_deductions_minor' => 'integer',
            'total_net_payable_minor' => 'integer',
            'total_held_minor' => 'integer',
        ];
    }

    public function payrollSession(): BelongsTo
    {
        return $this->belongsTo(PayrollSession::class);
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

    public function hrApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_approved_by');
    }

    public function financeApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finance_approved_by');
    }

    public function distributor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'distributed_by');
    }
}
