<?php

namespace App\Services\Pdf;

use App\Models\{HrSalaryRevision, Setting};
use FPDF;

class SalaryIncrementPdfService
{
    public function incrementLetter(HrSalaryRevision $revision): string
    {
        $revision->loadMissing([
            'employee.department',
            'employee.designationRef',
            'employee.location',
            'approver',
        ]);

        $employee = $revision->employee;
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?? 'PKR'));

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
                $this->Cell(0, 5, $this->companyFooter.'  |  Confidential Compensation Document', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([
            $company['company_address'] ?? null,
            $company['company_phone'] ?? null,
            $company['company_email'] ?? null,
        ]);
        $pdf->companyFooter = $this->text(substr(implode('  |  ', $footerParts), 0, 110) ?: ($company['company_name'] ?? 'Human Resources'));

        $pdf->SetMargins(18, 16, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->AddPage();
        $pdf->SetTitle($this->text('Salary Revision Letter - '.$revision->revision_number));
        $pdf->SetCreator($this->text($company['company_name'] ?? 'Payroll & HR'));

        // Company letterhead
        $logoPath = ! empty($company['company_logo']) ? storage_path('app/public/'.$company['company_logo']) : '';
        if ($logoPath && file_exists($logoPath)) {
            $pdf->Image($logoPath, 18, 15, 16, 16);
        } else {
            $pdf->SetFillColor(91, 82, 229);
            $pdf->Rect(18, 15, 16, 16, 'F');
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetXY(18, 20.5);
            $mark = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) ($company['company_name'] ?? 'CO')), 0, 2)) ?: 'CO';
            $pdf->Cell(16, 5, $this->text($mark), 0, 0, 'C');
        }

        $pdf->SetXY(39, 15);
        $pdf->SetFont('Arial', 'B', 15);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(105, 7, $this->text($company['company_name'] ?? 'Enterprise ERP'), 0, 1);
        $pdf->SetX(39);
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(105, 5, $this->text($company['company_tagline'] ?? 'Human Resources & Compensation'), 0, 1);

        // Right metadata block
        $pdf->SetXY(140, 15);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(52, 5, 'REF: '.$this->text($revision->revision_number), 0, 1, 'R');
        $pdf->SetX(140);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell(52, 5, 'Date: '.now()->format('d M Y'), 0, 1, 'R');
        $pdf->SetX(140);
        $pdf->Cell(52, 5, 'Effective: '.($revision->effective_date?->format('d M Y') ?? '-'), 0, 1, 'R');

        $pdf->Ln(8);
        $pdf->SetDrawColor(91, 82, 229);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, $pdf->GetY(), 192, $pdf->GetY());
        $pdf->SetLineWidth(0.2);

        // Document title
        $pdf->Ln(7);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetTextColor(16, 24, 40);
        $typeTitle = ucwords(strtolower(str_replace('_', ' ', (string) $revision->revision_type)));
        $pdf->Cell(0, 8, $this->text('SALARY REVISION & INCREMENT LETTER'), 0, 1, 'C');
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(0, 5, $this->text("Classification: {$typeTitle}  |  Status: {$revision->status}"), 0, 1, 'C');

        // Employee Box
        $pdf->Ln(7);
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $yBox = $pdf->GetY();
        $pdf->Rect(18, $yBox, 174, 24, 'DF');

        $pdf->SetXY(22, $yBox + 4);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(90, 5, $this->text($employee?->name ?? 'Employee'), 0, 0);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell(76, 5, $this->text('Employee Code: '.($employee?->employee_code ?? '-')), 0, 1, 'R');

        $pdf->SetX(22);
        $pdf->SetFont('Arial', '', 9);
        $designation = $employee?->designationRef?->title ?? $employee?->designation ?? '-';
        $department = $employee?->department?->name ?? '-';
        $location = $employee?->location?->name ?? '-';
        $pdf->Cell(90, 5.5, $this->text("Designation: {$designation}"), 0, 0);
        $pdf->Cell(76, 5.5, $this->text("Department: {$department}"), 0, 1, 'R');

        $pdf->SetX(22);
        $pdf->Cell(90, 5.5, $this->text("Location: {$location}"), 0, 0);
        $pdf->Cell(76, 5.5, $this->text('Payout Mode: '.($employee?->payment_mode ?? 'BANK')), 0, 1, 'R');

        // Opening letter paragraph
        $pdf->Ln(10);
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->MultiCell(
            0,
            6,
            $this->text(
                "Dear {$employee?->name},\n\n"
                ."We are pleased to formally inform you that in recognition of your contributions and performance with "
                .($company['company_name'] ?? 'the organization')
                .', your monthly compensation package has been revised effective '
                .($revision->effective_date?->format('d F Y') ?? '-')
                .'. Please find your updated compensation details summarized below:'
            )
        );

        // Compensation comparison table
        $pdf->Ln(6);
        $pdf->SetFillColor(91, 82, 229);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(66, 8, '  Compensation Component', 1, 0, 'L', true);
        $pdf->Cell(36, 8, 'Previous', 1, 0, 'R', true);
        $pdf->Cell(36, 8, 'Revised', 1, 0, 'R', true);
        $pdf->Cell(36, 8, 'Change', 1, 1, 'R', true);

        $prevDay = $revision->previous_base_minor > 0 ? (int) round($revision->previous_base_minor / 30) : 0;
        $prevHour = $revision->previous_base_minor > 0 ? (int) round($revision->previous_base_minor / 240) : 0;
        $stipendDiff = $revision->new_stipend_minor - $revision->previous_stipend_minor;
        $prevGross = $revision->previous_base_minor + $revision->previous_stipend_minor;
        $newGross = $revision->new_base_minor + $revision->new_stipend_minor;
        $grossDiff = $newGross - $prevGross;

        $rows = [
            ['Monthly Base Salary', $this->money($revision->previous_base_minor, $currency), $this->money($revision->new_base_minor, $currency), $this->signedMoney($revision->increment_minor, $currency).' ('.($revision->increment_percent >= 0 ? '+' : '').number_format($revision->increment_percent, 2).'%)'],
            ['Monthly Stipend', $this->money($revision->previous_stipend_minor, $currency), $this->money($revision->new_stipend_minor, $currency), $this->signedMoney($stipendDiff, $currency)],
            ['Per-Day Rate (30-Day Basis)', $this->money($prevDay, $currency), $this->money($revision->per_day_minor, $currency), $this->signedMoney($revision->per_day_minor - $prevDay, $currency)],
            ['Per-Hour Rate (8-Hr Shift)', $this->money($prevHour, $currency), $this->money($revision->per_hour_minor, $currency), $this->signedMoney($revision->per_hour_minor - $prevHour, $currency)],
        ];

        $pdf->SetTextColor(30, 41, 59);
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetDrawColor(226, 232, 240);
        foreach ($rows as $idx => $row) {
            $fill = $idx % 2 === 1;
            $pdf->SetFillColor(248, 250, 252);
            $pdf->Cell(66, 7.5, '  '.$this->text($row[0]), 1, 0, 'L', $fill);
            $pdf->Cell(36, 7.5, $this->text($row[1]).' ', 1, 0, 'R', $fill);
            $pdf->Cell(36, 7.5, $this->text($row[2]).' ', 1, 0, 'R', $fill);
            $pdf->Cell(36, 7.5, $this->text($row[3]).' ', 1, 1, 'R', $fill);
        }

        // Total package row
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(66, 8.5, '  Total Monthly Fixed Package', 1, 0, 'L', true);
        $pdf->Cell(36, 8.5, $this->money($prevGross, $currency).' ', 1, 0, 'R', true);
        $pdf->Cell(36, 8.5, $this->money($newGross, $currency).' ', 1, 0, 'R', true);
        $pdf->Cell(36, 8.5, $this->signedMoney($grossDiff, $currency).' ', 1, 1, 'R', true);

        if ($revision->remarks) {
            $pdf->Ln(6);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(0, 5, 'Remarks / Notes:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->MultiCell(0, 5.5, $this->text($revision->remarks));
        }

        $pdf->Ln(6);
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->MultiCell(
            0,
            5.5,
            $this->text(
                'All other terms and conditions of your employment remain unchanged. Statutory deductions (withholding tax, EOBI, and provident fund where applicable) will continue to apply as per company policy and prevailing law.'
            )
        );

        // Signatures
        $pdf->Ln(18);
        $ySig = $pdf->GetY();
        $pdf->SetDrawColor(148, 163, 184);
        $pdf->Line(18, $ySig, 78, $ySig);
        $pdf->Line(132, $ySig, 192, $ySig);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->SetXY(18, $ySig + 2);
        $pdf->Cell(60, 5, 'Human Resources / Management', 0, 0, 'L');
        $pdf->SetXY(132, $ySig + 2);
        $pdf->Cell(60, 5, 'Employee Acknowledgement', 0, 1, 'L');

        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetX(18);
        $pdf->Cell(60, 4.5, $this->text($revision->approver?->name ? 'Approved by: '.$revision->approver->name : 'Authorized Signatory'), 0, 0, 'L');
        $pdf->SetX(132);
        $pdf->Cell(60, 4.5, $this->text($employee?->name ?? ''), 0, 1, 'L');

        return $pdf->Output('S');
    }

    protected function money(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2);
    }

    protected function signedMoney(int $minor, string $currency): string
    {
        $prefix = $minor > 0 ? '+' : ($minor < 0 ? '-' : '');

        return $prefix.$currency.' '.number_format(abs($minor) / 100, 2);
    }

    protected function text(?string $value): string
    {
        $clean = trim((string) $value);
        if ($clean === '') {
            return '';
        }

        return @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $clean) ?: $clean;
    }
}
