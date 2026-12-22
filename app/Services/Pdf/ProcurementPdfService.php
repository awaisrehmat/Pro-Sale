<?php

namespace App\Services\Pdf;

use App\Domain\Procurement\Services\ProcurementWorkflowService;
use App\Models\{
    MaterialIssuance,
    MaterialIssuanceReturn,
    PurchaseOrder,
    PurchaseRequisition,
    PurchaseReturn,
    ReceivingOrder,
    Setting,
    VendorInvoice,
};
use FPDF;

class ProcurementPdfService
{
    public function requisitionPdf(PurchaseRequisition $pr): string
    {
        $pr->loadMissing(['department', 'requester', 'items.product', 'creator', 'hodApprover', 'approver']);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Purchase Requisition - '.$pr->requisition_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            'PURCHASE REQUISITION SLIP',
            'PR #: '.$pr->requisition_number,
            'Date: '.($pr->requisition_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Requisition Type', $pr->requisition_type, 'Priority / Status', $pr->priority.' / '.$pr->status],
            ['Department', $pr->department?->name ?? 'General', 'Required By', $pr->required_by_date?->format('d M Y') ?? 'As Soon As Possible'],
            ['Requested By', $pr->requester ? "{$pr->requester->name} ({$pr->requester->employee_code})" : ($pr->creator?->name ?? 'Staff'), 'Est. Total Budget', $currency.' '.number_format($pr->estimated_total_minor / 100, 2)],
        ];

        $pdf->SetDrawColor(224, 228, 236);
        $pdf->SetLineWidth(0.25);
        foreach ($metaRows as [$l1, $v1, $l2, $v2]) {
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l1), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(55, 7, ' '.$this->text($this->shorten($v1, 31)), 1, 0, 'L', true);
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l2), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(51, 7, ' '.$this->text($this->shorten($v2, 29)), 1, 1, 'L', true);
        }

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(72, 7, ' Item Description & Specs', 1, 0, 'L', true);
        $pdf->Cell(16, 7, ' Unit', 1, 0, 'C', true);
        $pdf->Cell(20, 7, ' Qty', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Est. Rate', 1, 0, 'R', true);
        $pdf->Cell(30, 7, ' Est. Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($pr->items as $idx => $item) {
            $desc = $item->item_description.($item->specs ? ' ('.$item->specs.')' : '');
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(72, 6.5, ' '.$this->text($this->shorten($desc, 42)), 1, 0, 'L');
            $pdf->Cell(16, 6.5, $this->text($item->unit_label), 1, 0, 'C');
            $pdf->Cell(20, 6.5, number_format($item->requested_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, number_format($item->estimated_unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(30, 6.5, $currency.' '.number_format($item->estimated_line_total_minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(144, 8, '  ESTIMATED REQUISITION TOTAL', 1, 0, 'L', true);
        $pdf->Cell(30, 8, $currency.' '.number_format($pr->estimated_total_minor / 100, 2).' ', 1, 1, 'R', true);

        if ($pr->justification) {
            $pdf->Ln(5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Business Justification:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($pr->justification), 0, 'L');
        }

        $sigY = max(218, $pdf->GetY() + 26);
        $pdf->SetDrawColor(152, 162, 179);
        $pdf->Line(18, $sigY, 68, $sigY);
        $pdf->Line(83, $sigY, 133, $sigY);
        $pdf->Line(145, $sigY, 192, $sigY);
        $pdf->SetXY(18, $sigY + 2);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(50, 4.5, 'Requested By', 0, 0, 'L');
        $pdf->SetX(83);
        $pdf->Cell(50, 4.5, 'Department Head (HOD)', 0, 0, 'C');
        $pdf->SetX(145);
        $pdf->Cell(47, 4.5, 'Procurement Approval', 0, 1, 'R');

        return $pdf->Output('S');
    }

    public function comparativeStatementPdf(PurchaseRequisition $pr): string
    {
        $matrix = app(ProcurementWorkflowService::class)->comparativeStatement($pr);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));
        $quotes = $matrix['quotations']->take(4)->values();

        $pdf = $this->makePdf($company, 'Comparative Statement - '.$pr->requisition_number, 'L');
        $this->renderHeader(
            $pdf,
            $company,
            'COMPARATIVE QUOTATION STATEMENT (L1 EVALUATION)',
            'PR #: '.$pr->requisition_number,
            'Generated: '.now()->format('d M Y'),
            true
        );

        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->Cell(0, 6, $this->text("Department: ".($pr->department?->name ?? 'General')."  |  Type: {$pr->requisition_type}  |  Competing Quotes Evaluated: ".$quotes->count()), 0, 1);
        $pdf->Ln(2);

        $vendorCount = max(1, $quotes->count());
        $itemW = 86;
        $qtyW = 20;
        $vendorColW = (int) floor((261 - $itemW - $qtyW) / $vendorCount);

        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetDrawColor(210, 216, 226);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell($itemW, 8, ' Requested Item', 1, 0, 'L', true);
        $pdf->Cell($qtyW, 8, ' Qty', 1, 0, 'R', true);
        foreach ($quotes as $q) {
            $tag = $q->status === 'AWARDED' ? ' [AWARDED]' : ($q->is_lowest_bid ? ' [L1]' : '');
            $pdf->Cell($vendorColW, 8, ' '.$this->text($this->shorten(($q->supplier?->name ?? 'Vendor').$tag, 24)), 1, 0, 'C', true);
        }
        $pdf->Ln();

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($matrix['matrix_rows'] as $row) {
            $pdf->Cell($itemW, 7, ' '.$this->text($this->shorten($row['item_description'], 48)), 1, 0, 'L');
            $pdf->Cell($qtyW, 7, number_format($row['requested_qty'], 2).' ', 1, 0, 'R');
            foreach ($quotes as $q) {
                $cell = $row['quotes'][$q->id] ?? null;
                if ($cell) {
                    if (! empty($cell['is_lowest_line'])) {
                        $pdf->SetFillColor(240, 253, 244);
                        $pdf->SetFont('Arial', 'B', 8.5);
                    } else {
                        $pdf->SetFillColor(255, 255, 255);
                        $pdf->SetFont('Arial', '', 8.5);
                    }
                    $txt = number_format($cell['unit_price_minor'] / 100, 2).' / '.number_format($cell['line_total_minor'] / 100, 2);
                    $pdf->Cell($vendorColW, 7, $txt.' ', 1, 0, 'R', true);
                } else {
                    $pdf->SetFillColor(255, 255, 255);
                    $pdf->Cell($vendorColW, 7, 'N/Q', 1, 0, 'C', true);
                }
            }
            $pdf->Ln();
        }

        // Totals Row
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell($itemW + $qtyW, 8, '  GRAND TOTAL ('.$currency.')', 1, 0, 'L', true);
        foreach ($quotes as $q) {
            $pdf->Cell($vendorColW, 8, $currency.' '.number_format($q->total_minor / 100, 2).' ', 1, 0, 'R', true);
        }
        $pdf->Ln();

        // Terms Row
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell($itemW + $qtyW, 7, '  Lead Time & Payment Terms', 1, 0, 'L', true);
        foreach ($quotes as $q) {
            $terms = "{$q->delivery_days}d | ".($q->payment_terms ?: 'Standard');
            $pdf->Cell($vendorColW, 7, ' '.$this->text($this->shorten($terms, 24)), 1, 0, 'C', true);
        }
        $pdf->Ln(16);

        $sigY = min(182, max($pdf->GetY() + 10, 160));
        $pdf->SetDrawColor(152, 162, 179);
        $pdf->Line(18, $sigY, 85, $sigY);
        $pdf->Line(115, $sigY, 182, $sigY);
        $pdf->Line(212, $sigY, 279, $sigY);
        $pdf->SetXY(18, $sigY + 2);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(67, 5, 'Prepared By (Procurement)', 0, 0, 'L');
        $pdf->SetX(115);
        $pdf->Cell(67, 5, 'Reviewed By (Finance)', 0, 0, 'C');
        $pdf->SetX(212);
        $pdf->Cell(67, 5, 'Approved By (Director / GM)', 0, 1, 'R');

        return $pdf->Output('S');
    }

    public function purchaseOrderPdf(PurchaseOrder $po): string
    {
        $po->loadMissing(['supplier', 'requisition:id,requisition_number', 'quotation:id,quotation_number', 'items.product:id,sku,name,unit']);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Purchase Order - '.$po->po_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            'OFFICIAL PURCHASE ORDER',
            'PO #: '.$po->po_number,
            'Date: '.($po->order_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Vendor / Supplier', $po->supplier?->name ?? 'N/A', 'PO Status', $po->status],
            ['Vendor Contact', trim(($po->supplier?->phone ?: '').' '.($po->supplier?->email ? '· '.$po->supplier->email : '')) ?: 'N/A', 'Expected Delivery', $po->expected_date?->format('d M Y') ?? 'Per Agreement'],
            ['Source Requisition', $po->requisition?->requisition_number ?? 'Direct PO', 'Source Quotation', $po->quotation?->quotation_number ?? 'Direct / Standard'],
        ];

        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(24, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(60, 7, ' Product Description', 1, 0, 'L', true);
        $pdf->Cell(22, 7, ' Ord. Qty', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Unit Price', 1, 0, 'R', true);
        $pdf->Cell(32, 7, ' Line Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($po->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(24, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 12)), 1, 0, 'L');
            $pdf->Cell(60, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 34)), 1, 0, 'L');
            $pdf->Cell(22, 6.5, number_format((float) $item->ordered_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, number_format($item->unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(32, 6.5, $currency.' '.number_format($item->line_total_minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(142, 8, '  TOTAL PURCHASE ORDER VALUE', 1, 0, 'L', true);
        $pdf->Cell(32, 8, $currency.' '.number_format($po->total_minor / 100, 2).' ', 1, 1, 'R', true);

        if ($po->notes) {
            $pdf->Ln(5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Delivery Instructions & Terms:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($po->notes), 0, 'L');
        }

        $this->renderSignatures($pdf, 'Prepared By (Procurement)', 'Verified By (Finance)', 'Authorized Signatory');

        return $pdf->Output('S');
    }

    public function receivingOrderPdf(ReceivingOrder $grn): string
    {
        $grn->loadMissing(['purchaseOrder:id,po_number', 'supplier', 'glTransaction:id,journal_number', 'items.product:id,sku,name,unit']);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Goods Receipt - '.$grn->grn_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            'GOODS RECEIVING NOTE (GRN)',
            'GRN #: '.$grn->grn_number,
            'Received: '.($grn->received_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Vendor / Supplier', $grn->supplier?->name ?? 'N/A', 'GRN Status', $grn->status],
            ['Linked PO #', $grn->purchaseOrder?->po_number ?? 'N/A', 'GL Accrual Journal', $grn->glTransaction?->journal_number ?? 'Pending'],
            ['Inventory Valuation', $currency.' '.number_format($grn->total_cost_minor / 100, 2), 'Accounting Impact', 'DR Inventory / CR GRNI'],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(24, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(54, 7, ' Product Received', 1, 0, 'L', true);
        $pdf->Cell(20, 7, ' Rec. Qty', 1, 0, 'R', true);
        $pdf->Cell(20, 7, ' Inv. Qty', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' PO Cost', 1, 0, 'R', true);
        $pdf->Cell(24, 7, ' Line Cost', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($grn->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(24, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 12)), 1, 0, 'L');
            $pdf->Cell(54, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 30)), 1, 0, 'L');
            $pdf->Cell(20, 6.5, number_format((float) $item->received_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(20, 6.5, number_format((float) $item->invoiced_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->po_unit_cost_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(24, 6.5, number_format($item->line_cost_minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(140, 8, '  TOTAL GOODS RECEIVED VALUE (GRNI CLEARING)', 1, 0, 'L', true);
        $pdf->Cell(34, 8, $currency.' '.number_format($grn->total_cost_minor / 100, 2).' ', 1, 1, 'R', true);

        if ($grn->notes) {
            $pdf->Ln(5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Inspection & Delivery Notes:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($grn->notes), 0, 'L');
        }

        $this->renderSignatures($pdf, 'Warehouse Storekeeper', 'Quality Control Inspector', 'Procurement Manager');

        return $pdf->Output('S');
    }

    public function vendorInvoicePdf(VendorInvoice $invoice): string
    {
        $invoice->loadMissing([
            'supplier',
            'receivingOrder.purchaseOrder:id,po_number',
            'glTransaction:id,journal_number',
            'items.product:id,sku,name',
        ]);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Vendor Invoice Verification - '.$invoice->document_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            '3-WAY MATCH VENDOR INVOICE VERIFICATION',
            'Doc #: '.$invoice->document_number,
            'Invoice Date: '.($invoice->invoice_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Vendor / Supplier', $invoice->supplier?->name ?? 'N/A', 'Supplier Bill #', $invoice->supplier_invoice_number],
            ['Linked GRN / PO', ($invoice->receivingOrder?->grn_number ?? '-').' / '.($invoice->receivingOrder?->purchaseOrder?->po_number ?? '-'), 'Due Date / Status', ($invoice->due_date?->format('d M Y') ?? 'On Receipt').' / '.$invoice->status],
            ['GL AP Journal #', $invoice->glTransaction?->journal_number ?? 'N/A', 'Balance Due', $currency.' '.number_format($invoice->due_minor / 100, 2)],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(54, 7, ' Product', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Qty', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' PO Cost', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' Bill Rate', 1, 0, 'R', true);
        $pdf->Cell(24, 7, ' Variance', 1, 0, 'R', true);
        $pdf->Cell(24, 7, ' Line Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($invoice->items as $idx => $item) {
            $varPrefix = $item->variance_minor > 0 ? '+' : '';
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(54, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 31)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, number_format((float) $item->invoiced_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->po_unit_cost_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->invoice_unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(24, 6.5, $varPrefix.number_format($item->variance_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(24, 6.5, number_format($item->line_total_minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->Ln(4);
        $summaryRows = [
            ['GRNI Clearing Matched (DR GRNI)', $currency.' '.number_format($invoice->grni_matched_minor / 100, 2)],
            ['Purchase Price Variance (PPV)', ($invoice->variance_minor > 0 ? '+' : '').$currency.' '.number_format($invoice->variance_minor / 100, 2)],
            ['Input Sales Tax / VAT', $currency.' '.number_format($invoice->tax_minor / 100, 2)],
            ['Grand Total Credited to AP Control', $currency.' '.number_format($invoice->grand_total_minor / 100, 2)],
            ['Total Paid to Date', $currency.' '.number_format($invoice->paid_minor / 100, 2)],
            ['Net Payable Balance Due', $currency.' '.number_format($invoice->due_minor / 100, 2)],
        ];
        foreach ($summaryRows as $idx => [$lbl, $val]) {
            $isBold = $idx === 3 || $idx === 5;
            $pdf->SetX(92);
            $pdf->SetFillColor($isBold ? 238 : 248, $isBold ? 242 : 250, $isBold ? 255 : 252);
            $pdf->SetFont('Arial', $isBold ? 'B' : '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(62, 6.8, '  '.$this->text($lbl), 1, 0, 'L', true);
            $pdf->Cell(38, 6.8, $this->text($val).' ', 1, 1, 'R', true);
        }

        $this->renderSignatures($pdf, 'Accounts Payable Officer', 'Internal Audit / 3-Way Verify', 'Finance Controller');

        return $pdf->Output('S');
    }

    private function renderMetaGrid(FPDF $pdf, array $metaRows): void
    {
        $pdf->SetDrawColor(224, 228, 236);
        $pdf->SetLineWidth(0.25);
        foreach ($metaRows as [$l1, $v1, $l2, $v2]) {
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l1), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(55, 7, ' '.$this->text($this->shorten($v1, 31)), 1, 0, 'L', true);
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l2), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(51, 7, ' '.$this->text($this->shorten($v2, 29)), 1, 1, 'L', true);
        }
    }

    private function renderSignatures(FPDF $pdf, string $left, string $center, string $right): void
    {
        $sigY = max(218, $pdf->GetY() + 24);
        $pdf->SetDrawColor(152, 162, 179);
        $pdf->Line(18, $sigY, 68, $sigY);
        $pdf->Line(83, $sigY, 133, $sigY);
        $pdf->Line(145, $sigY, 192, $sigY);
        $pdf->SetXY(18, $sigY + 2);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(50, 4.5, $this->text($left), 0, 0, 'L');
        $pdf->SetX(83);
        $pdf->Cell(50, 4.5, $this->text($center), 0, 0, 'C');
        $pdf->SetX(145);
        $pdf->Cell(47, 4.5, $this->text($right), 0, 1, 'R');
    }

    public function purchaseReturnPdf(PurchaseReturn $return): string
    {
        $return->loadMissing([
            'supplier',
            'receivingOrder:id,grn_number',
            'vendorInvoice:id,document_number,supplier_invoice_number',
            'glTransaction:id,journal_number',
            'items.product:id,sku,name,unit',
        ]);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Vendor Debit Note - '.$return->return_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            'VENDOR DEBIT NOTE / PURCHASE RETURN',
            'Return #: '.$return->return_number,
            'Date: '.($return->return_date?->format('d M Y') ?? 'N/A')
        );

        $sourceLabel = $return->return_type === 'INVOICE_RETURN'
            ? ($return->vendorInvoice?->document_number ?? 'Vendor Invoice')
            : ($return->receivingOrder?->grn_number ?? 'GRN');
        $accountingLabel = $return->return_type === 'INVOICE_RETURN'
            ? 'DR AP Control / CR Inventory'
            : 'DR GRNI Clearing / CR Inventory';

        $metaRows = [
            ['Vendor / Supplier', $return->supplier?->name ?? 'N/A', 'Return Status', $return->status],
            ['Return Type', $return->return_type === 'INVOICE_RETURN' ? 'Vendor Invoice Debit Note' : 'GRN Clearing Return', 'Source Document', $sourceLabel],
            ['GL Voucher #', $return->glTransaction?->journal_number ?? 'Pending', 'GL Posting', $accountingLabel],
            ['Return Reason', $return->reason, 'Debit Note Total', $currency.' '.number_format($return->total_return_minor / 100, 2)],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(254, 242, 242);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(153, 27, 27);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(22, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(54, 7, ' Returned Product', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Qty', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' Inv. Cost', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' Ven. Rate', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Debit Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($return->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(22, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 11)), 1, 0, 'L');
            $pdf->Cell(54, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 30)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, number_format((float) $item->returned_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->inventory_unit_cost_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->vendor_unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, $currency.' '.number_format($item->vendor_line_minor / 100, 2).' ', 1, 1, 'R');
        }

        if ($return->total_variance_minor !== 0) {
            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(148, 6.5, '  Inventory Value Reversed', 1, 0, 'L', true);
            $pdf->Cell(26, 6.5, $currency.' '.number_format($return->total_inventory_minor / 100, 2).' ', 1, 1, 'R', true);
            $pdf->Cell(148, 6.5, '  Purchase Price Variance (PPV) Adjustment', 1, 0, 'L', true);
            $pdf->Cell(26, 6.5, ($return->total_variance_minor >= 0 ? '+' : '').number_format($return->total_variance_minor / 100, 2).' ', 1, 1, 'R', true);
        }

        $pdf->SetFillColor(153, 27, 27);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(148, 8, '  TOTAL VENDOR DEBIT NOTE', 1, 0, 'L', true);
        $pdf->Cell(26, 8, $currency.' '.number_format($return->total_return_minor / 100, 2).' ', 1, 1, 'R', true);

        if ($return->notes) {
            $pdf->Ln(5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Inspection & Return Remarks:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($return->notes), 0, 'L');
        }

        $this->renderSignatures($pdf, 'Store Keeper / QA', 'Procurement Manager', 'Vendor Acknowledgement');

        return $pdf->Output('S');
    }

    public function materialIssuancePdf(MaterialIssuance $issuance): string
    {
        $issuance->loadMissing([
            'department:id,code,name',
            'employee:id,employee_code,name',
            'requisition:id,requisition_number',
            'glTransaction:id,journal_number',
            'items.product:id,sku,name,unit',
        ]);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Material Issuance - '.$issuance->issuance_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            'STORE MATERIAL ISSUANCE GATE PASS',
            'Issuance #: '.$issuance->issuance_number,
            'Date: '.($issuance->issuance_date?->format('d M Y') ?? 'N/A')
        );

        $recipient = $issuance->employee
            ? "{$issuance->employee->name} ({$issuance->employee->employee_code})"
            : 'Department Store Receiver';

        $metaRows = [
            ['Department', $issuance->department?->name ?? 'General Operations', 'Status', $issuance->status],
            ['Issued To', $recipient, 'Linked PR / Ref', $issuance->requisition?->requisition_number ?? ($issuance->reference_no ?: 'Direct Issue')],
            ['GL Voucher #', $issuance->glTransaction?->journal_number ?? 'N/A', 'Accounting Impact', 'DR Operating Exp / CR Inventory'],
            ['Purpose', $issuance->purpose, 'Net Issued Value', $currency.' '.number_format(($issuance->total_cost_minor - $issuance->returned_cost_minor) / 100, 2)],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(22, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(58, 7, ' Material / Item', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Issued', 1, 0, 'R', true);
        $pdf->Cell(18, 7, ' Ret.', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' Avg Cost', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Line Value', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($issuance->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(22, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 11)), 1, 0, 'L');
            $pdf->Cell(58, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 32)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, number_format((float) $item->issued_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(18, 6.5, number_format((float) $item->returned_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->unit_cost_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, $currency.' '.number_format($item->line_cost_minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(148, 8, '  TOTAL MATERIAL ISSUANCE COST', 1, 0, 'L', true);
        $pdf->Cell(26, 8, $currency.' '.number_format($issuance->total_cost_minor / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Store Keeper', 'Received By (Department)', 'Gate Security / Admin');

        return $pdf->Output('S');
    }

    public function materialIssuanceReturnPdf(MaterialIssuanceReturn $return): string
    {
        $return->loadMissing([
            'issuance.department:id,code,name',
            'issuance.employee:id,employee_code,name',
            'glTransaction:id,journal_number',
            'items.product:id,sku,name,unit',
        ]);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Material Return Slip - '.$return->return_number, 'P');
        $this->renderHeader(
            $pdf,
            $company,
            'STORE MATERIAL RETURN SLIP',
            'Return #: '.$return->return_number,
            'Date: '.($return->return_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Linked Issuance #', $return->issuance?->issuance_number ?? 'N/A', 'Status', $return->status],
            ['Department', $return->issuance?->department?->name ?? 'General', 'Returned By', $return->issuance?->employee?->name ?? 'Department Staff'],
            ['GL Voucher #', $return->glTransaction?->journal_number ?? 'N/A', 'Accounting Impact', 'DR Inventory / CR Operating Exp'],
            ['Return Reason', $return->reason, 'Restocked Value', $currency.' '.number_format($return->total_cost_minor / 100, 2)],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(236, 253, 245);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(6, 95, 70);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(24, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(68, 7, ' Returned Material', 1, 0, 'L', true);
        $pdf->Cell(22, 7, ' Qty Ret.', 1, 0, 'R', true);
        $pdf->Cell(24, 7, ' Unit Cost', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Value', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($return->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(24, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 12)), 1, 0, 'L');
            $pdf->Cell(68, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 36)), 1, 0, 'L');
            $pdf->Cell(22, 6.5, number_format((float) $item->returned_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(24, 6.5, number_format($item->unit_cost_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, $currency.' '.number_format($item->line_cost_minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(6, 95, 70);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(148, 8, '  TOTAL RESTOCKED VALUE', 1, 0, 'L', true);
        $pdf->Cell(26, 8, $currency.' '.number_format($return->total_cost_minor / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Returned By (Department)', 'Inspected & Restocked By', 'Store Manager');

        return $pdf->Output('S');
    }

    private function makePdf(array $company, string $title, string $orientation = 'P'): FPDF
    {
        $pdf = new class($orientation) extends FPDF {
            public string $companyFooter = '';

            public function Footer(): void
            {
                $this->SetY(-14);
                $this->SetDrawColor(220, 224, 230);
                $this->Line(18, $this->GetY(), $this->GetPageWidth() - 18, $this->GetY());
                $this->SetY(-11);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(130, 138, 152);
                $this->Cell(0, 5, $this->companyFooter.'  |  Official Procurement Governance Document', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([$company['company_address'] ?? null, $company['company_phone'] ?? null, $company['company_email'] ?? null]);
        $pdf->companyFooter = $this->text($this->shorten(implode('  |  ', $footerParts), 120) ?: ($company['company_name'] ?? 'Enterprise ERP'));
        $pdf->SetMargins(18, 15, 18);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();
        $pdf->SetTitle($this->text($title));

        return $pdf;
    }

    private function renderHeader(FPDF $pdf, array $company, string $docTitle, string $right1, string $right2, bool $landscape = false): void
    {
        $rightX = $landscape ? 215 : 132;
        $lineEnd = $landscape ? 279 : 192;

        $pdf->SetFillColor(79, 70, 229);
        $pdf->Rect(18, 14, 15, 15, 'F');
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetXY(18, 19);
        $mark = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($company['company_name'] ?? 'ER')), 0, 2)) ?: 'ER';
        $pdf->Cell(15, 5, $this->text($mark), 0, 0, 'C');

        $pdf->SetXY(37, 14);
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(120, 6.5, $this->text($this->shorten((string) ($company['company_name'] ?? 'Enterprise ERP'), 40)), 0, 1);
        $pdf->SetX(37);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(79, 70, 229);
        $pdf->Cell(120, 5, $this->text($docTitle), 0, 1);

        $pdf->SetXY($rightX, 14.5);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->Cell(64, 5, $this->text($right1), 0, 1, 'R');
        $pdf->SetX($rightX);
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(64, 5, $this->text($right2), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, 33, $lineEnd, 33);
        $pdf->SetY(38);
    }

    private function text(string $value): string
    {
        return iconv('UTF-8', 'windows-1252//TRANSLIT', $value) ?: $value;
    }

    private function shorten(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length - 1).'...' : $value;
    }
}
