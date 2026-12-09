<?php

namespace App\Models;

use App\Domain\Accounting\Enums\{EntryType, SubledgerType};
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostingRuleLine extends Model
{
    use BelongsToCompany;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'line_order' => 'integer',
            'entry_type' => EntryType::class,
            'subledger_type' => SubledgerType::class,
            'is_optional' => 'boolean',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(PostingRule::class, 'posting_rule_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'account_id');
    }
}
