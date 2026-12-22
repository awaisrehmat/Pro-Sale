<?php

namespace App\Services\Pdf;

use App\Models\{HrFinalSettlement, Setting};
use FPDF;

class HrFinalSettlementPdfService
{
    public function settlementStatementPdf(HrFinalSettlement $settlement): string
    {
        $settlement->loadMissing([
            'employee.department',
            'employee.designationRef',
            'employee.location',
            'clearances.clearer',
            'approver',
            'payer',
        ]);

        $emp = $settlement->employee;
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Final Settlement Statement - '.$settlement->settlement_number);

        $this->renderHeader(
            $pdf,
            $company,
            'FINAL SETTLEMENT & CLEARANCE STATEMENT',
            'Ref: '.$settlement->settlement_number,
            'Last Working Date: '.($settlement->last_working_date?->format('d M Y') ?? 'N/A')
        );

        // Employee & Tenure Metadata Grid
        $designation = $emp?->designationRef?->title ?? $emp?->designation ?? 'Staff Member';
        $department = $emp?->department?->name ?? 'General';
        $tenureYears = round(((int) $settlement->tenure_days) / 365.0, 2);

        $infoRows = [
            ['Employee Name & Code', ($emp?->name ?? 'N/A').' ('.($emp?->employee_code ?? '-').')', 'Exit Type & Status', $settlement->exit_type.' / '.$settlement->status],
            ['Department / Designation', $department.' / '.$designation, 'Date of Joining', $emp?->joining_date?->format('d M Y') ?? 'N/A'],
            ['CNIC / National ID', $emp?->cnic ?: 'Not on file', 'Last Working Date', $settlement->last_working_date?->format('d M Y') ?? 'N/A'],
            ['Monthly Base Snapshot', $this->money($settlement->base_salary_snapshot_minor, $currency), 'Service Tenure', $settlement->tenure_days.' days ('.$tenureYears.' yrs)'],
        ];

        $pdf->SetDrawColor(224, 228, 236);
        $pdf->SetLineWidth(0.25);
        foreach ($infoRows as [$l1, $v1, $l2, $v2]) {
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(38, 7, ' '.$this->text($l1), 1, 0, 'L', true);

            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(51, 7, ' '.$this->text($this->shorten($v1, 30)), 1, 0, 'L', true);

            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(38, 7, ' '.$this->text($l2), 1, 0, 'L', true);

            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(47, 7, ' '.$this->text($this->shorten($v2, 27)), 1, 1, 'L', true);
        }

        // Exit Clearance Table
        $pdf->Ln(4);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 6, '1. Multi-Department Exit Clearance Sign-Off', 0, 1);

        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(24, 6.5, ' Dept', 1, 0, 'L', true);
        $pdf->Cell(60, 6.5, ' Clearance Gate', 1, 0, 'L', true);
        $pdf->Cell(24, 6.5, ' Status', 1, 0, 'C', true);
        $pdf->Cell(30, 6.5, ' Asset Ded.', 1, 0, 'R', true);
        $pdf->Cell(36, 6.5, ' Cleared By', 1, 1, 'L', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($settlement->clearances as $clr) {
            $pdf->Cell(24, 6.2, ' '.$this->text($clr->department_code), 1, 0, 'L');
            $pdf->Cell(60, 6.2, ' '.$this->text($this->shorten($clr->title, 34)), 1, 0, 'L');
            $pdf->Cell(24, 6.2, $this->text($clr->status), 1, 0, 'C');
            $pdf->Cell(30, 6.2, $this->money($clr->asset_deduction_minor, $currency).' ', 1, 0, 'R');
            $pdf->Cell(36, 6.2, ' '.$this->text($this->shorten($clr->clearer?->name ?? 'Pending', 19)), 1, 1, 'L');
        }

        // Earnings vs Deductions Table
        $pdf->Ln(4);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 6, '2. Itemized Final Settlement Calculation', 0, 1);

        $earnings = [
            ['Unpaid Salary ('.$settlement->unpaid_salary_days.' days)', $settlement->unpaid_salary_minor],
            ['Encashable Leave Balance ('.$settlement->encashable_leave_days.' days)', $settlement->leave_encashment_minor],
            ['Tenure Gratuity ('.($settlement->gratuity_eligible ? $settlement->gratuity_years.' yrs' : 'Ineligible').')', $settlement->gratuity_minor],
            ['Other Arrears / Reimbursements', $settlement->other_earnings_minor],
        ];
        $deductions = [
            ['Active Loan & Advance Recovery', $settlement->loan_recovery_minor],
            ['Notice Period Shortfall ('.$settlement->notice_shortfall_days.' days)', $settlement->notice_shortfall_deduction_minor],
            ['Withholding Income Tax', $settlement->tax_deduction_minor],
            ['Asset / Other Deductions', $settlement->other_deductions_minor],
        ];

