<?php

namespace App\Http\Controllers\Api;

use App\Domain\Procurement\Services\{MaterialIssuanceService, PurchaseReturnService};
use App\Http\Controllers\Controller;
use App\Models\{MaterialIssuance, MaterialIssuanceReturn, PurchaseReturn};
use App\Services\Pdf\ProcurementPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class ProcurementStoreController extends Controller
{
    public function __construct(
        private readonly PurchaseReturnService $returns,
        private readonly MaterialIssuanceService $issuances,
        private readonly ProcurementPdfService $pdfs,
    ) {}

    // -------------------------------------------------------------------------
    // Purchase Returns / Vendor Debit Notes
    // -------------------------------------------------------------------------

    public function indexReturns(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->list($request->only(['return_type', 'supplier_id', 'status', 'search'])),
        ]);
    }

    public function returnableSources(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->returnableSources(),
        ]);
    }

    public function storeReturn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'return_type' => ['required', 'in:GRN_RETURN,INVOICE_RETURN'],
            'receiving_order_id' => ['required_if:return_type,GRN_RETURN', 'nullable', 'integer', TenantRule::exists('receiving_orders')],
            'vendor_invoice_id' => ['required_if:return_type,INVOICE_RETURN', 'nullable', 'integer', TenantRule::exists('vendor_invoices')],
            'return_date' => ['required', 'date', FinancialYearRule::date()],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.receiving_order_item_id' => ['required_if:return_type,GRN_RETURN', 'nullable', 'integer'],
            'items.*.vendor_invoice_item_id' => ['required_if:return_type,INVOICE_RETURN', 'nullable', 'integer'],
            'items.*.returned_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.condition_notes' => ['nullable', 'string', 'max:255'],
        ]);

        $return = $this->returns->post($validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Purchase return {$return->return_number} posted and GL Debit Note recorded.",
            'data' => $return,
        ], 201);
    }

    public function reverseReturn(Request $request, PurchaseReturn $purchaseReturn): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $reversed = $this->returns->reverse($purchaseReturn, $validated['reason'], $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Purchase return {$reversed->return_number} reversed.",
            'data' => $reversed,
        ]);
    }

    public function returnPdf(PurchaseReturn $purchaseReturn): Response
    {
        $bytes = $this->pdfs->purchaseReturnPdf($purchaseReturn);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="debit-note-'.$purchaseReturn->return_number.'.pdf"',
        ]);
    }

    // -------------------------------------------------------------------------
    // Store Material Issuances & Issuance Returns
    // -------------------------------------------------------------------------

    public function indexIssuances(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->issuances->list($request->only(['department_id', 'status', 'search'])),
        ]);
    }

    public function indexIssuanceReturns(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->issuances->listReturns($request->only(['search'])),
        ]);
    }

    public function storeIssuance(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'issuance_date' => ['required', 'date', FinancialYearRule::date()],
            'purchase_requisition_id' => ['nullable', 'integer', TenantRule::exists('purchase_requisitions')],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'purpose' => ['required', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')],
            'items.*.issued_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        $issuance = $this->issuances->issue($validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Material issuance {$issuance->issuance_number} posted.",
            'data' => $issuance,
        ], 201);
    }

    public function recordIssuanceReturn(Request $request, MaterialIssuance $materialIssuance): JsonResponse
    {
        $validated = $request->validate([
            'return_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.material_issuance_item_id' => ['required', 'integer'],
            'items.*.returned_qty' => ['required', 'numeric', 'gt:0'],
        ]);

        $return = $this->issuances->recordReturn($materialIssuance, $validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Material return {$return->return_number} restocked and GL updated.",
            'data' => $return,
        ], 201);
    }

    public function reverseIssuance(Request $request, MaterialIssuance $materialIssuance): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $reversed = $this->issuances->reverseIssuance($materialIssuance, $validated['reason'], $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Material issuance {$reversed->issuance_number} reversed.",
            'data' => $reversed,
        ]);
    }

    public function issuancePdf(MaterialIssuance $materialIssuance): Response
    {
        $bytes = $this->pdfs->materialIssuancePdf($materialIssuance);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="gate-pass-'.$materialIssuance->issuance_number.'.pdf"',
        ]);
    }

    public function issuanceReturnPdf(MaterialIssuanceReturn $materialIssuanceReturn): Response
    {
        $bytes = $this->pdfs->materialIssuanceReturnPdf($materialIssuanceReturn);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="material-return-'.$materialIssuanceReturn->return_number.'.pdf"',
        ]);
    }
}
