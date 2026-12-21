<?php

namespace App\Http\Controllers\Api;

use App\Domain\Procurement\Services\ProcurementWorkflowService;
use App\Http\Controllers\Controller;
use App\Models\{
    Employee,
    HrDepartment,
    Product,
    PurchaseRequisition,
    Supplier,
    VendorQuotation,
};
use App\Services\Pdf\ProcurementPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class ProcurementWorkflowController extends Controller
{
    public function __construct(
        protected ProcurementWorkflowService $service,
        protected ProcurementPdfService $pdfService,
    ) {}

    public function dashboard(): JsonResponse
    {
        return $this->ok($this->service->dashboard());
    }

    public function lookups(): JsonResponse
    {
        return $this->ok([
            'departments' => HrDepartment::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'employees' => Employee::whereIn('status', ['ACTIVE', 'PROBATION'])
                ->orderBy('name')
                ->get(['id', 'employee_code', 'name', 'department_id', 'designation']),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone', 'email']),
            'products' => Product::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'sku', 'name', 'unit', 'purchase_price', 'average_cost', 'current_stock', 'minimum_stock_level']),
            'approved_requisitions' => PurchaseRequisition::with(['department:id,name', 'items.product:id,sku,name,unit'])
                ->where('status', 'APPROVED')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    // =========================================================================
    // Purchase & Demand Requisitions
    // =========================================================================
    public function requisitions(Request $request): JsonResponse
    {
        $q = PurchaseRequisition::with($this->service->requisitionRelations())
            ->withCount(['items', 'quotations'])
            ->orderByDesc('requisition_date')
            ->orderByDesc('id');

        if ($request->filled('department_id')) {
            $q->where('department_id', $request->integer('department_id'));
        }
        if ($request->filled('requisition_type')) {
            $q->where('requisition_type', $request->string('requisition_type')->toString());
        }
        if ($request->filled('priority')) {
            $q->where('priority', $request->string('priority')->toString());
        }
        if ($request->filled('status')) {
            $q->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($sub) use ($term) {
                $sub->where('requisition_number', 'like', $term)
                    ->orWhere('justification', 'like', $term)
                    ->orWhereHas('department', fn ($d) => $d->where('name', 'like', $term));
            });
        }

        $stats = PurchaseRequisition::selectRaw("
            COUNT(*) as total_count,
            COALESCE(SUM(CASE WHEN status IN ('DRAFT', 'SUBMITTED', 'HOD_APPROVED') THEN 1 ELSE 0 END), 0) as pending_count,
            COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END), 0) as approved_count,
            COALESCE(SUM(CASE WHEN status = 'CONVERTED' THEN 1 ELSE 0 END), 0) as converted_count,
            COALESCE(SUM(CASE WHEN status NOT IN ('REJECTED', 'MERGED') THEN estimated_total_minor ELSE 0 END), 0) as total_estimated_minor
        ")->first();

        return $this->ok([
            'summary' => [
                'total_count' => (int) ($stats->total_count ?? 0),
                'pending_count' => (int) ($stats->pending_count ?? 0),
                'approved_count' => (int) ($stats->approved_count ?? 0),
                'converted_count' => (int) ($stats->converted_count ?? 0),
                'total_estimated_minor' => (int) ($stats->total_estimated_minor ?? 0),
            ],
            'data' => $q->limit(250)->get(),
        ]);
    }

    public function storeRequisition(Request $request): JsonResponse
    {
        $data = $this->validateRequisition($request);
        $pr = $this->service->saveRequisition($data, $request->user()?->id);

        return $this->ok($pr, "Purchase Requisition {$pr->requisition_number} created.", 201);
    }

    public function updateRequisition(Request $request, PurchaseRequisition $requisition): JsonResponse
    {
        $data = $this->validateRequisition($request);
        $pr = $this->service->saveRequisition($data, $request->user()?->id, $requisition);

        return $this->ok($pr, "Purchase Requisition {$pr->requisition_number} updated.");
    }

    public function transitionRequisition(Request $request, PurchaseRequisition $requisition): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:submit,hod_approve,approve,reject'],
            'reason' => ['nullable', 'string', 'max:400'],
        ]);

        $pr = $this->service->transitionRequisition($requisition, $data['action'], $data['reason'] ?? null, (int) $request->user()->id);

        return $this->ok($pr, "Requisition {$pr->requisition_number} status updated to {$pr->status}.");
    }

    public function mergeRequisitions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'requisition_ids' => ['required', 'array', 'min:2'],
            'requisition_ids.*' => ['integer', TenantRule::exists('purchase_requisitions')],
            'justification' => ['nullable', 'string', 'max:1000'],
        ]);

        $merged = $this->service->mergeRequisitions($data['requisition_ids'], (int) $request->user()->id, $data['justification'] ?? null);

        return $this->ok($merged, "Requisitions merged into {$merged->requisition_number}.", 201);
    }

    public function requisitionPdf(PurchaseRequisition $requisition): Response
    {
        $pdf = $this->pdfService->requisitionPdf($requisition);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="requisition-'.$requisition->requisition_number.'.pdf"',
        ]);
    }

    // =========================================================================
    // Vendor Quotations & Comparative Statement (L1 Evaluation)
    // =========================================================================
    public function quotations(Request $request): JsonResponse
    {
        $q = VendorQuotation::with($this->service->quotationRelations())
            ->orderByDesc('quotation_date')
            ->orderByDesc('id');

        if ($request->filled('purchase_requisition_id')) {
            $q->where('purchase_requisition_id', $request->integer('purchase_requisition_id'));
        }
        if ($request->filled('supplier_id')) {
            $q->where('supplier_id', $request->integer('supplier_id'));
        }
        if ($request->filled('status')) {
            $q->where('status', $request->string('status')->toString());
        }

        $stats = VendorQuotation::selectRaw("
            COUNT(*) as total_count,
            COALESCE(SUM(CASE WHEN status IN ('RECEIVED', 'SHORTLISTED') THEN 1 ELSE 0 END), 0) as open_count,
            COALESCE(SUM(CASE WHEN status = 'AWARDED' THEN 1 ELSE 0 END), 0) as awarded_count,
            COALESCE(SUM(CASE WHEN status = 'AWARDED' THEN total_minor ELSE 0 END), 0) as awarded_value_minor
        ")->first();

        return $this->ok([
            'summary' => [
                'total_count' => (int) ($stats->total_count ?? 0),
                'open_count' => (int) ($stats->open_count ?? 0),
                'awarded_count' => (int) ($stats->awarded_count ?? 0),
                'awarded_value_minor' => (int) ($stats->awarded_value_minor ?? 0),
            ],
            'data' => $q->limit(250)->get(),
        ]);
    }

    public function storeQuotation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purchase_requisition_id' => ['required', 'integer', TenantRule::exists('purchase_requisitions')],
            'supplier_id' => ['required', 'integer', TenantRule::exists('suppliers')->where('is_active', true)],
            'supplier_quote_ref' => ['nullable', 'string', 'max:80'],
            'quotation_date' => ['required', 'date', FinancialYearRule::date()],
            'valid_until' => ['nullable', 'date'],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'tax' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_requisition_item_id' => ['nullable', 'integer', TenantRule::exists('purchase_requisition_items')],
            'items.*.product_id' => ['nullable', 'integer', TenantRule::exists('products')],
            'items.*.item_description' => ['required', 'string', 'max:220'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'gte:0'],
            'items.*.remarks' => ['nullable', 'string', 'max:250'],
        ]);

        $quote = $this->service->storeQuotation($data, (int) $request->user()->id);

        return $this->ok($quote, "Vendor quotation {$quote->quotation_number} recorded.", 201);
    }

    public function comparative(PurchaseRequisition $requisition): JsonResponse
    {
        return $this->ok($this->service->comparativeStatement($requisition));
    }

    public function comparativePdf(PurchaseRequisition $requisition): Response
    {
        $pdf = $this->pdfService->comparativeStatementPdf($requisition);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="comparative-statement-'.$requisition->requisition_number.'.pdf"',
        ]);
    }

    public function awardQuotation(Request $request, VendorQuotation $quotation): JsonResponse
    {
        $data = $request->validate([
            'create_po' => ['sometimes', 'boolean'],
            'auto_approve_po' => ['sometimes', 'boolean'],
            'order_date' => ['nullable', 'date', FinancialYearRule::date()],
            'expected_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $awarded = $this->service->awardQuotation($quotation, $data, (int) $request->user()->id);
        $poText = $awarded->awardedPurchaseOrder ? " and converted to {$awarded->awardedPurchaseOrder->po_number}" : '';

        return $this->ok($awarded, "Quotation {$awarded->quotation_number} awarded{$poText}.");
    }

    protected function validateRequisition(Request $request): array
    {
        return $request->validate([
            'requisition_type' => ['required', 'in:GOODS,ASSETS,SERVICES'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'requested_by_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'requisition_date' => ['required', 'date', FinancialYearRule::date()],
            'required_by_date' => ['nullable', 'date'],
            'priority' => ['nullable', 'in:NORMAL,URGENT,CRITICAL'],
            'justification' => ['nullable', 'string', 'max:1500'],
            'submit_now' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', TenantRule::exists('products')],
            'items.*.item_description' => ['nullable', 'string', 'max:220'],
            'items.*.unit_label' => ['nullable', 'string', 'max:30'],
            'items.*.requested_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.estimated_unit_price' => ['nullable', 'numeric', 'gte:0'],
            'items.*.specs' => ['nullable', 'string', 'max:300'],
        ]);
    }

    protected function ok(mixed $data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
