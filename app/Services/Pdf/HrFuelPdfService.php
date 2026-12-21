<?php

namespace App\Services\Pdf;

use App\Models\{HrFuelBill, Setting};
use FPDF;

class HrFuelPdfService
{
    public function fuelBillVoucherPdf(HrFuelBill $bill): string
    {
        $bill->loadMissing(['employee.department', 'employee.designationRef', 'allowance', 'payrollSession', 'approver', 'payer']);
        $emp = $bill->employee;
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = new class extends FPDF {
            public string $companyFooter = '';

            public function Footer(): void
            {
                $this->SetY(-15);
                $this->SetDrawColor(220, 224, 230);
                $this->Line(18, $this->GetY(), 192, $this->GetY());
                $this->SetY(-12);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(130, 138, 152);
                $this->Cell(0, 5, $this->companyFooter.'  |  Official Fuel Claim & Reimbursement Voucher', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([$company['company_address'] ?? null, $company['company_phone'] ?? null, $company['company_email'] ?? null]);
        $pdf->companyFooter = $this->text($this->shorten(implode('  |  ', $footerParts), 110) ?: ($company['company_name'] ?? 'Enterprise ERP'));
        $pdf->SetMargins(18, 15, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->AddPage();
        $pdf->SetTitle($this->text('Fuel Voucher - '.$bill->bill_number));

        // Header
        $logoPath = ! empty($company['company_logo']) ? storage_path('app/public/'.$company['company_logo']) : '';
        if ($logoPath && file_exists($logoPath)) {
            $pdf->Image($logoPath, 18, 14, 15, 15);
        } else {
            $pdf->SetFillColor(79, 70, 229);
            $pdf->Rect(18, 14, 15, 15, 'F');
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetXY(18, 19);
            $mark = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($company['company_name'] ?? 'ER')), 0, 2)) ?: 'ER';
            $pdf->Cell(15, 5, $this->text($mark), 0, 0, 'C');
        }

        $pdf->SetXY(37, 14);
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(95, 6.5, $this->text($this->shorten((string) ($company['company_name'] ?? 'Enterprise ERP'), 36)), 0, 1);
        $pdf->SetX(37);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(79, 70, 229);
        $pdf->Cell(95, 5, 'FUEL CLAIM & REIMBURSEMENT VOUCHER', 0, 1);

        $pdf->SetXY(132, 14.5);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->Cell(60, 5, 'Voucher: '.$this->text($bill->bill_number), 0, 1, 'R');
        $pdf->SetX(132);
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(60, 5, 'Date: '.($bill->bill_date?->format('d M Y') ?? 'N/A'), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, 33, 192, 33);
        $pdf->SetY(38);

        // Metadata
        $rows = [
            ['Employee', ($emp?->name ?? 'N/A').' ('.($emp?->employee_code ?? '-').')', 'Status / Channel', $bill->status.($bill->payout_channel ? ' / '.$bill->payout_channel : '')],
            ['Department / Role', ($emp?->department?->name ?? 'General').' / '.($emp?->designationRef?->title ?? $emp?->designation ?? '-'), 'Payroll Session', $bill->payrollSession?->code ?? 'Standard'],
            ['Fuel Type & Rate', $bill->fuel_type.' @ '.$currency.' '.number_format($bill->rate_per_liter_minor / 100, 2).'/L', 'Monthly Quota', number_format($bill->quota_liters_snapshot, 1).' L'.($bill->exceeds_quota ? ' (OVER LIMIT)' : '')],
            ['Vehicle / Card', ($bill->allowance?->vehicle_number ?: 'N/A').' / '.($bill->allowance?->fuel_card_number ?: 'N/A'), 'Total Claimed', number_format($bill->total_liters, 2).' L | '.$currency.' '.number_format($bill->total_amount_minor / 100, 2)],
        ];

        $pdf->SetDrawColor(224, 228, 236);
        $pdf->SetLineWidth(0.25);
        foreach ($rows as [$l1, $v1, $l2, $v2]) {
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

        // Receipt Items Table
        $pdf->Ln(6);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 6, 'Itemized Fuel Receipts & Slips', 0, 1);

        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
        $pdf->Cell(26, 7, ' Receipt #', 1, 0, 'L', true);
        $pdf->Cell(36, 7, ' Fuel Station', 1, 0, 'L', true);
        $pdf->Cell(22, 7, ' Odometer', 1, 0, 'R', true);
        $pdf->Cell(20, 7, ' Liters', 1, 0, 'R', true);
        $pdf->Cell(30, 7, ' Amount', 1, 0, 'R', true);
        $pdf->Cell(30, 7, ' Remarks', 1, 1, 'L', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($bill->items_json ?? [] as $idx => $item) {
            $pdf->Cell(10, 6.5, (string) ($idx + 1), 1, 0, 'C');
            $pdf->Cell(26, 6.5, ' '.$this->text($this->shorten((string) ($item['receipt_no'] ?: '-'), 14)), 1, 0, 'L');
            $pdf->Cell(36, 6.5, ' '.$this->text($this->shorten((string) ($item['station'] ?: '-'), 20)), 1, 0, 'L');
            $pdf->Cell(22, 6.5, ($item['odometer_km'] ? number_format((int) $item['odometer_km']).' km' : '-').' ', 1, 0, 'R');
            $pdf->Cell(20, 6.5, number_format((float) ($item['liters'] ?? 0), 2).' ', 1, 0, 'R');
            $pdf->Cell(30, 6.5, $currency.' '.number_format(((int) ($item['amount_minor'] ?? 0)) / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(30, 6.5, ' '.$this->text($this->shorten((string) ($item['description'] ?: '-'), 17)), 1, 1, 'L');
        }

        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(94, 8, '  TOTAL FUEL CLAIM', 1, 0, 'L', true);
        $pdf->Cell(20, 8, number_format($bill->total_liters, 2).' L ', 1, 0, 'R', true);
        $pdf->Cell(60, 8, $currency.' '.number_format($bill->total_amount_minor / 100, 2).'  ', 1, 1, 'R', true);

        if ($bill->narration) {
            $pdf->Ln(4);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(0, 5, 'Narration / Purpose:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->MultiCell(174, 5.5, $this->text($bill->narration), 0, 'L');
        }

        $sigY = max(218, $pdf->GetY() + 26);
        $pdf->SetDrawColor(152, 162, 179);
        $pdf->Line(18, $sigY, 68, $sigY);
        $pdf->Line(83, $sigY, 133, $sigY);
        $pdf->Line(145, $sigY, 192, $sigY);
        $pdf->SetXY(18, $sigY + 2);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(50, 4.5, 'Claimant Signature', 0, 0, 'L');
        $pdf->SetX(83);
        $pdf->Cell(50, 4.5, 'Admin / HR Approval', 0, 0, 'C');
        $pdf->SetX(145);
        $pdf->Cell(47, 4.5, 'Finance / Accounts', 0, 1, 'R');

        return $pdf->Output('S');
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
