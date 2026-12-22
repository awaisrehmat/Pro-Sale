<?php

namespace App\Services\Pdf;

use App\Models\{SalesOrder, SalesQuotation, SalesReturn, Setting};
use FPDF;

class SalesDocumentPdfService
{
    public function quotationPdf(SalesQuotation $quote): string
    {
        $quote->loadMissing(['customer', 'salesperson', 'items.product:id,sku,name,unit']);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Sales Quotation - '.$quote->quotation_number);
        $this->renderHeader(
            $pdf,
            $company,
            'OFFICIAL SALES QUOTATION',
            'Quote #: '.$quote->quotation_number,
            'Date: '.($quote->quotation_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Customer', $quote->customer?->name ?? 'N/A', 'Status', $quote->status],
            ['Customer Phone', $quote->customer?->phone ?? '-', 'Valid Until', $quote->valid_until?->format('d M Y') ?? '30 Days'],
            ['Sales Rep', $quote->salesperson?->name ?? 'Sales Desk', 'Payment Terms', $quote->payment_terms ?: 'Standard'],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(22, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(58, 7, ' Item Description', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Qty', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' Rate', 1, 0, 'R', true);
        $pdf->Cell(18, 7, ' Disc.', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Line Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($quote->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(22, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 11)), 1, 0, 'L');
            $pdf->Cell(58, 6.5, ' '.$this->text($this->shorten((string) ($item->description ?: $item->product?->name), 32)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, number_format((float) $item->quantity, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(18, 6.5, number_format($item->discount_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, $currency.' '.number_format($item->line_total_minor / 100, 2).' ', 1, 1, 'R');
        }

        $this->renderTotalsBlock($pdf, $currency, $quote->subtotal_minor, $quote->discount_minor, $quote->tax_minor, $quote->grand_total_minor, 'QUOTED GRAND TOTAL');

        if ($quote->notes) {
            $pdf->Ln(5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Terms & Notes:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($quote->notes), 0, 'L');
        }

        $this->renderSignatures($pdf, 'Prepared By (Sales)', 'Sales Manager', 'Customer Acceptance');

        return $pdf->Output('S');
    }

    public function salesOrderPdf(SalesOrder $order): string
    {
        $order->loadMissing(['customer', 'quotation:id,quotation_number', 'salesperson', 'items.product:id,sku,name,unit']);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Sales Order - '.$order->order_number);
        $this->renderHeader(
            $pdf,
            $company,
            'SALES ORDER CONFIRMATION',
            'Order #: '.$order->order_number,
            'Date: '.($order->order_date?->format('d M Y') ?? 'N/A')
        );

        $metaRows = [
            ['Customer', $order->customer?->name ?? 'N/A', 'Order Status', $order->status],
            ['Origin Quote #', $order->quotation?->quotation_number ?? 'Direct Order', 'Expected Delivery', $order->expected_delivery_date?->format('d M Y') ?? 'As Scheduled'],
            ['Sales Rep', $order->salesperson?->name ?? 'Sales Desk', 'Payment Terms', $order->payment_terms ?: 'Standard'],
            ['Delivery Address', $order->delivery_address ?: ($order->customer?->address ?? '-'), 'Order Value', $currency.' '.number_format($order->grand_total_minor / 100, 2)],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(22, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(56, 7, ' Product', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Ord.', 1, 0, 'R', true);
        $pdf->Cell(18, 7, ' Inv.', 1, 0, 'R', true);
        $pdf->Cell(24, 7, ' Unit Rate', 1, 0, 'R', true);
        $pdf->Cell(26, 7, ' Line Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($order->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(22, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 11)), 1, 0, 'L');
            $pdf->Cell(56, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product #'.$item->product_id), 31)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, number_format((float) $item->ordered_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(18, 6.5, number_format((float) $item->invoiced_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(24, 6.5, number_format($item->unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(26, 6.5, $currency.' '.number_format($item->line_total_minor / 100, 2).' ', 1, 1, 'R');
        }

        $this->renderTotalsBlock($pdf, $currency, $order->subtotal_minor, $order->discount_minor, $order->tax_minor, $order->grand_total_minor, 'TOTAL CONFIRMED ORDER');

        $this->renderSignatures($pdf, 'Order Desk', 'Dispatch / Store Lead', 'Customer Sign-Off');

        return $pdf->Output('S');
    }

    public function deliveryChallanPdf(SalesOrder $order): string
    {
        $order->loadMissing(['customer', 'items.product:id,sku,name,unit']);
        $company = Setting::company();

        $pdf = $this->makePdf($company, 'Delivery Challan - '.$order->order_number);
        $this->renderHeader(
            $pdf,
            $company,
            'DELIVERY CHALLAN / DISPATCH NOTE',
            'Ref Order #: '.$order->order_number,
            'Dispatch Date: '.now()->format('d M Y')
        );

        $metaRows = [
            ['Consignee / Customer', $order->customer?->name ?? 'N/A', 'Contact Phone', $order->customer?->phone ?? '-'],
            ['Delivery Address', $order->delivery_address ?: ($order->customer?->address ?? 'Warehouse Pickup'), 'Order Date', $order->order_date?->format('d M Y') ?? '-'],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(236, 253, 245);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(6, 95, 70);
        $pdf->Cell(12, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(28, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(74, 7, ' Item Description (Non-Priced Gate Pass)', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Unit', 1, 0, 'C', true);
        $pdf->Cell(21, 7, ' Ordered', 1, 0, 'R', true);
        $pdf->Cell(21, 7, ' Dispatched', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        $totOrd = 0;
        $totDisp = 0;
        foreach ($order->items as $idx => $item) {
            $totOrd += (float) $item->ordered_qty;
            $totDisp += (float) $item->invoiced_qty;
            $pdf->Cell(12, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(28, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 14)), 1, 0, 'L');
            $pdf->Cell(74, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product'), 40)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, $this->text((string) ($item->product?->unit ?? 'pcs')), 1, 0, 'C');
            $pdf->Cell(21, 6.5, number_format((float) $item->ordered_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(21, 6.5, number_format((float) ($item->invoiced_qty > 0 ? $item->invoiced_qty : $item->ordered_qty), 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(6, 95, 70);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(132, 7.5, '  TOTAL PACKAGES / UNITS', 1, 0, 'L', true);
        $pdf->Cell(21, 7.5, number_format($totOrd, 2).' ', 1, 0, 'R', true);
        $pdf->Cell(21, 7.5, number_format($totDisp > 0 ? $totDisp : $totOrd, 2).' ', 1, 1, 'R', true);

        $pdf->Ln(6);
        $pdf->SetFont('Arial', 'I', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->MultiCell(174, 5, 'Goods received in good order and condition. Please sign and stamp upon delivery.', 0, 'L');

        $this->renderSignatures($pdf, 'Store Dispatch Officer', 'Carrier / Driver', 'Received By (Customer Stamp)');

        return $pdf->Output('S');
    }

    public function salesReturnPdf(SalesReturn $return): string
    {
        $return->loadMissing([
            'sale:id,sale_number,sale_date',
            'customer',
            'glTransaction:id,journal_number',
            'items.product:id,sku,name,unit',
        ]);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Customer Credit Note - '.$return->return_number);
        $this->renderHeader(
            $pdf,
            $company,
            'CUSTOMER CREDIT NOTE / SALES RETURN',
            'Credit Note #: '.$return->return_number,
            'Date: '.($return->return_date?->format('d M Y') ?? 'N/A')
        );

        $modeLabel = match ($return->refund_mode) {
            'CASH_REFUND' => 'Direct Cash Refund',
            'BANK_REFUND' => 'Bank Transfer Refund',
            default => 'Customer AR Credit Note',
        };

        $metaRows = [
            ['Customer', $return->customer?->name ?? 'N/A', 'Status', $return->status],
            ['Original Invoice #', $return->sale?->sale_number ?? '-', 'Settlement Mode', $modeLabel],
            ['GL Voucher #', $return->glTransaction?->journal_number ?? 'Pending', 'Return Reason', $return->reason],
        ];
        $this->renderMetaGrid($pdf, $metaRows);

        $pdf->Ln(6);
        $pdf->SetFillColor(254, 242, 242);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(153, 27, 27);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(22, 7, ' SKU', 1, 0, 'L', true);
        $pdf->Cell(58, 7, ' Returned Product', 1, 0, 'L', true);
        $pdf->Cell(18, 7, ' Qty', 1, 0, 'R', true);
        $pdf->Cell(22, 7, ' Unit Price', 1, 0, 'R', true);
        $pdf->Cell(18, 7, ' Restock', 1, 0, 'C', true);
        $pdf->Cell(26, 7, ' Credit Total', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($return->items as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(22, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->sku ?? '-'), 11)), 1, 0, 'L');
            $pdf->Cell(58, 6.5, ' '.$this->text($this->shorten((string) ($item->product?->name ?? 'Product'), 32)), 1, 0, 'L');
            $pdf->Cell(18, 6.5, number_format((float) $item->returned_qty, 2).' ', 1, 0, 'R');
            $pdf->Cell(22, 6.5, number_format($item->unit_price_minor / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(18, 6.5, $item->restock ? 'Yes' : 'Damaged', 1, 0, 'C');
            $pdf->Cell(26, 6.5, $currency.' '.number_format($item->line_total_minor / 100, 2).' ', 1, 1, 'R');
        }

        $this->renderTotalsBlock($pdf, $currency, $return->subtotal_minor, $return->discount_minor, $return->tax_minor, $return->total_credit_minor, 'TOTAL CUSTOMER CREDIT NOTE');

        if ($return->notes) {
            $pdf->Ln(5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Inspection & Credit Remarks:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($return->notes), 0, 'L');
        }

        $this->renderSignatures($pdf, 'Store Inspection', 'Finance / Accounts', 'Customer Acknowledgement');

        return $pdf->Output('S');
    }

    private function renderTotalsBlock(FPDF $pdf, string $currency, int $subtotal, int $discount, int $tax, int $grandTotal, string $finalLabel): void
    {
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetTextColor(30, 36, 51);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->Cell(148, 6.5, '  Subtotal', 1, 0, 'L', true);
        $pdf->Cell(26, 6.5, $currency.' '.number_format($subtotal / 100, 2).' ', 1, 1, 'R', true);

        if ($discount > 0) {
            $pdf->Cell(148, 6.5, '  Header Discount', 1, 0, 'L', true);
            $pdf->Cell(26, 6.5, '- '.$currency.' '.number_format($discount / 100, 2).' ', 1, 1, 'R', true);
        }
        if ($tax > 0) {
            $pdf->Cell(148, 6.5, '  Sales Tax / GST', 1, 0, 'L', true);
            $pdf->Cell(26, 6.5, $currency.' '.number_format($tax / 100, 2).' ', 1, 1, 'R', true);
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(148, 8, '  '.$finalLabel, 1, 0, 'L', true);
        $pdf->Cell(26, 8, $currency.' '.number_format($grandTotal / 100, 2).' ', 1, 1, 'R', true);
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
            $pdf->Cell(55, 7, ' '.$this->text($this->shorten((string) $v1, 31)), 1, 0, 'L', true);
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l2), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(51, 7, ' '.$this->text($this->shorten((string) $v2, 29)), 1, 1, 'L', true);
        }
    }

    private function renderSignatures(FPDF $pdf, string $left, string $center, string $right): void
    {
        $pdf->Ln(16);
        $y = $pdf->GetY();
        $pdf->SetDrawColor(148, 163, 184);
        $pdf->Line(18, $y, 68, $y);
        $pdf->Line(83, $y, 133, $y);
        $pdf->Line(145, $y, 192, $y);
        $pdf->Ln(2);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(50, 4.5, $this->text($left), 0, 0, 'L');
        $pdf->SetX(83);
        $pdf->Cell(50, 4.5, $this->text($center), 0, 0, 'C');
        $pdf->SetX(145);
        $pdf->Cell(47, 4.5, $this->text($right), 0, 1, 'R');
    }

    private function makePdf(array $company, string $title): FPDF
    {
        $pdf = new class('P') extends FPDF {
            public string $companyFooter = '';

            public function Footer(): void
            {
                $this->SetY(-14);
                $this->SetDrawColor(220, 224, 230);
                $this->Line(18, $this->GetY(), $this->GetPageWidth() - 18, $this->GetY());
                $this->SetY(-11);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(130, 138, 152);
                $this->Cell(0, 5, $this->companyFooter.'  |  Official Commercial Sales Document', 0, 0, 'C');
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

    private function renderHeader(FPDF $pdf, array $company, string $docTitle, string $right1, string $right2): void
    {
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

        $pdf->SetXY(132, 14.5);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->Cell(60, 5, $this->text($right1), 0, 1, 'R');
        $pdf->SetX(132);
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(60, 5, $this->text($right2), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, 33, 192, 33);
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
