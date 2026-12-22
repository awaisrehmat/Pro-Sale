<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Http\Controllers\Controller;
use App\Models\{ChartOfAccount, PostingRule};
use App\Support\TenantRule;
use Illuminate\Http\Request;

class ChartOfAccountsController extends Controller
{
    public function index(ChartOfAccountsService $service)
    {
        $service->ensureSeededForActiveCompany();

        return $this->ok(ChartOfAccount::with('parent:id,account_code,name')->orderBy('account_code')->get());
    }

    public function store(Request $request, ChartOfAccountsService $service)
    {
        $service->ensureSeededForActiveCompany();
        $data = $request->validate([
            'parent_id' => ['nullable', TenantRule::exists('chart_of_accounts')],
            'account_code' => ['required', 'string', 'max:32', TenantRule::unique('chart_of_accounts', 'account_code')],
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:255'],
            'account_class' => ['required_without:parent_id', 'nullable', 'in:ASSET,LIABILITY,EQUITY,REVENUE,COGS,EXPENSE'],
            'normal_balance' => ['nullable', 'in:DEBIT,CREDIT'],
            'is_postable' => ['boolean'],
            'is_control_account' => ['boolean'],
            'required_subledger_type' => ['nullable', 'in:VENDOR,CUSTOMER,EMPLOYEE,BANK'],
            'legacy_account_code' => ['nullable', 'string', 'max:64'],
            'is_active' => ['boolean'],
        ]);

        return $this->ok($service->create($data), 'Account created successfully.', 201);
    }

    public function update(Request $request, ChartOfAccount $account)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:255'],
            'legacy_account_code' => ['nullable', 'string', 'max:64'],
            'is_active' => ['boolean'],
        ]);

        if ($account->system_tag !== null && array_key_exists('is_active', $data) && ! $data['is_active']) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'is_active' => ["System control account {$account->account_code} ({$account->system_tag}) cannot be deactivated."],
            ]);
        }

        $account->update($data);

        return $this->ok($account->fresh('parent:id,account_code,name'), 'Account updated successfully.');
    }

    public function postingRules(ChartOfAccountsService $service)
    {
        $service->ensureSeededForActiveCompany();

        return $this->ok(PostingRule::with('lines')->orderBy('rule_code')->get(), 'Posting rules retrieved.');
    }

    private function ok($data, string $message = 'Chart of accounts retrieved.', int $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
