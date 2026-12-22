<?php

namespace App\Services\Pdf;

use App\Models\{Employee, Setting};
use FPDF;

class HrCertificatePdfService
{
    public function employmentCertificate(Employee $employee, bool $includeSalary = false): string
    {
        $employee->loadMissing('department', 'designationRef', 'location', 'reportingManager');
        $company = Setting::company();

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
                $this->Cell(0, 5, $this->companyFooter.'  |  System Verified HR Document', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([
            $company['company_address'] ?? null,
            $company['company_phone'] ?? null,
            $company['company_email'] ?? null,
            $company['company_website'] ?? null,
        ]);
        $pdf->companyFooter = $this->text($this->shorten(implode('  |  ', $footerParts), 110) ?: ($company['company_name'] ?? 'Human Resources'));

        $pdf->SetMargins(18, 16, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->AddPage();
        $pdf->SetTitle($this->text('Employment Certificate - '.$employee->employee_code));
        $pdf->SetCreator($this->text($company['company_name'] ?? 'HR Department'));

        // Company letterhead
        $logoPath = ! empty($company['company_logo']) ? storage_path('app/public/'.$company['company_logo']) : '';
        if ($logoPath && file_exists($logoPath)) {
            $pdf->Image($logoPath, 18, 15, 16, 16);
        } else {
            $pdf->SetFillColor(23, 92, 211);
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
        $pdf->Cell(100, 7, $this->text($this->shorten((string) ($company['company_name'] ?? 'Company'), 38)), 0, 1);
        $pdf->SetX(39);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(100, 5, $this->text('Human Resources Department'), 0, 1);

        $pdf->SetXY(136, 16);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell(56, 5, 'Ref: HR/CERT/'.$employee->employee_code.'/'.now()->format('Y'), 0, 1, 'R');
        $pdf->SetX(136);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->Cell(56, 5, 'Date: '.now()->format('d F Y'), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.7);
        $pdf->Line(18, 36, 192, 36);

        // Title Banner
        $pdf->SetY(46);
        $pdf->SetFont('Arial', 'B', 15);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 8, 'TO WHOM IT MAY CONCERN', 0, 1, 'C');
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetTextColor(23, 92, 211);
        $pdf->Cell(0, 6, 'EMPLOYMENT VERIFICATION CERTIFICATE', 0, 1, 'C');

        $pdf->Ln(8);
        $pdf->SetFont('Arial', '', 10.5);
        $pdf->SetTextColor(34, 43, 58);

        $designation = $employee->designationRef?->title ?? $employee->designation ?? 'Staff Member';
        $department = $employee->department?->name ?? 'General Operations';
        $joining = $employee->joining_date ? $employee->joining_date->format('d F Y') : 'N/A';
        $employmentType = ucwords(strtolower(str_replace('_', ' ', $employee->employment_type ?: 'PERMANENT')));
        $companyName = (string) ($company['company_name'] ?? 'our organization');
        $statusPhrase = in_array($employee->status, ['ACTIVE', 'PROBATION'], true)
            ? 'is currently employed with'
            : 'was employed with';

        $body = sprintf(
            'This is to certify that %s%s (Employee ID: %s%s) %s %s as %s in the %s department on a %s basis, effective from %s.',
            $employee->name,
            $employee->father_or_spouse_name ? ' S/O / D/O '.$employee->father_or_spouse_name : '',
            $employee->employee_code,
            $employee->cnic ? ', CNIC: '.$employee->cnic : '',
            $statusPhrase,
            $companyName,
            $designation,
            $department,
            $employmentType,
            $joining
        );
        $pdf->MultiCell(174, 7, $this->text($body), 0, 'J');

        // Summary box
        $pdf->Ln(6);
        $boxY = $pdf->GetY();
        $rows = [
            ['Employee Name', $employee->name],
            ['Employee Code', $employee->employee_code],
            ['CNIC / National ID', $employee->cnic ?: 'Not on file'],
            ['Designation', $designation],
            ['Department', $department],
            ['Work Location', $employee->location?->name ?? 'Head Office'],
            ['Date of Joining', $joining],
            ['Employment Status', ucwords(strtolower((string) $employee->status))],
        ];
        if ($includeSalary) {
            $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));
            $salary = number_format(((int) $employee->base_salary_minor) / 100, 2);
            $rows[] = ['Monthly Gross Base Salary', $currency.' '.$salary];
        }

        $rowH = 8;
        $pdf->SetDrawColor(226, 230, 236);
        $pdf->SetLineWidth(0.25);
        foreach ($rows as $idx => [$label, $val]) {
            $y = $boxY + ($idx * $rowH);
            $pdf->SetXY(18, $y);
            $pdf->SetFillColor(248, 250, 252);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(62, $rowH, '  '.$this->text($label), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(112, $rowH, '  '.$this->text($val), 1, 1, 'L', true);
        }

        $pdf->Ln(8);
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetTextColor(52, 64, 84);
        $closing = 'This certificate is issued upon the request of the employee for official verification purposes without any financial obligation or liability on the part of the company or its authorized signatories.';
        $pdf->MultiCell(174, 6.5, $this->text($closing), 0, 'J');

        $sigY = max(218, $pdf->GetY() + 28);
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

    private function text(string $value): string
    {
        return iconv('UTF-8', 'windows-1252//TRANSLIT', $value) ?: $value;
    }

    private function shorten(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length - 1).'...' : $value;
    }
}
