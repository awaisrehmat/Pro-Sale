<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ChartOfAccountsService;
use App\Domain\Procurement\Services\{PurchaseOrderService, ReceivingOrderService, VendorInvoiceService};
use App\Http\Controllers\Controller;
use App\Models\{PurchaseOrder, ReceivingOrder, VendorInvoice};
use App\Services\Pdf\ProcurementPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{Request, Response};

class ProcurementController extends Controller
{
    public function purchaseOrders(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 25)));
        $q = PurchaseOrder::currentFinancialYear()
            ->with([
                'supplier:id,name,phone',
                'requisition:id,requisition_number',
                'quotation:id,quotation_number',
                'items.product:id,name,sku,unit',
            ])
            ->latest('order_date')
            ->latest('id');

        if ($request->filled('supplier_id')) {
            $q->where('supplier_id', $request->integer('supplier_id'));
        }
        if ($request->filled('status')) {
            $q->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($sub) use ($term) {
                $sub->where('po_number', 'like', $term)
                    ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $term));
            });
        }

        return $this->ok($q->paginate($perPage));
    }

    public function createPurchaseOrder(Request $request, PurchaseOrderService $service)
    {
        $data = $request->validate([
            'order_date' => ['required', 'date', FinancialYearRule::date()],
            'expected_date' => ['nullable', 'date'],
            'supplier_id' => ['required', TenantRule::exists('suppliers')->where('is_active', true)],
            'purchase_requisition_id' => ['nullable', 'integer', TenantRule::exists('purchase_requisitions')],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'distinct', TenantRule::exists('products')->where('is_active', true)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'gte:0'],
        ]);

        return $this->ok($service->create($data, $request->user()->id), 'Purchase order created (commitment memo).', 201);
    }

    public function approvePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder, PurchaseOrderService $service)
    {
        return $this->ok($service->approve($purchaseOrder, $request->user()->id), 'Purchase order approved.');
    }

    public function purchaseOrderPdf(PurchaseOrder $purchaseOrder, ProcurementPdfService $pdfService): Response
    {
        $pdf = $pdfService->purchaseOrderPdf($purchaseOrder);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="po-'.$purchaseOrder->po_number.'.pdf"',
        ]);
    }

    public function receivingOrders(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 25)));
        $q = ReceivingOrder::currentFinancialYear()
            ->with([
                'purchaseOrder:id,po_number,order_date',
                'supplier:id,name',
                'glTransaction:id,journal_number',
                'items.product:id,name,sku,unit',
            ])
            ->latest('received_date')
            ->latest('id');

        if ($request->filled('supplier_id')) {
            $q->where('supplier_id', $request->integer('supplier_id'));
        }
        if ($request->filled('status')) {
            $q->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($sub) use ($term) {
                $sub->where('grn_number', 'like', $term)
                    ->orWhereHas('purchaseOrder', fn ($p) => $p->where('po_number', 'like', $term))
                    ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $term));
            });
        }

        return $this->ok($q->paginate($perPage));
    }

    public function postReceivingOrder(Request $request, ReceivingOrderService $service, ChartOfAccountsService $coa)
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'purchase_order_id' => ['required', TenantRule::exists('purchase_orders')],
            'received_date' => ['required', 'date', FinancialYearRule::date()],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'distinct', TenantRule::exists('purchase_order_items')],
            'items.*.received_qty' => ['required', 'numeric', 'gt:0'],
        ]);

        return $this->ok($service->post($data, $request->user()->id), 'Goods receipt posted to inventory and GL.', 201);
    }

    public function reverseReceivingOrder(Request $request, ReceivingOrder $receivingOrder, ReceivingOrderService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->ok($service->reverse($receivingOrder, $data['reason'], $request->user()->id), 'Receiving order reversed.');
    }

    public function receivingOrderPdf(ReceivingOrder $receivingOrder, ProcurementPdfService $pdfService): Response
    {
        $pdf = $pdfService->receivingOrderPdf($receivingOrder);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="grn-'.$receivingOrder->grn_number.'.pdf"',
        ]);
    }

    public function vendorInvoices(Request $request)
    {
        $perPage = max(1, min(100, $request->integer('per_page', 25)));
        $q = VendorInvoice::currentFinancialYear()
            ->with([
                'receivingOrder:id,grn_number,purchase_order_id',
                'receivingOrder.purchaseOrder:id,po_number',
                'supplier:id,name',
                'glTransaction:id,journal_number',
                'items.product:id,name,sku',
            ])
            ->latest('invoice_date')
            ->latest('id');

        if ($request->filled('supplier_id')) {
            $q->where('supplier_id', $request->integer('supplier_id'));
        }
        if ($request->filled('status')) {
            $q->where('status', $request->string('status')->toString());
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $q->where(function ($sub) use ($term) {
                $sub->where('document_number', 'like', $term)
                    ->orWhere('supplier_invoice_number', 'like', $term)
                    ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $term));
            });
        }

        return $this->ok($q->paginate($perPage));
    }

    public function verifyVendorInvoice(Request $request, VendorInvoiceService $service, ChartOfAccountsService $coa)
    {
        $coa->ensureSeededForActiveCompany();
        $data = $request->validate([
            'receiving_order_id' => ['required', TenantRule::exists('receiving_orders')],
            'supplier_invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['required', 'date', FinancialYearRule::date()],
            'due_date' => ['nullable', 'date'],
            'tax' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.receiving_order_item_id' => ['required', 'distinct', TenantRule::exists('receiving_order_items')],
            'items.*.invoiced_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.invoice_unit_price' => ['required', 'numeric', 'gte:0'],
        ]);

        return $this->ok($service->verifyAndPost($data, $request->user()->id), 'Vendor invoice verified and posted to GL.', 201);
    }

    public function payVendorInvoice(Request $request, VendorInvoice $vendorInvoice, VendorInvoiceService $service)
    {
        $data = $request->validate([
            'payment_date' => ['required', 'date', FinancialYearRule::date()],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:cash,bank_transfer,card,other'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:191'],
        ]);

        return $this->ok($service->recordPayment($vendorInvoice, $data, $request->user()->id), 'Vendor invoice payment posted.', 201);
    }

    public function reverseVendorInvoice(Request $request, VendorInvoice $vendorInvoice, VendorInvoiceService $service)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->ok($service->reverse($vendorInvoice, $data['reason'], $request->user()->id), 'Vendor invoice reversed.');
    }

    public function vendorInvoicePdf(VendorInvoice $vendorInvoice, ProcurementPdfService $pdfService): Response
    {
        $pdf = $pdfService->vendorInvoicePdf($vendorInvoice);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="vendor-invoice-'.$vendorInvoice->document_number.'.pdf"',
        ]);
    }

    private function ok($data, string $message = 'Procurement records retrieved.', int $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
