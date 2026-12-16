<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrAttendanceRecord extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attendance_date' => 'date',
            'check_in' => 'datetime',
            'check_out' => 'datetime',
            'overtime_decided_at' => 'datetime',
            'late_minutes' => 'integer',
            'early_out_minutes' => 'integer',
            'worked_minutes' => 'integer',
            'grace_used_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'overtime_approved_minutes' => 'integer',
            'is_locked' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function roster(): BelongsTo
    {
        return $this->belongsTo(HrRoster::class, 'roster_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(HrShift::class, 'shift_id');
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    public function overtimeDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'overtime_decided_by');
    }
}
