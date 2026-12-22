<?php

use App\Domain\Accounting\Exceptions\{
    ControlAccountViolationException,
    DirectLedgerWriteForbiddenException,
    IdempotencyConflictException,
    ImmutableLedgerException,
    LockedFiscalPeriodException,
    UnbalancedJournalException,
};
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'company' => \App\Http\Middleware\ResolveCompany::class,
            'financial-year' => \App\Http\Middleware\ResolveFinancialYear::class,
        ]);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\ResolveCompany::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\ResolveFinancialYear::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\AuditActivityMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => 'Validation failed.', 'errors' => $e->errors()], 422);
            }
        });
        $exceptions->render(function (UnbalancedJournalException|ControlAccountViolationException|LockedFiscalPeriodException|ImmutableLedgerException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
        });
        $exceptions->render(function (IdempotencyConflictException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
            }
        });
        $exceptions->render(function (DirectLedgerWriteForbiddenException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
            }
        });
    })->create();
