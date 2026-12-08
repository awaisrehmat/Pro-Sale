<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FinancialYearService;
use App\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'The credentials are incorrect.']);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => 'This user account is inactive.']);
        }

        $companies = $user->companies()
            ->where('companies.is_active', true)
            ->orderByRaw("CASE WHEN companies.code = 'MAIN' THEN 0 ELSE 1 END")
            ->orderBy('companies.name')
            ->get(['companies.id', 'companies.name', 'companies.code']);

        if ($companies->isEmpty()) {
            throw ValidationException::withMessages(['email' => 'This user is not assigned to an active company.']);
        }

        app(CompanyContext::class)->set($companies->first());
        $financialYear = app(FinancialYearService::class)->ensureCurrent($companies->first());
        $permissions = $user->getAllPermissions()
            ->pluck('name')
            ->when(! $user->is_group_admin, fn ($items) => $items->reject(fn ($name) => in_array($name, ['companies.manage', 'reports.consolidated'])))
            ->values();
        $user->load('roles');

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'data' => [
                'user' => $user,
                'permissions' => $permissions,
                'companies' => $companies,
                'current_company' => $companies->first(),
                'current_financial_year' => $financialYear,
                'token' => $user->createToken('inventory-app')->plainTextToken,
            ],
        ]);
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
            if ($r->hasSession()) {
                $r->session()->invalidate();
                $r->session()->regenerateToken();
            }
        }

        return response()->json(['success' => true, 'message' => 'Logged out successfully.', 'data' => null]);
    }
}
