<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HrBiometricDevice extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected $hidden = ['password_encrypted', 'api_token_encrypted'];

    protected function casts(): array
    {
        return [
            'password_encrypted' => 'encrypted',
            'api_token_encrypted' => 'encrypted',
            'last_synced_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(HrLocation::class, 'location_id');
    }
}
