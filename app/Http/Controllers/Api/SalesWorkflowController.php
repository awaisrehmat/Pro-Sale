<?php

namespace App\Http\Controllers\Api;

use App\Domain\Sales\Services\{SalesReturnService, SalesWorkflowService};
use App\Http\Controllers\Controller;
use App\Models\{Customer, Employee, Product, SalesOrder, SalesQuotation, SalesReturn};
use App\Services\Pdf\SalesDocumentPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class SalesWorkflowController extends Controller
{
    public function __construct(
        private readonly SalesWorkflowService $sales,
        private readonly SalesReturnService $returns,
        private readonly SalesDocumentPdfService $pdfs,
    ) {}

    public function dashboard(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->sales->dashboard(),
        ]);
    }

    public function lookups(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone', 'email', 'address']),
                'salespeople' => Employee::whereIn('status', ['ACTIVE', 'PROBATION'])->orderBy('name')->get(['id', 'employee_code', 'name', 'designation']),
                'products' => Product::where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name', 'unit', 'sale_price', 'average_cost', 'current_stock']),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Sales Quotations
    // -------------------------------------------------------------------------

    public function indexQuotations(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->sales->listQuotations($request->only(['customer_id', 'status', 'search'])),
        ]);
    }

    public function storeQuotation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', TenantRule::exists('customers')],
            'salesperson_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'quotation_date' => ['required', 'date'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:quotation_date'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'tax' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'send_now' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $quote = $this->sales->createQuotation($validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Sales quotation {$quote->quotation_number} created.",
            'data' => $quote,
        ], 201);
    }

    public function transitionQuotation(Request $request, SalesQuotation $salesQuotation): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:send,accept,reject,expire'],
        ]);

        $updated = $this->sales->transitionQuotation($salesQuotation, $validated['action']);

        return response()->json([
            'success' => true,
            'message' => "Quotation {$updated->quotation_number} marked {$updated->status}.",
            'data' => $updated,
        ]);
    }

    public function convertToOrder(Request $request, SalesQuotation $salesQuotation): JsonResponse
    {
        $validated = $request->validate([
            'order_date' => ['nullable', 'date'],
            'expected_delivery_date' => ['nullable', 'date'],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'auto_confirm' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $order = $this->sales->convertQuotationToOrder($salesQuotation, $validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Converted {$salesQuotation->quotation_number} into Sales Order {$order->order_number}.",
            'data' => $order,
        ], 201);
    }

    public function convertToInvoice(Request $request, SalesQuotation $salesQuotation): JsonResponse
    {
        $validated = $request->validate([
            'sale_date' => ['nullable', 'date'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,bank_transfer,card,other'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $sale = $this->sales->convertQuotationToInvoice($salesQuotation, $validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Converted {$salesQuotation->quotation_number} into Sales Invoice {$sale->sale_number}.",
            'data' => $sale,
        ], 201);
    }

    public function quotationPdf(SalesQuotation $salesQuotation): Response
    {
        $bytes = $this->pdfs->quotationPdf($salesQuotation);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="quotation-'.$salesQuotation->quotation_number.'.pdf"',
        ]);
    }

    // -------------------------------------------------------------------------
    // Sales Orders
    // -------------------------------------------------------------------------

    public function indexOrders(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->sales->listOrders($request->only(['customer_id', 'status', 'search'])),
        ]);
    }

    public function storeOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', TenantRule::exists('customers')],
            'salesperson_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'order_date' => ['required', 'date'],
            'expected_delivery_date' => ['nullable', 'date'],
            'delivery_address' => ['nullable', 'string', 'max:255'],
            'payment_terms' => ['nullable', 'string', 'max:120'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'tax' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'auto_confirm' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', TenantRule::exists('products')],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $order = $this->sales->createOrder($validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Sales order {$order->order_number} created.",
            'data' => $order,
        ], 201);
    }

    public function confirmOrder(Request $request, SalesOrder $salesOrder): JsonResponse
    {
        $order = $this->sales->confirmOrder($salesOrder, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Sales order {$order->order_number} confirmed.",
            'data' => $order,
        ]);
    }

    public function cancelOrder(SalesOrder $salesOrder): JsonResponse
    {
        $order = $this->sales->cancelOrder($salesOrder);

        return response()->json([
            'success' => true,
            'message' => "Sales order {$order->order_number} cancelled.",
            'data' => $order,
        ]);
    }

    public function invoiceOrder(Request $request, SalesOrder $salesOrder): JsonResponse
    {
        $validated = $request->validate([
            'sale_date' => ['nullable', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'tax' => ['nullable', 'numeric', 'min:0'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,bank_transfer,card,other'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['nullable', 'array'],
            'items.*.sales_order_item_id' => ['required_with:items', 'integer'],
            'items.*.invoice_qty' => ['required_with:items', 'numeric', 'gt:0'],
        ]);

        $sale = $this->sales->invoiceOrder($salesOrder, $validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Sales invoice {$sale->sale_number} generated from {$salesOrder->order_number}.",
            'data' => $sale,
        ], 201);
    }

    public function orderPdf(SalesOrder $salesOrder): Response
    {
        $bytes = $this->pdfs->salesOrderPdf($salesOrder);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="sales-order-'.$salesOrder->order_number.'.pdf"',
        ]);
    }

    public function deliveryChallanPdf(SalesOrder $salesOrder): Response
    {
        $bytes = $this->pdfs->deliveryChallanPdf($salesOrder);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="delivery-challan-'.$salesOrder->order_number.'.pdf"',
        ]);
    }

    // -------------------------------------------------------------------------
    // Sales Returns / Customer Credit Notes
    // -------------------------------------------------------------------------

    public function indexReturns(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->list($request->only(['customer_id', 'refund_mode', 'status', 'search'])),
        ]);
    }

    public function returnableSales(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->returns->returnableSales(),
        ]);
    }

    public function storeReturn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sale_id' => ['required', 'integer', TenantRule::exists('sales')],
            'return_date' => ['required', 'date', FinancialYearRule::date()],
            'refund_mode' => ['required', 'in:AR_CREDIT,CASH_REFUND,BANK_REFUND'],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.returned_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.restock' => ['nullable', 'boolean'],
        ]);

        $return = $this->returns->post($validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Customer credit note {$return->return_number} posted and GL recorded.",
            'data' => $return,
        ], 201);
    }

    public function reverseReturn(Request $request, SalesReturn $salesReturn): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $reversed = $this->returns->reverse($salesReturn, $validated['reason'], $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Sales return {$reversed->return_number} reversed.",
            'data' => $reversed,
        ]);
    }

    public function returnPdf(SalesReturn $salesReturn): Response
    {
        $bytes = $this->pdfs->salesReturnPdf($salesReturn);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="credit-note-'.$salesReturn->return_number.'.pdf"',
        ]);
    }
}
