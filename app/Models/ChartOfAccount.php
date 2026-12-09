<?php

namespace App\Models;

use App\Domain\Accounting\Enums\{AccountClass, NormalBalance, SubledgerType, SystemAccountTag};
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

class ChartOfAccount extends Model
{
    use BelongsToCompany;

    protected $table = 'chart_of_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'account_class' => AccountClass::class,
            'normal_balance' => NormalBalance::class,
            'required_subledger_type' => SubledgerType::class,
            'is_postable' => 'boolean',
            'is_control_account' => 'boolean',
            'is_active' => 'boolean',
            'level' => 'integer',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('account_code');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }

    public static function byTag(SystemAccountTag|string $tag): self
    {
        $slug = $tag instanceof SystemAccountTag ? $tag->value : $tag;

        return static::where('system_tag', $slug)->firstOrFail();
    }
}
