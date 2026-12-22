<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ActivityAuditService;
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
    public function __construct(
        private readonly ActivityAuditService $audit,
    ) {}

    public function login(Request $r)
    {
        $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $this->audit->log(
                module: 'AUTH',
                action: 'LOGIN_FAILED',
                description: "Failed sign-in attempt for {$data['email']} (invalid credentials).",
                userId: $user?->id,
                subjectType: 'User',
                subjectId: $user?->id,
                subjectLabel: $data['email'],
                ipAddress: $r->ip(),
                metadata: [
                    'method' => 'POST',
                    'path' => '/api/login',
                    'status_code' => 422,
                    'outcome' => 'FAILED',
                    'email' => $data['email'],
                ],
                companyId: $user?->companies()->value('companies.id'),
            );

            throw ValidationException::withMessages(['email' => 'The credentials are incorrect.']);
        }

        if (! $user->is_active) {
            $this->audit->log(
                module: 'AUTH',
                action: 'LOGIN_BLOCKED_INACTIVE',
                description: "Blocked sign-in attempt for inactive user {$user->email}.",
                userId: $user->id,
                subjectType: 'User',
                subjectId: $user->id,
                subjectLabel: $user->email,
                ipAddress: $r->ip(),
                metadata: [
                    'method' => 'POST',
                    'path' => '/api/login',
                    'status_code' => 422,
                    'outcome' => 'FAILED',
                ],
                companyId: $user->companies()->value('companies.id'),
            );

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

        $this->audit->log(
            module: 'AUTH',
            action: 'LOGIN_SUCCESS',
            description: "User {$user->name} ({$user->email}) signed in to {$companies->first()->name}.",
            userId: $user->id,
            subjectType: 'User',
            subjectId: $user->id,
            subjectLabel: $user->email,
            ipAddress: $r->ip(),
            metadata: [
                'method' => 'POST',
                'path' => '/api/login',
                'status_code' => 200,
                'outcome' => 'SUCCESS',
                'company' => $companies->first()->code,
                'user_agent' => (string) $r->userAgent(),
            ],
            companyId: $companies->first()->id,
        );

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
        $user = $r->user();
        $companyId = app(CompanyContext::class)->id() ?: $user?->companies()->value('companies.id');

        if ($user) {
            $this->audit->log(
                module: 'AUTH',
                action: 'LOGOUT',
                description: "User {$user->name} ({$user->email}) signed out.",
                userId: $user->id,
                subjectType: 'User',
                subjectId: $user->id,
                subjectLabel: $user->email,
                ipAddress: $r->ip(),
                metadata: [
                    'method' => 'POST',
                    'path' => '/api/logout',
                    'status_code' => 200,
                    'outcome' => 'SUCCESS',
                ],
                companyId: $companyId,
            );
        }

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
