<?php

namespace App\Services\Pdf;

use App\Models\{PayrollItem, Setting};
use FPDF;

class PayslipPdfService
{
    public function generate(PayrollItem $item): string
    {
        $item->loadMissing(
            'payrollRun',
            'employee.department',
            'employee.designationRef',
            'employee.location',
            'employeeLoan'
        );

        $emp = $item->employee;
        $run = $item->payrollRun;
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));
        $periodLabel = date('F Y', mktime(0, 0, 0, (int) $run->period_month, 1, (int) $run->period_year));

        $pdf = new class extends FPDF {
            public string $footerLine = '';

            public function Footer(): void
            {
                $this->SetY(-14);
                $this->SetDrawColor(220, 224, 230);
                $this->Line(15, $this->GetY(), 195, $this->GetY());
                $this->SetY(-11);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(130, 138, 152);
                $this->Cell(0, 5, $this->footerLine.'  |  Computer Generated Payslip', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([
            $company['company_name'] ?? null,
            $company['company_phone'] ?? null,
            $company['company_email'] ?? null,
        ]);
        $pdf->footerLine = $this->text(implode('  |  ', $footerParts) ?: 'Payroll Department');

        $pdf->SetMargins(15, 14, 15);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();
        $pdf->SetTitle($this->text("Payslip {$emp->employee_code} {$periodLabel}"));

        // Header Letterhead
        $logoPath = ! empty($company['company_logo']) ? storage_path('app/public/'.$company['company_logo']) : '';
        if ($logoPath && file_exists($logoPath)) {
            $pdf->Image($logoPath, 15, 14, 15, 15);
        } else {
            $pdf->SetFillColor(91, 82, 229);
            $pdf->Rect(15, 14, 15, 15, 'F');
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetXY(15, 19);
            $mark = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($company['company_name'] ?? 'CO')), 0, 2)) ?: 'CO';
            $pdf->Cell(15, 5, $mark, 0, 0, 'C');
        }

        $pdf->SetXY(35, 14);
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(95, 7, $this->text((string) ($company['company_name'] ?? 'Company')), 0, 1);
        $pdf->SetX(35);
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(95, 5, $this->text((string) ($company['company_address'] ?: 'Human Resources & Payroll Department')), 0, 1);

        $pdf->SetXY(130, 14);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(65, 7, 'SALARY PAYSLIP', 0, 1, 'R');
        $pdf->SetX(130);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell(65, 5, $this->text($periodLabel.'  ('.$run->run_number.')'), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(15, 34, 195, 34);

        // Employee Info Grid
        $pdf->SetY(39);
        $infoPairs = [
            ['Employee Name', $emp->name, 'Employee Code', $emp->employee_code],
            ['Designation', $emp->designationRef?->title ?? $emp->designation ?? '—', 'Department', $emp->department?->name ?? '—'],
            ['CNIC / National ID', $emp->cnic ?: '—', 'Location', $emp->location?->name ?? '—'],
            ['Payment Mode', $item->payment_mode ?: 'BANK', 'Bank / IBAN', trim(($emp->bank_name ?: '').' '.($emp->iban ?: $emp->bank_account_number ?: '—'))],
            ['Payout Status', $item->payout_status, 'Attendance Summary', "Absent: {$item->absent_days}d  |  Late: {$item->late_days}d  |  OT: {$item->overtime_minutes}m"],
        ];

        $pdf->SetDrawColor(226, 230, 236);
        $pdf->SetLineWidth(0.2);
        foreach ($infoPairs as [$l1, $v1, $l2, $v2]) {
            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetFont('Arial', 'B', 8);
            $pdf->SetTextColor(102, 112, 133);
            $pdf->Cell(34, 7, ' '.$this->text($l1), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(56, 7, ' '.$this->text($this->shorten($v1, 30)), 1, 0, 'L', true);

            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetFont('Arial', 'B', 8);
            $pdf->SetTextColor(102, 112, 133);
            $pdf->Cell(34, 7, ' '.$this->text($l2), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(56, 7, ' '.$this->text($this->shorten($v2, 32)), 1, 1, 'L', true);
        }

        // Earnings vs Deductions Two-Column Table
        $pdf->Ln(7);
        $earnings = $item->breakdown_json['earnings'] ?? null;
        $deductions = $item->breakdown_json['deductions'] ?? null;

        if (! is_array($earnings)) {
            $earnings = [['label' => 'Basic / Gross Salary', 'amount_minor' => $item->base_salary_minor ?: $item->gross_salary_minor]];
            if ($item->stipend_minor > 0) $earnings[] = ['label' => 'Stipend', 'amount_minor' => $item->stipend_minor];
            if ($item->allowances_minor > 0) $earnings[] = ['label' => 'Allowances', 'amount_minor' => $item->allowances_minor];
            if ($item->fuel_welfare_minor > 0) $earnings[] = ['label' => 'Fuel & Welfare', 'amount_minor' => $item->fuel_welfare_minor];
            if ($item->bonus_arrears_minor > 0) $earnings[] = ['label' => 'Bonuses & Arrears', 'amount_minor' => $item->bonus_arrears_minor];
            if ($item->overtime_pay_minor > 0) $earnings[] = ['label' => 'Overtime Pay', 'amount_minor' => $item->overtime_pay_minor];
        }
        if (! is_array($deductions)) {
            $deductions = [];
            if ($item->attendance_deduction_minor > 0) $deductions[] = ['label' => 'Attendance Deduction', 'amount_minor' => $item->attendance_deduction_minor];
            if ($item->tax_deduction_minor > 0) $deductions[] = ['label' => 'Income Tax', 'amount_minor' => $item->tax_deduction_minor];
            if ($item->eobi_deduction_minor > 0) $deductions[] = ['label' => 'EOBI Contribution', 'amount_minor' => $item->eobi_deduction_minor];
            if ($item->pf_employee_minor > 0) $deductions[] = ['label' => 'Provident Fund', 'amount_minor' => $item->pf_employee_minor];
            if ($item->loan_deduction_minor > 0) $deductions[] = ['label' => 'Loan Installment', 'amount_minor' => $item->loan_deduction_minor];
            if ($item->other_deductions_minor > 0) $deductions[] = ['label' => 'Fines / Other Dues', 'amount_minor' => $item->other_deductions_minor];
        }

        $pdf->SetFillColor(91, 82, 229);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(62, 8, '  EARNINGS', 1, 0, 'L', true);
        $pdf->Cell(28, 8, $currency.'  ', 1, 0, 'R', true);
        $pdf->Cell(62, 8, '  DEDUCTIONS', 1, 0, 'L', true);
        $pdf->Cell(28, 8, $currency.'  ', 1, 1, 'R', true);

        $rows = max(count($earnings), count($deductions), 1);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(34, 43, 58);

        for ($i = 0; $i < $rows; $i++) {
            $e = $earnings[$i] ?? null;
            $d = $deductions[$i] ?? null;
            $pdf->Cell(62, 7.5, $e ? '  '.$this->text($this->shorten($e['label'], 34)) : '', 1, 0, 'L');
            $pdf->Cell(28, 7.5, $e ? number_format($e['amount_minor'] / 100, 2).'  ' : '', 1, 0, 'R');
            $pdf->Cell(62, 7.5, $d ? '  '.$this->text($this->shorten($d['label'], 34)) : '', 1, 0, 'L');
            $pdf->Cell(28, 7.5, $d ? number_format($d['amount_minor'] / 100, 2).'  ' : '', 1, 1, 'R');
        }

        $totalEarningsMinor = array_sum(array_column($earnings, 'amount_minor'));
        $totalDeductionsMinor = array_sum(array_column($deductions, 'amount_minor'));

        $pdf->SetFillColor(244, 245, 250);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(62, 8, '  TOTAL EARNINGS', 1, 0, 'L', true);
        $pdf->Cell(28, 8, number_format($totalEarningsMinor / 100, 2).'  ', 1, 0, 'R', true);
        $pdf->Cell(62, 8, '  TOTAL DEDUCTIONS', 1, 0, 'L', true);
        $pdf->Cell(28, 8, number_format($totalDeductionsMinor / 100, 2).'  ', 1, 1, 'R', true);

        // Net Payable Highlight Banner
        $pdf->Ln(7);
        $y = $pdf->GetY();
        $pdf->SetFillColor(244, 243, 255);
        $pdf->SetDrawColor(199, 203, 255);
        $pdf->Rect(15, $y, 180, 24, 'DF');
        $pdf->SetXY(20, $y + 4);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(170, 5, 'NET SALARY PAYABLE', 0, 1);
        $pdf->SetX(20);
        $pdf->SetFont('Arial', 'B', 18);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(170, 10, $currency.' '.number_format($item->net_salary_minor / 100, 2), 0, 1);

        if ($item->pf_employer_minor > 0 || $item->employeeLoan) {
            $pdf->Ln(8);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $notes = [];
            if ($item->pf_employer_minor > 0) {
                $notes[] = 'Employer Provident Fund Contribution: '.$currency.' '.number_format($item->pf_employer_minor / 100, 2);
            }
            if ($item->employeeLoan) {
                $notes[] = "Loan {$item->employeeLoan->loan_number} Remaining Balance: {$currency} ".number_format($item->employeeLoan->remaining_minor / 100, 2);
            }
            $pdf->MultiCell(180, 5.5, $this->text(implode('   |   ', $notes)), 0, 'L');
        }

        $sigY = max(225, $pdf->GetY() + 26);
        $pdf->SetDrawColor(152, 162, 179);
        foreach ([[15, 'Prepared By (HR)'], [77, 'Approved By (Finance)'], [140, 'Employee Signature']] as [$x, $label]) {
            $pdf->Line($x, $sigY, $x + 48, $sigY);
            $pdf->SetXY($x, $sigY + 2);
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetTextColor(102, 112, 133);
            $pdf->Cell(48, 5, $label, 0, 0, 'C');
        }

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
