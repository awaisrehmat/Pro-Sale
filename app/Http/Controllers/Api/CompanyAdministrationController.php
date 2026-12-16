<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Company, Customer, ExpenseCategory, ProductCategory, ProductSubcategory, Setting, UnitOfMeasurement};
use App\Services\FinancialYearService;
use App\Tenancy\{CompanyContext, FinancialYearContext};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CompanyAdministrationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return $this->ok($user->companies()->orderBy('name')->get(['companies.id', 'companies.name', 'companies.code', 'companies.is_active']));
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->is_group_admin, 403);
        $d = $request->validate([
            'name' => 'required|string|max:120',
            'code' => ['required', 'alpha_dash', 'max:40', Rule::unique('companies')->where('group_id', $request->user()->group_id)],
        ]);

        $context = app(CompanyContext::class);
        $yearContext = app(FinancialYearContext::class);
        $originalCompany = $context->company();
        $originalYear = $yearContext->financialYear();

        try {
            $company = DB::transaction(function () use ($d, $request, $context) {
                $company = Company::create([...$d, 'group_id' => $request->user()->group_id, 'is_active' => true]);
                $company->users()->attach($request->user()->id);
                $context->set($company);
                app(FinancialYearService::class)->ensureCurrent($company);

                Customer::create(['name' => 'Walk-in Customer', 'is_walk_in' => true, 'is_active' => true, 'opening_balance' => 0]);

                foreach ([
                    'company_name' => $company->name,
                    'company_tagline' => 'Unified HRMS, Payroll, Supply Chain & Finance',
                    'company_address' => '',
                    'company_phone' => '',
                    'company_email' => '',
                    'company_website' => '',
                    'company_tax_number' => '',
                    'company_logo' => '',
                    'currency' => 'PKR',
                ] as $key => $value) {
                    Setting::create(compact('key', 'value'));
                }

                foreach ([
                    ['Piece', 'pc', 0],
                    ['Kilogram', 'kg', 3],
                    ['Litre', 'L', 3],
                    ['Box', 'box', 0],
                    ['Pack', 'pack', 0],
                    ['Carton', 'ctn', 0],
                    ['Ream', 'ream', 0],
                ] as [$name, $symbol, $places]) {
                    UnitOfMeasurement::create(['name' => $name, 'symbol' => $symbol, 'decimal_places' => $places, 'is_active' => true]);
                }

                foreach ([
                    'Stationery & Office' => ['Paper Products', 'Writing Instruments'],
                    'Packaging' => ['Carton Boxes', 'Tapes & Adhesives'],
                    'Grocery' => ['Rice & Grains', 'Cooking Oil'],
                    'Cleaning Supplies' => ['Floor Care', 'Tissues & Paper'],
                ] as $name => $children) {
                    $category = ProductCategory::create(['name' => $name, 'is_active' => true]);
                    foreach ($children as $child) {
                        ProductSubcategory::create(['product_category_id' => $category->id, 'name' => $child, 'is_active' => true]);
                    }
                }

                foreach (['Rent', 'Utilities', 'Salaries & Wages', 'Transport & Fuel', 'Office Supplies', 'Repairs & Maintenance', 'Marketing', 'Bank Charges', 'Professional Fees', 'Miscellaneous'] as $expenseCategory) {
                    ExpenseCategory::create(['name' => $expenseCategory, 'is_active' => true]);
                }

                \Database\Seeders\ChartOfAccountsSeeder::seedForActiveCompany();
                \Database\Seeders\PostingRulesSeeder::seedForActiveCompany();
                \Database\Seeders\HrFoundationSeeder::seedForActiveCompany();

                return $company;
            });
        } finally {
            if ($originalCompany) {
                $context->set($originalCompany);
            } else {
                $context->clear();
            }
            if ($originalYear) {
                $yearContext->set($originalYear);
            } else {
                $yearContext->clear();
            }
        }

        return $this->ok($company, 'Company created.', 201);
    }

    public function update(Request $request, Company $company)
    {
        abort_unless($request->user()->is_group_admin && $company->group_id === $request->user()->group_id, 403);
        $d = $request->validate([
            'name' => 'required|string|max:120',
            'code' => ['required', 'alpha_dash', 'max:40', Rule::unique('companies')->where('group_id', $request->user()->group_id)->ignore($company)],
            'is_active' => 'required|boolean',
        ]);

        if (! $d['is_active']) {
            $otherActiveExists = Company::where('group_id', $company->group_id)
                ->where('is_active', true)
                ->whereKeyNot($company->id)
                ->exists();
            if (! $otherActiveExists) {
                throw ValidationException::withMessages(['is_active' => 'At least one active company is required in the group.']);
            }
        }

        $company->update($d);

        return $this->ok($company, 'Company updated.');
    }

    private function ok($data, $message = 'Companies retrieved.', $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
