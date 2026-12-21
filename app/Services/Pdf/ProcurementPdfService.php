<?php

namespace App\Services\Pdf;

use App\Domain\Procurement\Services\ProcurementWorkflowService;
use App\Models\{PurchaseRequisition, Setting};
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
