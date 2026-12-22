<?php

namespace App\Domain\Accounting\Services;

use App\Models\{
    HrFinalSettlement,
    MaterialIssuance,
    PayrollRun,
    PurchaseOrder,
    PurchaseReturn,
    Sale,
    SalesOrder,
    SalesReturn,
    SystemActivityLog,
    Transaction,
};
use App\Tenancy\CompanyContext;

class ActivityAuditService
{
    public function log(
        string $module,
        string $action,
        string $description,
        ?int $userId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $subjectLabel = null,
        ?string $ipAddress = null,
        array $metadata = [],
        ?int $companyId = null,
    ): SystemActivityLog {
        $resolvedCompanyId = $companyId ?? app(CompanyContext::class)->id();
        $resolvedIp = $ipAddress ?? (app()->bound('request') ? request()?->ip() : null);

        $log = SystemActivityLog::withoutGlobalScopes()->create([
            'company_id' => $resolvedCompanyId,
            'user_id' => $userId,
            'module' => strtoupper($module),
            'action' => strtoupper($action),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_label' => $subjectLabel,
            'description' => $description,
            'ip_address' => $resolvedIp,
            'metadata' => empty($metadata) ? null : $metadata,
            'created_at' => now(),
        ]);

        if (app()->bound('request') && request() !== null) {
            request()->attributes->set('audit_logged', true);
        }

        return $log;
    }

