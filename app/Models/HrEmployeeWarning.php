<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrEmployeeWarning extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'incident_date' => 'date',
            'issue_date' => 'date',
            'fine_minor' => 'integer',
            'acknowledged_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function warningReason(): BelongsTo
    {
        return $this->belongsTo(HrWarningReason::class, 'warning_reason_id');
    }

    public function payrollAdjustment(): BelongsTo
    {
        return $this->belongsTo(HrPayrollAdjustment::class, 'payroll_adjustment_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
