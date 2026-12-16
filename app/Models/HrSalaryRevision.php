<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrSalaryRevision extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'previous_base_minor' => 'integer',
            'new_base_minor' => 'integer',
            'increment_minor' => 'integer',
            'increment_percent' => 'float',
            'previous_stipend_minor' => 'integer',
            'new_stipend_minor' => 'integer',
            'per_day_minor' => 'integer',
            'per_hour_minor' => 'integer',
            'effective_date' => 'date',
            'is_bulk_batch' => 'boolean',
            'approved_at' => 'datetime',
            'applied_at' => 'datetime',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
