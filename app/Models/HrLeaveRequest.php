<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrLeaveRequest extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected $appends = ['attachment_url'];

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'is_half_day' => 'boolean',
            'total_days' => 'float',
            'hod_at' => 'datetime',
            'hr_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(HrLeaveType::class, 'leave_type_id');
    }

    public function hodActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hod_by');
    }

    public function hrActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hr_by');
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }

    public function getAttachmentUrlAttribute(): ?string
    {
        if (! $this->attachment_path) {
            return null;
        }

        return \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'hr.leaves.attachment',
            now()->addMinutes(60),
            ['leaveRequestId' => $this->id]
        );
    }
}
