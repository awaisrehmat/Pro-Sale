<?php

namespace App\Http\Middleware;

use App\Domain\Accounting\Services\ActivityAuditService;
use App\Tenancy\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\{JsonResponse, Request, UploadedFile};
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AuditActivityMiddleware
{
    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'token',
        'api_token',
        'access_token',
        'refresh_token',
        'secret',
        'api_secret',
        'private_key',
        'authorization',
        'biometric_password',
        'portal_password',
        'cnic',
        'iban',
        'bank_account_number',
        'base_salary',
    ];

    public function __construct(
        private readonly ActivityAuditService $audit,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $response = $next($request);

        try {
            if (! $this->shouldAudit($request, $response)) {
                return $response;
            }

            if ($request->attributes->get('audit_logged') === true) {
                return $response;
            }

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $statusCode = $response->getStatusCode();
            $isSuccess = $statusCode >= 200 && $statusCode < 400;
            $method = strtoupper($request->method());
            $path = trim($request->path(), '/');

            $module = $this->resolveModule($path);
            $action = $this->resolveAction($method, $path, $isSuccess);
            [$subjectType, $subjectId, $subjectLabel] = $this->resolveSubject($request, $response);
            $description = $this->resolveDescription($method, $path, $action, $subjectLabel, $response, $statusCode, $isSuccess);

            $user = $request->user();
            $companyId = app(CompanyContext::class)->id();
            if (! $companyId && $user) {
                $companyId = $user->companies()->value('companies.id');
            }

            $metadata = [
                'method' => $method,
                'path' => '/'.$path,
                'status_code' => $statusCode,
                'outcome' => $isSuccess ? 'SUCCESS' : 'FAILED',
                'duration_ms' => $durationMs,
                'user_agent' => Str::limit((string) $request->userAgent(), 180, ''),
            ];

            if ($method !== 'GET') {
                $payload = $this->sanitizePayload($request->all());
                if (! empty($payload)) {
                    $metadata['payload'] = $payload;
                }
            } elseif (! empty($request->query())) {
                $metadata['query'] = $this->sanitizePayload($request->query());
            }

            $this->audit->log(
                module: $module,
                action: $action,
                description: Str::limit($description, 495),
                userId: $user?->id,
                subjectType: $subjectType,
                subjectId: $subjectId,
                subjectLabel: $subjectLabel ? Str::limit((string) $subjectLabel, 118) : null,
                ipAddress: $request->ip(),
                metadata: $metadata,
                companyId: $companyId,
            );
        } catch (\Throwable) {
            // Audit logging must never disrupt business execution.
        }

        return $response;
    }

    private function shouldAudit(Request $request, Response $response): bool
    {
        if (! $request->is('api/*')) {
            return false;
        }

        $method = strtoupper($request->method());
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $path = strtolower($request->path());
            if ($method === 'POST' && str_ends_with($path, '/preview')) {
                return false;
            }

            return true;
        }

        if ($method === 'GET' && $response->getStatusCode() < 400) {
            $path = strtolower($request->path());
            if (
                str_ends_with($path, '/pdf')
                || str_ends_with($path, '/csv')
                || str_ends_with($path, '/bank-advice')
                || str_contains($path, '/export')
            ) {
                return true;
            }
        }

        return false;
    }

    private function resolveModule(string $path): string
    {
        $trimmed = Str::after($path, 'api/');
        $first = strtolower(explode('/', $trimmed)[0] ?? '');

        if (in_array($first, ['login', 'logout'], true)) {
            return 'AUTH';
        }
        if (in_array($first, ['payroll', 'payroll-runs', 'employee-loans', 'employee-loan-repayments'], true)) {
            return 'PAYROLL';
        }
        if (in_array($first, ['hr', 'my-hr', 'employees'], true)) {
            return 'HRMS';
        }
        if (in_array($first, ['procurement', 'purchases', 'purchase-orders', 'receiving-orders', 'vendor-invoices', 'purchase-returns', 'material-issuances', 'suppliers', 'products', 'stock-movements', 'store'], true)) {
            return 'PROCUREMENT';
        }
        if (in_array($first, ['sales', 'sales-workflow', 'customers', 'quotations', 'delivery-challans', 'receipt-vouchers', 'sales-orders', 'sales-returns'], true)) {
            return 'SALES';
        }
        if (in_array($first, ['gl', 'accounting', 'chart-of-accounts', 'journals', 'journal-entries', 'fiscal-periods', 'financial-years', 'bank-reconciliations', 'expenses', 'payment-vouchers', 'vouchers', 'reports'], true)) {
            return 'ACCOUNTING';
        }

        return 'ADMIN';
    }

    private function resolveAction(string $method, string $path, bool $isSuccess): string
    {
        $trimmed = strtolower(Str::after($path, 'api/'));

        if ($method === 'GET') {
            if (str_ends_with($trimmed, '/pdf')) {
                return 'DOWNLOAD_PDF';
            }
            if (str_ends_with($trimmed, '/csv') || str_ends_with($trimmed, '/bank-advice') || str_contains($trimmed, '/export')) {
                return 'EXPORT_CSV';
            }

            return 'EXPORT_DOCUMENT';
        }

        $segments = array_values(array_filter(explode('/', $trimmed), fn ($s) => $s !== '' && ! ctype_digit($s)));
        $verb = match ($method) {
            'POST' => 'CREATE',
            'PUT', 'PATCH' => 'UPDATE',
            'DELETE' => 'DELETE',
            default => $method,
        };

        $last = end($segments) ?: 'RECORD';
        $explicitVerbs = [
            'approve', 'reject', 'cancel', 'reverse', 'void', 'post', 'pay', 'distribute',
            'hold', 'release', 'lock', 'unlock', 'close', 'activate', 'reopen',
            'proceed-hr', 'hr-approve', 'finance-approve', 'revert-stage', 'sync-adjustments',
            'sync-payroll', 'sync', 'import', 'finalize', 'draft', 'repay', 'revise',
            'bulk-increment', 'clear-all', 'disburse', 'settle', 'receive', 'verify',
            'submit', 'acknowledge', 'convert', 'allocate', 'generate', 'mark', 'punch',
            'enroll', 'upload', 'photo', 'reconcile', 'preview',
        ];

        if ($method === 'POST' && in_array($last, $explicitVerbs, true)) {
            $resource = count($segments) >= 2 ? $segments[count($segments) - 2] : $segments[0];
            $base = strtoupper(str_replace('-', '_', $resource.'_'.$last));
        } else {
            $resource = strtoupper(str_replace('-', '_', Str::singular($last)));
            if (count($segments) >= 2 && in_array($segments[0], ['hr', 'payroll', 'gl', 'procurement', 'sales'], true)) {
                $prefix = strtoupper(str_replace('-', '_', $segments[0]));
                $base = "{$verb}_{$prefix}_{$resource}";
            } else {
                $base = "{$verb}_{$resource}";
            }
        }

        $action = preg_replace('/[^A-Z0-9_]/', '_', $base) ?: 'API_ACTION';
        if (! $isSuccess) {
            $action = 'FAILED_'.$action;
        }

        return Str::limit($action, 78, '');
    }

    /**
     * @return array{0: ?string, 1: ?int, 2: ?string}
     */
    private function resolveSubject(Request $request, Response $response): array
    {
        $subjectType = null;
        $subjectId = null;
        $subjectLabel = null;

        // 1. Inspect bound route models first
        $route = $request->route();
        if ($route) {
            foreach ($route->parameters() as $param) {
                if ($param instanceof Model) {
                    $subjectType = class_basename($param);
                    $subjectId = is_numeric($param->getKey()) ? (int) $param->getKey() : null;
                    $subjectLabel = $this->extractLabelFromArray($param->getAttributes()) ?? ($subjectType.' #'.$param->getKey());
                    break;
                }
            }
        }

        // 2. Inspect JSON response `data` for newly created/updated records
        if ($response instanceof JsonResponse) {
            $decoded = $response->getData(true);
            $data = is_array($decoded) ? ($decoded['data'] ?? null) : null;
            if (is_array($data)) {
                if (! $subjectId && isset($data['id']) && is_numeric($data['id'])) {
                    $subjectId = (int) $data['id'];
                }
                $extracted = $this->extractLabelFromArray($data);
                if ($extracted) {
                    $subjectLabel = $extracted;
                }
            }
        }

        if (! $subjectType) {
            $segments = array_values(array_filter(explode('/', Str::after($request->path(), 'api/')), fn ($s) => $s !== '' && ! ctype_digit($s)));
            $subjectType = ! empty($segments) ? Str::studly(Str::singular(end($segments))) : null;
        }

        if (! $subjectLabel && $subjectId) {
            $subjectLabel = ($subjectType ?: 'Record').' #'.$subjectId;
        }

        return [$subjectType, $subjectId, $subjectLabel];
    }

    private function extractLabelFromArray(array $data): ?string
    {
        $preferredKeys = [
            'run_number', 'journal_number', 'po_number', 'grn_number', 'invoice_number',
            'sale_number', 'order_number', 'quotation_number', 'challan_number', 'return_number',
            'issuance_number', 'loan_number', 'repayment_number', 'settlement_number',
            'reconciliation_number', 'bill_number', 'voucher_number', 'transaction_number',
            'employee_code', 'code', 'sku', 'name', 'title', 'email',
        ];

        foreach ($preferredKeys as $key) {
            if (! empty($data[$key]) && is_scalar($data[$key])) {
                return (string) $data[$key];
            }
        }

        return null;
    }

    private function resolveDescription(
        string $method,
        string $path,
        string $action,
        ?string $subjectLabel,
        Response $response,
        int $statusCode,
        bool $isSuccess,
    ): string {
        $msg = null;
        if ($response instanceof JsonResponse) {
            $decoded = $response->getData(true);
            if (is_array($decoded) && ! empty($decoded['message']) && is_string($decoded['message'])) {
                $msg = trim($decoded['message']);
            }
        }

        if ($msg) {
            return $isSuccess ? $msg : "[{$statusCode}] {$msg} ({$method} /{$path})";
        }

        $humanAction = ucfirst(strtolower(str_replace('_', ' ', $action)));
        $target = $subjectLabel ? " — {$subjectLabel}" : " ({$method} /{$path})";

        return $isSuccess ? "{$humanAction}{$target}" : "[{$statusCode}] {$humanAction}{$target}";
    }

    private function sanitizePayload(array $data, int $depth = 0): array
    {
        if ($depth > 3) {
            return ['[NESTED]'];
        }

        $clean = [];
        $count = 0;
        foreach ($data as $key => $value) {
            if ($count >= 25) {
                $clean['_truncated'] = 'Additional fields omitted';
                break;
            }
            $count++;

            $lowerKey = strtolower((string) $key);
            foreach (self::SENSITIVE_KEYS as $sensitive) {
                if (str_contains($lowerKey, $sensitive)) {
                    $clean[$key] = '[REDACTED]';
                    continue 2;
                }
            }

            if ($value instanceof UploadedFile) {
                $clean[$key] = sprintf('[FILE: %s (%d bytes)]', $value->getClientOriginalName(), (int) $value->getSize());
            } elseif (is_array($value)) {
                $clean[$key] = $this->sanitizePayload($value, $depth + 1);
            } elseif (is_string($value)) {
                $clean[$key] = Str::limit($value, 240);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
