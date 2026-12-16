<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollItem extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'base_salary_minor' => 'integer',
            'stipend_minor' => 'integer',
            'allowances_minor' => 'integer',
            'fuel_welfare_minor' => 'integer',
            'bonus_arrears_minor' => 'integer',
            'overtime_minutes' => 'integer',
            'overtime_pay_minor' => 'integer',
            'gross_salary_minor' => 'integer',
            'absent_days' => 'integer',
            'late_days' => 'integer',
            'attendance_deduction_minor' => 'integer',
            'loan_deduction_minor' => 'integer',
            'tax_deduction_minor' => 'integer',
            'eobi_deduction_minor' => 'integer',
            'pf_employee_minor' => 'integer',
            'pf_employer_minor' => 'integer',
            'other_deductions_minor' => 'integer',
            'net_salary_minor' => 'integer',
            'distributed_at' => 'datetime',
            'breakdown_json' => 'array',
        ];
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employeeLoan(): BelongsTo
    {
        return $this->belongsTo(EmployeeLoan::class);
    }

    public function releaseGlTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'release_gl_transaction_id');
    }
}
