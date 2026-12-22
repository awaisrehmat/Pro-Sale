<?php

namespace App\Services\Pdf;

use App\Models\{HrCandidate, Setting};
use FPDF;

class HrRecruitmentPdfService
{
    public function offerLetterPdf(HrCandidate $candidate): string
    {
        $candidate->loadMissing([
            'jobOpening.department',
            'jobOpening.designation',
            'jobOpening.location',
            'jobOpening.hiringManager',
        ]);
        $job = $candidate->jobOpening;
        $company = Setting::company();
        $companyName = (string) ($company['company_name'] ?? 'Enterprise Organization');

        $pdf = new class extends FPDF
        {
            public string $companyFooter = '';

            public function Footer(): void
            {
                $this->SetY(-15);
                $this->SetDrawColor(220, 224, 230);
                $this->Line(18, $this->GetY(), 192, $this->GetY());
                $this->SetY(-12);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(130, 138, 152);
                $this->Cell(0, 5, $this->companyFooter.'  |  Confidential Employment Offer', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([
            $company['company_address'] ?? null,
            $company['company_phone'] ?? null,
            $company['company_email'] ?? null,
        ]);
        $pdf->companyFooter = $this->clean(substr(implode('  |  ', $footerParts), 0, 110) ?: $companyName);

        $pdf->SetMargins(18, 16, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->AddPage();
        $pdf->SetTitle($this->clean('Employment Offer Letter - '.$candidate->candidate_code));

        // Letterhead
        $logoPath = ! empty($company['company_logo']) ? storage_path('app/public/'.$company['company_logo']) : '';
        if ($logoPath && file_exists($logoPath)) {
            $pdf->Image($logoPath, 18, 15, 16, 16);
        } else {
            $pdf->SetFillColor(91, 82, 229);
            $pdf->Rect(18, 15, 16, 16, 'F');
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetXY(18, 20.5);
            $mark = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $companyName), 0, 2)) ?: 'CO';
            $pdf->Cell(16, 5, $this->clean($mark), 0, 0, 'C');
        }

        $pdf->SetXY(39, 15);
        $pdf->SetFont('Arial', 'B', 15);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(100, 7, $this->clean(substr($companyName, 0, 42)), 0, 1);
        $pdf->SetX(39);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(100, 5, 'Talent Acquisition & Human Resources Department', 0, 1);

        $pdf->SetXY(134, 16);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell(58, 5, 'Ref: HR/OFFER/'.$candidate->candidate_code, 0, 1, 'R');
        $pdf->SetX(134);
        $pdf->SetFont('Arial', '', 8.5);
        $issueDate = $candidate->offer_issued_at?->format('d F Y') ?? now()->format('d F Y');
        $pdf->Cell(58, 5, 'Date: '.$issueDate, 0, 1, 'R');

        $pdf->SetDrawColor(91, 82, 229);
        $pdf->SetLineWidth(0.7);
        $pdf->Line(18, 36, 192, 36);

        // Title
        $pdf->SetY(44);
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 8, 'OFFER OF EMPLOYMENT', 0, 1, 'C');
        $pdf->Ln(4);

        // Candidate Block
        $pdf->SetFont('Arial', 'B', 10.5);
        $pdf->Cell(0, 6, $this->clean('Dear '.$candidate->name.','), 0, 1);
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->SetTextColor(52, 64, 84);
        if ($candidate->email || $candidate->phone) {
            $pdf->Cell(0, 5, $this->clean(trim(($candidate->email ?? '').'   '.($candidate->phone ?? ''))), 0, 1);
        }
        $pdf->Ln(3);

        $roleTitle = $job?->designation?->title ?? $job?->title ?? 'Team Member';
        $deptName = $job?->department?->name ?? 'Operations';
        $locName = $job?->location?->name ?? 'Head Office';
        $joining = $candidate->offered_joining_date?->format('d F Y') ?? now()->addDays(14)->format('d F Y');

        $intro = "We are pleased to offer you the position of {$roleTitle} in the {$deptName} department at {$companyName} ({$locName}). Following our interviews and evaluation, we believe your skills and experience will make a strong contribution to our organization.";
        $pdf->MultiCell(0, 5.5, $this->clean($intro));
        $pdf->Ln(4);

        // Offer Summary Table
        $base = (int) ($candidate->offered_salary_minor ?: $candidate->expected_salary_minor);
        $stipend = (int) $candidate->offered_stipend_minor;
        $totalMonthly = $base + $stipend;
        $annualGross = $totalMonthly * 12;

        $pdf->SetFillColor(244, 245, 250);
        $pdf->SetDrawColor(220, 224, 232);
        $pdf->SetLineWidth(0.3);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(174, 7.5, '  COMPENSATION & APPOINTMENT TERMS', 1, 1, 'L', true);

        $rows = [
            ['Position / Role', $roleTitle.' ('.($job?->job_code ?? '-').')'],
            ['Department & Location', $deptName.' - '.$locName],
            ['Employment Type', str_replace('_', ' ', (string) ($job?->employment_type ?? 'PERMANENT'))],
            ['Proposed Joining Date', $joining],
            ['Monthly Base Salary', 'PKR '.number_format($base / 100, 2)],
        ];
        if ($stipend > 0) {
            $rows[] = ['Monthly Stipend / Fixed Allowance', 'PKR '.number_format($stipend / 100, 2)];
        }
        $rows[] = ['Total Monthly Gross Package', 'PKR '.number_format($totalMonthly / 100, 2)];
        $rows[] = ['Annualized Fixed Compensation', 'PKR '.number_format($annualGross / 100, 2)];
        if ($candidate->offer_expiry_date) {
            $rows[] = ['Offer Valid Until', $candidate->offer_expiry_date->format('d F Y')];
        }

        foreach ($rows as [$k, $v]) {
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(66, 7, '  '.$this->clean($k), 1, 0);
            $pdf->SetFont('Arial', '', 9);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(108, 7, '  '.$this->clean($v), 1, 1);
        }

        $pdf->Ln(4);
        if ($candidate->offer_notes) {
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->Cell(0, 6, 'Additional Terms & Conditions:', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->SetTextColor(52, 64, 84);
            $pdf->MultiCell(0, 5.2, $this->clean($candidate->offer_notes));
            $pdf->Ln(3);
        }

        $closing = 'This appointment is subject to satisfactory verification of academic/employment credentials and compliance with company HR policies, including an initial 90-day probation period. Please sign below to confirm your formal acceptance of this offer.';
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->MultiCell(0, 5.2, $this->clean($closing));

        // Signature Blocks
        $pdf->Ln(14);
        $y = $pdf->GetY();
        $pdf->SetDrawColor(150, 158, 172);
        $pdf->Line(18, $y, 92, $y);
        $pdf->Line(118, $y, 192, $y);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->SetXY(18, $y + 2);
        $pdf->Cell(74, 5, 'Authorized Signatory (HR Department)', 0, 0);
        $pdf->SetXY(118, $y + 2);
        $pdf->Cell(74, 5, 'Candidate Acceptance & Date', 0, 1);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->SetXY(18, $y + 7);
        $pdf->Cell(74, 5, $this->clean($companyName), 0, 0);
        $pdf->SetXY(118, $y + 7);
        $pdf->Cell(74, 5, $this->clean($candidate->name.' ('.$candidate->candidate_code.')'), 0, 1);

        return $pdf->Output('S');
    }

    private function clean(?string $text): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', (string) ($text ?? ''));

        return $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', '', (string) $text);
    }
}
