<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyLedgerChain extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'company_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'last_transaction_id' => 'integer',
            'sequence_no' => 'integer',
            'updated_at' => 'datetime',
        ];
    }
}
