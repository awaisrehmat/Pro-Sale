<?php

namespace App\Services\Pdf;

use App\Models\{HrEmployeeWarning, HrPerformanceEvaluation, Setting};
use FPDF;

class HrDisciplinePdfService
{
    public function warningLetterPdf(HrEmployeeWarning $warning): string
    {
        $warning->loadMissing(['employee.department', 'employee.designationRef', 'employee.location', 'warningReason', 'issuer']);
        $employee = $warning->employee;
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?? 'PKR'));

        $pdf = $this->makePdf($company, 'Disciplinary Warning Letter - '.$warning->warning_number);
        $this->drawLetterhead($pdf, $company, 'REF: '.$warning->warning_number, [
            'Issue Date: '.($warning->issue_date?->format('d M Y') ?? '-'),
            'Incident Date: '.($warning->incident_date?->format('d M Y') ?? '-'),
        ]);

        $stageTitle = match ($warning->warning_level) {
            'FIRST' => 'FIRST WRITTEN WARNING LETTER',
            'SECOND' => 'SECOND & STERN WARNING LETTER',
            'FINAL_TERMINATION' => 'FINAL WARNING & SHOW-CAUSE / TERMINATION NOTICE',
            default => 'OFFICIAL DISCIPLINARY WARNING LETTER',
        };

        $pdf->Ln(7);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetTextColor(185, 28, 28);
        $pdf->Cell(0, 8, $this->text($stageTitle), 0, 1, 'C');
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->Cell(0, 5, $this->text("Severity: {$warning->severity}  |  Status: {$warning->status}"), 0, 1, 'C');

        // Employee Particulars Box
        $pdf->Ln(6);
        $yBox = $pdf->GetY();
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->Rect(18, $yBox, 174, 23, 'DF');

        $pdf->SetXY(22, $yBox + 3.5);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(95, 5, $this->text($employee?->name ?? 'Employee'), 0, 0);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(71, 5, $this->text('Emp Code: '.($employee?->employee_code ?? '-')), 0, 1, 'R');

        $pdf->SetX(22);
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(71, 84, 103);
        $desig = $employee?->designationRef?->title ?? $employee?->designation ?? '-';
        $dept = $employee?->department?->name ?? '-';
        $loc = $employee?->location?->name ?? '-';
        $pdf->Cell(95, 5.5, $this->text("Designation: {$desig}"), 0, 0);
        $pdf->Cell(71, 5.5, $this->text("Department: {$dept}"), 0, 1, 'R');
        $pdf->SetX(22);
        $pdf->Cell(95, 5.5, $this->text("Location: {$loc}"), 0, 0);
        $pdf->Cell(71, 5.5, $this->text('Category: '.($warning->warningReason?->name ?? 'General Misconduct')), 0, 1, 'R');

        // Subject & Incident Body
        $pdf->Ln(9);
        $pdf->SetFont('Arial', 'B', 10.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->MultiCell(0, 6, $this->text('Subject: '.$warning->subject));

        $pdf->Ln(3);
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->MultiCell(0, 6, $this->text("Dear {$employee?->name},\n\nThis official notice is issued regarding the following disciplinary incident / policy violation recorded on ".($warning->incident_date?->format('d F Y') ?? '-').':'));

        $pdf->Ln(3);
        $pdf->SetFillColor(254, 242, 242);
        $pdf->SetDrawColor(254, 202, 202);
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->MultiCell(0, 6, $this->text($warning->description), 1, 'L', true);

        if ($warning->corrective_action) {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(0, 6, 'Required Corrective Action:', 0, 1);
            $pdf->SetFont('Arial', '', 9.5);
            $pdf->SetTextColor(30, 41, 59);
            $pdf->MultiCell(0, 5.5, $this->text($warning->corrective_action));
        }

        if ($warning->fine_minor > 0) {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(185, 28, 28);
            $pdf->Cell(0, 6, $this->text('Disciplinary Monetary Fine Imposed: '.$currency.' '.number_format($warning->fine_minor / 100, 2).' (deductible via Payroll)'), 0, 1);
        }

        if ($warning->employee_response) {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(0, 5.5, 'Employee Response / Statement:', 0, 1);
            $pdf->SetFont('Arial', 'I', 9);
            $pdf->MultiCell(0, 5.5, $this->text($warning->employee_response));
        }

        $pdf->Ln(6);
        $pdf->SetFont('Arial', '', 9.5);
        $pdf->SetTextColor(71, 84, 103);
        $pdf->MultiCell(0, 5.5, $this->text('A copy of this letter has been placed in your official personnel file. Any repetition or failure to demonstrate immediate improvement will lead to further disciplinary escalation up to termination of employment.'));

        $this->drawSignatures($pdf, $warning->issuer?->name ?? 'Human Resources', $employee?->name ?? 'Employee');

        return $pdf->Output('S');
    }

    public function appraisalReportPdf(HrPerformanceEvaluation $eval): string
    {
        $eval->loadMissing(['employee.department', 'employee.designationRef', 'template', 'reviewer']);
        $employee = $eval->employee;
        $company = Setting::company();

        $pdf = $this->makePdf($company, 'Performance Appraisal - '.$eval->evaluation_number);
        $this->drawLetterhead($pdf, $company, 'REF: '.$eval->evaluation_number, [
            'Cycle: '.$eval->cycle_label,
            'Date: '.($eval->evaluation_date?->format('d M Y') ?? '-'),
        ]);

        $pdf->Ln(7);
        $pdf->SetFont('Arial', 'B', 13);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 8, 'EMPLOYEE PERFORMANCE EVALUATION SCORECARD', 0, 1, 'C');
        $gradeLabel = str_replace('_', ' ', (string) $eval->grade);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(0, 5.5, $this->text("Overall Score: ".number_format((float) $eval->overall_score_percent, 2)."%  |  Grade: {$gradeLabel}  |  Status: {$eval->status}"), 0, 1, 'C');

        // Employee & Period Summary Box
        $pdf->Ln(6);
        $yBox = $pdf->GetY();
        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetDrawColor(226, 232, 240);
        $pdf->Rect(18, $yBox, 174, 23, 'DF');

        $pdf->SetXY(22, $yBox + 3.5);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(95, 5, $this->text(($employee?->name ?? '-').' ('.($employee?->employee_code ?? '-').')'), 0, 0);
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(71, 5, $this->text('Review Type: '.$eval->review_type), 0, 1, 'R');

        $pdf->SetX(22);
        $pdf->SetTextColor(71, 84, 103);
        $desig = $employee?->designationRef?->title ?? $employee?->designation ?? '-';
        $dept = $employee?->department?->name ?? '-';
        $pdf->Cell(95, 5.5, $this->text("Role: {$desig} ({$dept})"), 0, 0);
        $periodStr = ($eval->period_from?->format('d M Y') ?? '-').' to '.($eval->period_to?->format('d M Y') ?? '-');
        $pdf->Cell(71, 5.5, $this->text("Period: {$periodStr}"), 0, 1, 'R');

        $pdf->SetX(22);
        $pdf->Cell(95, 5.5, $this->text('Evaluator: '.($eval->reviewer?->name ?? 'HR / Management')), 0, 0);
        $pdf->Cell(71, 5.5, $this->text('Recommendation: '.str_replace('_', ' ', (string) $eval->recommended_action)), 0, 1, 'R');

        // Criteria Table
        $pdf->Ln(9);
        $pdf->SetFillColor(91, 82, 229);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->Cell(36, 8, ' Category', 1, 0, 'L', true);
        $pdf->Cell(66, 8, ' KPI / Competency Criterion', 1, 0, 'L', true);
        $pdf->Cell(22, 8, 'Weight %', 1, 0, 'R', true);
        $pdf->Cell(24, 8, 'Rating', 1, 0, 'R', true);
        $pdf->Cell(26, 8, 'Weighted %', 1, 1, 'R', true);

        $pdf->SetTextColor(30, 41, 59);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetDrawColor(226, 232, 240);
        foreach ((array) $eval->scores_json as $idx => $row) {
            $fill = $idx % 2 === 1;
            $pdf->SetFillColor(248, 250, 252);
            $pdf->Cell(36, 7.5, ' '.$this->text(substr((string) ($row['category'] ?? ''), 0, 22)), 1, 0, 'L', $fill);
            $pdf->Cell(66, 7.5, ' '.$this->text(substr((string) ($row['title'] ?? ''), 0, 42)), 1, 0, 'L', $fill);
            $pdf->Cell(22, 7.5, number_format((float) ($row['weight'] ?? 0), 1).'% ', 1, 0, 'R', $fill);
            $pdf->Cell(24, 7.5, ($row['score'] ?? 0).' / '.($row['max_score'] ?? 5).' ', 1, 0, 'R', $fill);
            $pdf->Cell(26, 7.5, number_format((float) ($row['weighted_percent'] ?? 0), 2).'% ', 1, 1, 'R', $fill);
        }

        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(148, 8.5, '  FINAL WEIGHTED PERFORMANCE SCORE', 1, 0, 'L', true);
        $pdf->Cell(26, 8.5, number_format((float) $eval->overall_score_percent, 2).'% ', 1, 1, 'R', true);

        foreach ([
            'Key Strengths & Achievements' => $eval->strengths,
            'Areas for Improvement & Development' => $eval->improvements,
            'Evaluator / Manager Remarks' => $eval->reviewer_comments,
            'Employee Acknowledgement Comments' => $eval->employee_comments,
        ] as $heading => $body) {
            if (! $body) {
                continue;
            }
            $pdf->Ln(4);
            $pdf->SetFont('Arial', 'B', 9.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(0, 5.5, $heading.':', 0, 1);
            $pdf->SetFont('Arial', '', 9);
            $pdf->SetTextColor(51, 65, 85);
            $pdf->MultiCell(0, 5.5, $this->text($body));
        }

        $this->drawSignatures($pdf, $eval->reviewer?->name ?? 'Evaluator / HR', $employee?->name ?? 'Employee');

        return $pdf->Output('S');
    }

    protected function makePdf(array $company, string $title): FPDF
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
                $this->Cell(0, 5, $this->companyFooter.'  |  Confidential HR Record', 0, 0, 'C');
            }
        };

        $footerParts = array_filter([$company['company_address'] ?? null, $company['company_phone'] ?? null, $company['company_email'] ?? null]);
        $pdf->companyFooter = $this->text(substr(implode('  |  ', $footerParts), 0, 110) ?: ($company['company_name'] ?? 'Human Resources'));
        $pdf->SetMargins(18, 16, 18);
        $pdf->SetAutoPageBreak(true, 22);
        $pdf->AddPage();
        $pdf->SetTitle($this->text($title));

        return $pdf;
    }

    protected function drawLetterhead(FPDF $pdf, array $company, string $refLine, array $metaLines): void
    {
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
        $pdf->Cell(95, 7, $this->text($company['company_name'] ?? 'Enterprise ERP'), 0, 1);
        $pdf->SetX(39);
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(95, 5, $this->text($company['company_tagline'] ?? 'Human Resources Department'), 0, 1);

        $pdf->SetXY(136, 15);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(56, 5, $this->text($refLine), 0, 1, 'R');
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        foreach ($metaLines as $line) {
            $pdf->SetX(136);
            $pdf->Cell(56, 5, $this->text($line), 0, 1, 'R');
        }

        $pdf->SetY(35);
        $pdf->SetDrawColor(91, 82, 229);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, $pdf->GetY(), 192, $pdf->GetY());
        $pdf->SetLineWidth(0.2);
    }

    protected function drawSignatures(FPDF $pdf, string $leftSigner, string $rightSigner): void
    {
        $pdf->Ln(16);
        $y = $pdf->GetY();
        if ($y > 250) {
            $pdf->AddPage();
            $y = $pdf->GetY() + 14;
        }
        $pdf->SetDrawColor(148, 163, 184);
        $pdf->Line(18, $y, 82, $y);
        $pdf->Line(128, $y, 192, $y);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->SetXY(18, $y + 2);
        $pdf->Cell(64, 5, 'Authorized HR / Evaluator', 0, 0, 'L');
        $pdf->SetXY(128, $y + 2);
        $pdf->Cell(64, 5, 'Employee Acknowledgement', 0, 1, 'L');

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetX(18);
        $pdf->Cell(64, 4.5, $this->text($leftSigner), 0, 0, 'L');
        $pdf->SetX(128);
        $pdf->Cell(64, 4.5, $this->text($rightSigner), 0, 1, 'L');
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
