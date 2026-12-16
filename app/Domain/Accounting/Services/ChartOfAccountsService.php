<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\{AccountClass, NormalBalance, SubledgerType};
use App\Models\ChartOfAccount;
use Database\Seeders\{ChartOfAccountsSeeder, PostingRulesSeeder};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChartOfAccountsService
{
    public function ensureSeededForActiveCompany(): void
    {
        if (! ChartOfAccount::query()->exists()) {
            ChartOfAccountsSeeder::seedForActiveCompany();
            PostingRulesSeeder::seedForActiveCompany();
        }
    }

    public function create(array $data): ChartOfAccount
    {
        return DB::transaction(function () use ($data) {
            $parent = ! empty($data['parent_id'])
                ? ChartOfAccount::findOrFail($data['parent_id'])
                : null;

            $class = $parent
                ? $parent->account_class
                : AccountClass::from($data['account_class']);

            if ($parent && isset($data['account_class']) && $data['account_class'] !== $parent->account_class->value) {
                throw ValidationException::withMessages([
                    'account_class' => "Child account class must match parent class ({$parent->account_class->value}).",
                ]);
            }

            $normal = isset($data['normal_balance'])
                ? NormalBalance::from($data['normal_balance'])
                : $class->defaultNormalBalance();

            $account = ChartOfAccount::create([
                'parent_id' => $parent?->id,
                'account_code' => $data['account_code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'account_class' => $class,
                'normal_balance' => $normal,
                'level' => $parent ? $parent->level + 1 : 1,
                'path' => '/',
                'is_postable' => $data['is_postable'] ?? true,
                'is_control_account' => $data['is_control_account'] ?? false,
                'required_subledger_type' => ! empty($data['required_subledger_type'])
                    ? SubledgerType::from($data['required_subledger_type'])
                    : null,
                'legacy_account_code' => $data['legacy_account_code'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $path = ($parent ? rtrim($parent->path, '/') : '').'/'.$account->id.'/';
            $account->update(['path' => $path]);

            return $account->fresh('parent');
        });
    }
}