        $pdf->SetFillColor(240, 253, 244);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(21, 128, 61);
        $pdf->Cell(57, 6.5, ' Entitlements & Earnings', 1, 0, 'L', true);
        $pdf->Cell(30, 6.5, 'Amount ', 1, 0, 'R', true);

        $pdf->SetFillColor(254, 242, 242);
        $pdf->SetTextColor(185, 28, 28);
        $pdf->Cell(57, 6.5, ' Recoveries & Deductions', 1, 0, 'L', true);
        $pdf->Cell(30, 6.5, 'Amount ', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        for ($i = 0; $i < 4; $i++) {
            [$eLabel, $eAmt] = $earnings[$i];
            [$dLabel, $dAmt] = $deductions[$i];
            $pdf->Cell(57, 6.5, ' '.$this->text($this->shorten($eLabel, 34)), 1, 0, 'L');
            $pdf->Cell(30, 6.5, $this->money($eAmt, $currency).' ', 1, 0, 'R');
            $pdf->Cell(57, 6.5, ' '.$this->text($this->shorten($dLabel, 34)), 1, 0, 'L');
            $pdf->Cell(30, 6.5, $this->money($dAmt, $currency).' ', 1, 1, 'R');
        }

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->Cell(57, 7, ' Total Gross Entitlements', 1, 0, 'L', true);
        $pdf->Cell(30, 7, $this->money($settlement->total_earnings_minor, $currency).' ', 1, 0, 'R', true);
        $pdf->Cell(57, 7, ' Total Recoveries & Deductions', 1, 0, 'L', true);
        $pdf->Cell(30, 7, $this->money($settlement->total_deductions_minor, $currency).' ', 1, 1, 'R', true);

        // Net Payable Banner
        $pdf->Ln(3);
        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->Cell(114, 9.5, '  NET FINAL SETTLEMENT PAYABLE', 1, 0, 'L', true);
        $pdf->Cell(60, 9.5, $this->money($settlement->net_payable_minor, $currency).'  ', 1, 1, 'R', true);

        if ($settlement->status === 'PAID') {
            $pdf->SetTextColor(30, 36, 51);
            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetFont('Arial', '', 8.5);
            $payoutLine = sprintf(
                'Disbursed on %s (Ref: %s)  |  Bank Transfer: %s  |  Cash Payout: %s',
                $settlement->payment_date?->format('d M Y') ?? 'N/A',
                $settlement->payment_reference ?: 'N/A',
                $this->money($settlement->paid_bank_minor, $currency),
                $this->money($settlement->paid_cash_minor, $currency)
            );
            $pdf->Cell(174, 7, '  '.$this->text($payoutLine), 1, 1, 'L', true);
        }

        // Release Declaration
        $pdf->Ln(5);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        $release = 'Employee Declaration: I hereby acknowledge receipt of the above full and final settlement amount in complete satisfaction of all salary, leave encashment, gratuity, and statutory dues owed to me by the organization, with no further financial claim whatsoever.';
        $pdf->MultiCell(174, 5, $this->text($release), 0, 'J');

        $sigY = min(258, max($pdf->GetY() + 18, 238));
        $pdf->SetDrawColor(152, 162, 179);
        $pdf->Line(18, $sigY, 68, $sigY);
        $pdf->Line(83, $sigY, 133, $sigY);
        $pdf->Line(145, $sigY, 192, $sigY);

        $pdf->SetXY(18, $sigY + 1.5);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(50, 4.5, 'Employee Signature', 0, 0, 'L');
        $pdf->SetX(83);
        $pdf->Cell(50, 4.5, 'Head of Human Resources', 0, 0, 'C');
        $pdf->SetX(145);
        $pdf->Cell(47, 4.5, 'Finance & Accounts', 0, 1, 'R');

        return $pdf->Output('S');
    }

    public function experienceCertificatePdf(HrFinalSettlement $settlement): string
    {
        $settlement->loadMissing(['employee.department', 'employee.designationRef', 'employee.location']);
        $emp = $settlement->employee;
        $company = Setting::company();
        $companyName = (string) ($company['company_name'] ?? 'Enterprise ERP');

        $pdf = $this->makePdf($company, 'Experience Certificate - '.($emp?->employee_code ?? $settlement->settlement_number));

        $this->renderHeader(
            $pdf,
            $company,
            'EXPERIENCE & RELIEVING CERTIFICATE',
            'Ref: HR/EXP/'.($emp?->employee_code ?? 'EMP').'/'.now()->format('Y'),
            'Issue Date: '.now()->format('d F Y')
        );

        $pdf->Ln(6);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 8, 'TO WHOM IT MAY CONCERN', 0, 1, 'C');

