<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class Project extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'target_end_date' => 'date',
            'actual_end_date' => 'date',
            'contract_value_minor' => 'integer',
            'budget_cost_minor' => 'integer',
            'actual_revenue_minor' => 'integer',
            'actual_cost_minor' => 'integer',
            'progress_percent' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(HrDepartment::class, 'department_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'manager_employee_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(HrLocation::class, 'location_id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class)->orderBy('due_date')->orderBy('id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(ProjectEntry::class)->latest('entry_date')->latest('id');
    }
}
