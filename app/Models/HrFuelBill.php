<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrFuelBill extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'bill_date' => 'date',
            'rate_per_liter_minor' => 'integer',
            'total_liters' => 'float',
            'total_amount_minor' => 'integer',
            'quota_liters_snapshot' => 'float',
            'exceeds_quota' => 'boolean',
            'items_json' => 'array',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function allowance(): BelongsTo
    {
        return $this->belongsTo(HrFuelAllowance::class, 'fuel_allowance_id');
    }

    public function payrollSession(): BelongsTo
    {
        return $this->belongsTo(PayrollSession::class);
    }

    public function payrollAdjustment(): BelongsTo
    {
        return $this->belongsTo(HrPayrollAdjustment::class, 'payroll_adjustment_id');
    }

    public function glTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'gl_transaction_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }
}