        $pdf->Ln(6);
        $pdf->SetFont('Arial', '', 10.5);
        $pdf->SetTextColor(34, 43, 58);

        $designation = $emp?->designationRef?->title ?? $emp?->designation ?? 'Staff Member';
        $department = $emp?->department?->name ?? 'General Operations';
        $joining = $emp?->joining_date ? $emp->joining_date->format('d F Y') : 'N/A';
        $lwd = $settlement->last_working_date ? $settlement->last_working_date->format('d F Y') : 'N/A';

        $p1 = sprintf(
            'This is to certify that %s%s (Employee ID: %s%s) served with %s from %s to %s. At the time of separation, %s held the position of %s in the %s department.',
            $emp?->name ?? 'the employee',
            $emp?->father_or_spouse_name ? ' S/O / D/O '.$emp->father_or_spouse_name : '',
            $emp?->employee_code ?? 'N/A',
            $emp?->cnic ? ', CNIC: '.$emp->cnic : '',
            $companyName,
            $joining,
            $lwd,
            $emp?->name ?? 'the employee',
            $designation,
            $department
        );
        $pdf->MultiCell(174, 7, $this->text($p1), 0, 'J');

        $pdf->Ln(4);
        $p2 = sprintf(
            'All departmental clearances and final settlement formalities (Ref: %s) have been completed and %s stands relieved from duties effective close of business on %s.',
            $settlement->settlement_number,
            $emp?->name ?? 'the employee',
            $lwd
        );
        $pdf->MultiCell(174, 7, $this->text($p2), 0, 'J');

        $pdf->Ln(4);
        $p3 = 'During this tenure with our organization, contributions to assigned responsibilities were appreciated. We wish every success in future professional endeavors.';
        $pdf->MultiCell(174, 7, $this->text($p3), 0, 'J');

        // Service Summary Box
        $pdf->Ln(6);
        $rows = [
            ['Employee Name', $emp?->name ?? 'N/A'],
            ['Employee Code', $emp?->employee_code ?? 'N/A'],
            ['Last Designation', $designation],
            ['Department', $department],
            ['Period of Service', $joining.'  to  '.$lwd],
            ['Final Settlement Ref', $settlement->settlement_number.' ('.$settlement->status.')'],
        ];
        $pdf->SetDrawColor(226, 230, 236);
        foreach ($rows as [$label, $val]) {
            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(60, 8, '  '.$this->text($label), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(114, 8, '  '.$this->text($val), 1, 1, 'L', true);
        }

        $sigY = max(222, $pdf->GetY() + 26);
        $pdf->SetDrawColor(152, 162, 179);
        $pdf->Line(18, $sigY, 78, $sigY);
        $pdf->SetXY(18, $sigY + 2);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(60, 5, 'Head of Human Resources', 0, 1, 'L');
        $pdf->SetX(18);
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(60, 4.5, $this->text($companyName), 0, 1, 'L');

        $pdf->Line(132, $sigY, 192, $sigY);
        $pdf->SetXY(132, $sigY + 2);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(60, 5, 'Authorized Signatory', 0, 1, 'R');
        $pdf->SetX(132);
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(60, 4.5, 'Company Seal & Stamp', 0, 1, 'R');

        return $pdf->Output('S');
    }

    private function makePdf(array $company, string $title): FPDF
    {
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
                $this->Cell(0, 5, $this->companyFooter.'  |  Official HR & Finance Record', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([
            $company['company_address'] ?? null,
            $company['company_phone'] ?? null,
            $company['company_email'] ?? null,
        ]);
        $pdf->companyFooter = $this->text($this->shorten(implode('  |  ', $footerParts), 110) ?: ($company['company_name'] ?? 'Human Resources'));
        $pdf->SetMargins(18, 15, 18);
        $pdf->SetAutoPageBreak(true, 20);
        $pdf->AddPage();
        $pdf->SetTitle($this->text($title));

        return $pdf;
    }

    private function renderHeader(FPDF $pdf, array $company, string $docTitle, string $rightLine1, string $rightLine2): void
    {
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
        $pdf->Cell(95, 5, $this->text($docTitle), 0, 1);

        $pdf->SetXY(132, 14.5);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->Cell(60, 5, $this->text($rightLine1), 0, 1, 'R');
        $pdf->SetX(132);
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(60, 5, $this->text($rightLine2), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, 33, 192, 33);
        $pdf->SetY(37);
    }

    private function money(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2);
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
