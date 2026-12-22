<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class HrFinalSettlement extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected $appends = ['all_cleared', 'pending_clearances_count'];

    protected function casts(): array
    {
        return [
            'notice_date' => 'date',
            'last_working_date' => 'date',
            'payment_date' => 'date',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'notice_period_days' => 'integer',
            'notice_served_days' => 'integer',
            'notice_shortfall_days' => 'integer',
            'waive_notice_shortfall' => 'boolean',
            'tenure_days' => 'integer',
            'base_salary_snapshot_minor' => 'integer',
            'per_day_rate_minor' => 'integer',
            'unpaid_salary_days' => 'float',
            'unpaid_salary_minor' => 'integer',
            'encashable_leave_days' => 'float',
            'leave_encashment_minor' => 'integer',
            'gratuity_eligible' => 'boolean',
            'gratuity_years' => 'float',
            'gratuity_minor' => 'integer',
            'other_earnings_minor' => 'integer',
            'total_earnings_minor' => 'integer',
            'loan_recovery_minor' => 'integer',
            'notice_shortfall_deduction_minor' => 'integer',
            'tax_deduction_minor' => 'integer',
            'other_deductions_minor' => 'integer',
            'total_deductions_minor' => 'integer',
            'net_payable_minor' => 'integer',
            'paid_bank_minor' => 'integer',
            'paid_cash_minor' => 'integer',
            'breakdown_json' => 'array',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function payrollSession(): BelongsTo
    {
        return $this->belongsTo(PayrollSession::class);
    }

    public function clearances(): HasMany
    {
        return $this->hasMany(HrExitClearance::class, 'final_settlement_id')->orderBy('id');
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }

    public function paymentGlTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'payment_gl_transaction_id');
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function getPendingClearancesCountAttribute(): int
    {
        if ($this->relationLoaded('clearances')) {
            return $this->clearances->where('status', 'PENDING')->count();
        }

        return $this->clearances()->where('status', 'PENDING')->count();
    }

    public function getAllClearedAttribute(): bool
    {
        if ($this->relationLoaded('clearances')) {
            return $this->clearances->isNotEmpty() && $this->clearances->where('status', 'PENDING')->isEmpty();
        }

        return $this->clearances()->exists() && ! $this->clearances()->where('status', 'PENDING')->exists();
    }
}
