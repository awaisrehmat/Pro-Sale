<?php

namespace App\Services\Pdf;

use App\Models\{FixedAsset, Setting};
use FPDF;

class FixedAssetPdfService
{
    public function registerPdf(): string
    {
        $assets = FixedAsset::with(['department:id,name', 'custodian:id,name'])
            ->orderBy('asset_code')
            ->get();
        $company = Setting::company();
        $companyName = (string) ($company['company_name'] ?? 'Enterprise Organization');

        $pdf = new FPDF('L', 'mm', 'A4');
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 14);
        $pdf->AddPage();
        $pdf->SetTitle('Fixed Asset Register');

        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(180, 7, $this->clean($companyName), 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(93, 7, 'Generated: '.now()->format('d M Y H:i'), 0, 1, 'R');

        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(0, 6, 'FIXED ASSET REGISTER & NET BOOK VALUE SCHEDULE (IAS 16)', 0, 1);
        $pdf->Ln(3);

        // Header Row
        $cols = [
            ['Code', 26, 'L'],
            ['Asset Name', 54, 'L'],
            ['Category', 30, 'L'],
            ['Dept / Custodian', 40, 'L'],
            ['Method', 22, 'L'],
            ['Acq. Date', 22, 'L'],
            ['Cost (PKR)', 26, 'R'],
            ['Accum. Dep.', 25, 'R'],
            ['Net Book Val.', 28, 'R'],
        ];

        $pdf->SetFillColor(242, 244, 249);
        $pdf->SetDrawColor(215, 220, 230);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetTextColor(52, 64, 84);
        foreach ($cols as [$label, $w, $align]) {
            $pdf->Cell($w, 7, $label, 1, 0, $align, true);
        }
        $pdf->Ln();

        $totCost = 0;
        $totAccum = 0;
        $totNbv = 0;

        $pdf->SetFont('Arial', '', 7.8);
        $pdf->SetTextColor(16, 24, 40);
        foreach ($assets as $a) {
            if ($a->status !== 'DISPOSED') {
                $totCost += $a->acquisition_cost_minor;
                $totAccum += $a->accumulated_depreciation_minor;
                $totNbv += $a->net_book_value_minor;
            }
            $deptCust = trim(($a->department?->name ?? 'General').($a->custodian ? ' / '.$a->custodian->name : ''));
            $vals = [
                [$a->asset_code, 26, 'L'],
                [substr($a->name, 0, 32), 54, 'L'],
                [str_replace('_', ' ', $a->category), 30, 'L'],
                [substr($deptCust, 0, 24), 40, 'L'],
                [$a->depreciation_method === 'DECLINING_BALANCE' ? 'WDV '.$a->annual_rate_percent.'%' : 'SLM '.$a->annual_rate_percent.'%', 22, 'L'],
                [$a->acquisition_date?->format('Y-m-d') ?? '-', 22, 'L'],
                [number_format($a->acquisition_cost_minor / 100, 2), 26, 'R'],
                [number_format($a->accumulated_depreciation_minor / 100, 2), 25, 'R'],
                [$a->status === 'DISPOSED' ? 'DISPOSED' : number_format($a->net_book_value_minor / 100, 2), 28, 'R'],
            ];
            foreach ($vals as [$val, $w, $align]) {
                $pdf->Cell($w, 6.2, $this->clean($val), 1, 0, $align);
            }
            $pdf->Ln();
        }

        // Totals Row
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetFillColor(244, 245, 250);
        $pdf->Cell(194, 7.5, 'ACTIVE ASSET REGISTER TOTALS', 1, 0, 'R', true);
        $pdf->Cell(26, 7.5, number_format($totCost / 100, 2), 1, 0, 'R', true);
        $pdf->Cell(25, 7.5, number_format($totAccum / 100, 2), 1, 0, 'R', true);
        $pdf->Cell(28, 7.5, number_format($totNbv / 100, 2), 1, 1, 'R', true);

        return $pdf->Output('S');
    }

    private function clean(?string $text): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', (string) ($text ?? ''));

        return $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', '', (string) $text);
    }
}