    /**
     * Unified enterprise audit feed combining explicit SystemActivityLogs + immutable operational & GL records.
     */
    public function feed(array $filters = [], bool $includeUnscopedAuth = false): array
    {
        $moduleFilter = strtoupper(trim((string) ($filters['module'] ?? '')));
        $outcomeFilter = strtoupper(trim((string) ($filters['outcome'] ?? '')));
        $userId = ! empty($filters['user_id']) ? (int) $filters['user_id'] : null;
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $events = collect();

        // 1. Explicit & Automatic HTTP/Auth System Activity Logs (strictly scoped to active company; group admins may see unscoped AUTH logs for their group)
        $companyId = app(CompanyContext::class)->requireId();
        $sysLogs = SystemActivityLog::withoutGlobalScopes()
            ->with('user:id,name,email')
            ->where(function ($q) use ($companyId, $includeUnscopedAuth) {
                $q->where('company_id', $companyId);
                if ($includeUnscopedAuth) {
                    $q->orWhere(function ($sub) {
                        $sub->whereNull('company_id')->where('module', 'AUTH');
                    });
                }
            })
            ->when($moduleFilter, fn ($q) => $q->where('module', $moduleFilter))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($dateFrom, fn ($q) => $q->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo, fn ($q) => $q->whereDate('created_at', '<=', $dateTo))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        foreach ($sysLogs as $l) {
            $meta = is_array($l->metadata) ? $l->metadata : [];
            $outcome = strtoupper((string) ($meta['outcome'] ?? (str_starts_with((string) $l->action, 'FAILED_') || str_contains((string) $l->action, 'FAILED') ? 'FAILED' : 'SUCCESS')));
            $events->push([
                'id' => 'sys-'.$l->id,
                'timestamp' => $l->created_at?->toDateTimeString() ?? '',
                'module' => $l->module,
                'action' => $l->action,
                'reference' => $l->subject_label ?: '-',
                'description' => $l->description,
                'actor' => $l->user?->name ?? ($meta['email'] ?? 'System'),
                'actor_id' => $l->user_id,
                'ip_address' => $l->ip_address ?: '-',
                'http_method' => $meta['method'] ?? null,
                'path' => $meta['path'] ?? null,
                'status_code' => $meta['status_code'] ?? null,
                'outcome' => $outcome,
                'subject_type' => $l->subject_type,
                'subject_id' => $l->subject_id,
                'metadata' => empty($meta) ? null : $meta,
                'source' => 'SYSTEM_LOG',
            ]);
        }

        // 2. General Ledger Transactions & Reversals (ACCOUNTING)
        if (! $moduleFilter || $moduleFilter === 'ACCOUNTING') {
            $txs = Transaction::with('creator:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->when($dateFrom, fn ($q) => $q->whereDate('posting_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('posting_date', '<=', $dateTo))
                ->orderByDesc('id')
                ->limit(80)
                ->get();

            foreach ($txs as $tx) {
                $events->push([
                    'timestamp' => $tx->created_at?->toDateTimeString() ?? $tx->posting_date->toDateString(),
                    'module' => 'ACCOUNTING',
                    'action' => $tx->reversal_of_transaction_id ? 'GL_REVERSAL' : (string) $tx->event_type,
                    'reference' => $tx->journal_number,
                    'description' => $tx->description ?: "GL posting {$tx->journal_number}",
                    'actor' => $tx->creator?->name ?? 'System',
                    'actor_id' => $tx->created_by,
                    'source' => 'GL_LEDGER',
                ]);
            }
        }

        // 3. Procurement Activity (POs, Purchase Returns, Material Issuances)
        if (! $moduleFilter || $moduleFilter === 'PROCUREMENT') {
            foreach (PurchaseOrder::with('creator:id,name', 'supplier:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->when($dateFrom, fn ($q) => $q->whereDate('order_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('order_date', '<=', $dateTo))
                ->orderByDesc('id')->limit(40)->get() as $po) {
                $events->push([
                    'timestamp' => $po->created_at?->toDateTimeString() ?? $po->order_date->toDateString(),
                    'module' => 'PROCUREMENT',
                    'action' => 'PO_'.$po->status,
                    'reference' => $po->po_number,
                    'description' => "Purchase Order {$po->po_number} for ".($po->supplier?->name ?? 'Supplier'),
                    'actor' => $po->creator?->name ?? 'System',
                    'actor_id' => $po->created_by,
                    'source' => 'PROCUREMENT',
                ]);
            }

            foreach (PurchaseReturn::with('creator:id,name', 'supplier:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->orderByDesc('id')->limit(30)->get() as $prn) {
                $events->push([
                    'timestamp' => $prn->created_at?->toDateTimeString() ?? $prn->return_date->toDateString(),
                    'module' => 'PROCUREMENT',
                    'action' => 'PURCHASE_RETURN_'.$prn->status,
                    'reference' => $prn->return_number,
                    'description' => "Vendor Debit Note {$prn->return_number}: {$prn->reason}",
                    'actor' => $prn->creator?->name ?? 'System',
                    'actor_id' => $prn->created_by,
                    'source' => 'PROCUREMENT',
                ]);
            }

            foreach (MaterialIssuance::with('creator:id,name', 'department:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->orderByDesc('id')->limit(30)->get() as $mis) {
                $events->push([
                    'timestamp' => $mis->created_at?->toDateTimeString() ?? $mis->issuance_date->toDateString(),
                    'module' => 'PROCUREMENT',
                    'action' => 'MATERIAL_ISSUANCE_'.$mis->status,
                    'reference' => $mis->issuance_number,
                    'description' => "Store issuance {$mis->issuance_number} to ".($mis->department?->name ?? 'General').": {$mis->purpose}",
                    'actor' => $mis->creator?->name ?? 'System',
                    'actor_id' => $mis->created_by,
                    'source' => 'STORE',
                ]);
            }
        }

        // 4. Sales Activity (Orders, Invoices, Credit Notes)
        if (! $moduleFilter || $moduleFilter === 'SALES') {
            foreach (Sale::with('customer:id,name', 'creator:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->when($dateFrom, fn ($q) => $q->whereDate('sale_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->whereDate('sale_date', '<=', $dateTo))
                ->orderByDesc('id')->limit(40)->get() as $s) {
                $events->push([
                    'timestamp' => $s->created_at?->toDateTimeString() ?? $s->sale_date->toDateString(),
                    'module' => 'SALES',
                    'action' => 'SALES_INVOICE_'.strtoupper((string) $s->status),
                    'reference' => $s->sale_number,
                    'description' => "Sales Invoice {$s->sale_number} for ".($s->customer?->name ?? 'Customer'),
                    'actor' => $s->creator?->name ?? ('User #'.$s->created_by),
                    'actor_id' => $s->created_by,
                    'source' => 'SALES',
                ]);
            }

            foreach (SalesOrder::with('creator:id,name', 'customer:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->orderByDesc('id')->limit(30)->get() as $so) {
                $events->push([
                    'timestamp' => $so->created_at?->toDateTimeString() ?? $so->order_date->toDateString(),
                    'module' => 'SALES',
                    'action' => 'SALES_ORDER_'.$so->status,
                    'reference' => $so->order_number,
                    'description' => "Sales Order {$so->order_number} for ".($so->customer?->name ?? 'Customer'),
                    'actor' => $so->creator?->name ?? 'System',
                    'actor_id' => $so->created_by,
                    'source' => 'SALES',
                ]);
            }

            foreach (SalesReturn::with('creator:id,name', 'customer:id,name')
                ->when($userId, fn ($q) => $q->where('created_by', $userId))
                ->orderByDesc('id')->limit(30)->get() as $sr) {
                $events->push([
                    'timestamp' => $sr->created_at?->toDateTimeString() ?? $sr->return_date->toDateString(),
                    'module' => 'SALES',
                    'action' => 'SALES_RETURN_'.$sr->status,
                    'reference' => $sr->return_number,
                    'description' => "Customer Credit Note {$sr->return_number}: {$sr->reason}",
                    'actor' => $sr->creator?->name ?? 'System',
                    'actor_id' => $sr->created_by,
                    'source' => 'SALES',
                ]);
            }
        }

        // 5. HRMS & Payroll Activity
        if (! $moduleFilter || in_array($moduleFilter, ['HRMS', 'PAYROLL'], true)) {
            if (! $moduleFilter || $moduleFilter === 'PAYROLL') {
                foreach (PayrollRun::when($userId, fn ($q) => $q->where('created_by', $userId))
                    ->orderByDesc('id')->limit(30)->get() as $pr) {
                    $events->push([
                        'timestamp' => $pr->created_at?->toDateTimeString() ?? now()->toDateTimeString(),
                        'module' => 'PAYROLL',
                        'action' => 'PAYROLL_'.strtoupper((string) ($pr->stage ?: $pr->status)),
                        'reference' => $pr->run_number,
                        'description' => "Payroll Run {$pr->run_number} ({$pr->period_year}-{$pr->period_month}) · {$pr->status}",
                        'actor' => 'User #'.$pr->created_by,
                        'actor_id' => $pr->created_by,
                        'source' => 'PAYROLL',
                    ]);
                }
            }

            if (! $moduleFilter || $moduleFilter === 'HRMS') {
                foreach (HrFinalSettlement::with(['employee:id,name,employee_code', 'initiator:id,name'])
                    ->when($userId, fn ($q) => $q->where('initiated_by', $userId))
                    ->orderByDesc('id')->limit(20)->get() as $fs) {
                    $events->push([
                        'timestamp' => $fs->created_at?->toDateTimeString() ?? now()->toDateTimeString(),
                        'module' => 'HRMS',
                        'action' => 'FINAL_SETTLEMENT_'.$fs->status,
                        'reference' => $fs->settlement_number,
                        'description' => "Final Settlement {$fs->settlement_number} for ".($fs->employee?->name ?? 'Employee'),
                        'actor' => $fs->initiator?->name ?? ($fs->initiated_by ? 'User #'.$fs->initiated_by : 'System'),
                        'actor_id' => $fs->initiated_by,
                        'source' => 'HRMS',
                    ]);
                }
            }
        }

        if ($outcomeFilter !== '') {
            $events = $events->filter(fn ($e) => strtoupper((string) ($e['outcome'] ?? 'SUCCESS')) === $outcomeFilter);
        }

        if ($search !== '') {
            $events = $events->filter(fn ($e) => str_contains(
                strtolower(
                    ($e['reference'] ?? '').' '.($e['action'] ?? '').' '.($e['description'] ?? '').' '.($e['actor'] ?? '').' '.($e['ip_address'] ?? '').' '.($e['path'] ?? '')
                ),
                $search
            ));
        }

        $sorted = $events->map(fn ($e) => array_merge([
            'ip_address' => '-',
            'http_method' => null,
            'path' => null,
            'status_code' => null,
            'outcome' => 'SUCCESS',
            'metadata' => null,
        ], $e))->sortByDesc('timestamp')->values()->take(300)->all();

        $byModule = collect($sorted)->groupBy('module')->map->count()->all();
        $failedCount = collect($sorted)->where('outcome', 'FAILED')->count();

        return [
            'summary' => [
                'total_events' => count($sorted),
                'accounting_events' => $byModule['ACCOUNTING'] ?? 0,
                'procurement_events' => $byModule['PROCUREMENT'] ?? 0,
                'sales_events' => $byModule['SALES'] ?? 0,
                'hrms_events' => ($byModule['HRMS'] ?? 0) + ($byModule['PAYROLL'] ?? 0),
                'payroll_events' => $byModule['PAYROLL'] ?? 0,
                'admin_events' => ($byModule['ADMIN'] ?? 0) + ($byModule['AUTH'] ?? 0),
                'failed_events' => $failedCount,
            ],
            'events' => $sorted,
        ];
    }

    public function toCsv(array $feed): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Timestamp', 'Module', 'Action', 'Outcome', 'Reference', 'Description', 'Actor', 'IP Address', 'HTTP', 'Source']);

        foreach ($feed['events'] ?? [] as $e) {
            fputcsv($out, [
                $this->safeCsv($e['timestamp']),
                $this->safeCsv($e['module']),
                $this->safeCsv($e['action']),
                $this->safeCsv($e['outcome'] ?? 'SUCCESS'),
                $this->safeCsv($e['reference']),
                $this->safeCsv($e['description']),
                $this->safeCsv($e['actor']),
                $this->safeCsv($e['ip_address'] ?? '-'),
                $this->safeCsv(! empty($e['http_method']) ? $e['http_method'].' '.($e['path'] ?? '') : '-'),
                $this->safeCsv($e['source']),
            ]);
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private function safeCsv(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            if (! ($str[0] === '-' && is_numeric($str))) {
                $str = "'".$str;
            }
        }

        return $str;
    }
}
