<?php

namespace App\Services\Pdf;

use App\Models\{Project, Setting};
use FPDF;

class ProjectPdfService
{
    public function profitabilityPdf(Project $project): string
    {
        $project->loadMissing([
            'customer:id,name',
            'department:id,name',
            'manager:id,employee_code,name',
            'milestones',
            'entries.glTransaction:id,journal_number',
        ]);
        $company = Setting::company();
        $companyName = (string) ($company['company_name'] ?? 'Enterprise Organization');

        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetMargins(15, 14, 15);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->AddPage();
        $pdf->SetTitle('Project Profitability Statement - '.$project->project_code);

        $pdf->SetFont('Arial', 'B', 14);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(120, 7, $this->clean($companyName), 0, 0);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(102, 112, 133);
        $pdf->Cell(60, 7, 'Generated: '.now()->format('d M Y'), 0, 1, 'R');

        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetTextColor(91, 82, 229);
        $pdf->Cell(0, 6, $this->clean("PROJECT PROFITABILITY & COST CENTER P&L — {$project->project_code}"), 0, 1);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 6.5, $this->clean($project->name), 0, 1);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(71, 84, 103);
        $meta = sprintf(
            'Client: %s  |  Dept: %s  |  Manager: %s  |  Status: %s (%d%%)',
            $project->customer?->name ?? 'Internal',
            $project->department?->name ?? 'General',
            $project->manager?->name ?? 'Unassigned',
            $project->status,
            $project->progress_percent
        );
        $pdf->Cell(0, 5.5, $this->clean($meta), 0, 1);
        $pdf->Ln(3);

        // Financial Summary Table
        $profit = $project->actual_revenue_minor - $project->actual_cost_minor;
        $margin = $project->actual_revenue_minor > 0 ? round(($profit / $project->actual_revenue_minor) * 100, 1) : 0.0;
        $budgetVar = $project->budget_cost_minor - $project->actual_cost_minor;

        $pdf->SetFillColor(244, 245, 250);
        $pdf->SetDrawColor(218, 222, 232);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(180, 7, '  FINANCIAL SUMMARY (PKR)', 1, 1, 'L', true);

        $summaryRows = [
            ['Contract Value (Budgeted Revenue)', 'PKR '.number_format($project->contract_value_minor / 100, 2)],
            ['Approved Cost Budget', 'PKR '.number_format($project->budget_cost_minor / 100, 2)],
            ['Actual Revenue Billed (GL)', 'PKR '.number_format($project->actual_revenue_minor / 100, 2)],
            ['Actual Costs Incurred (GL)', 'PKR '.number_format($project->actual_cost_minor / 100, 2)],
            ['Budget Variance (Remaining / Overrun)', ($budgetVar >= 0 ? '+' : '').'PKR '.number_format($budgetVar / 100, 2)],
            ['Net Project Profit & Margin', ($profit >= 0 ? '+' : '').'PKR '.number_format($profit / 100, 2)." ({$margin}%)"],
        ];

        foreach ($summaryRows as [$label, $val]) {
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(110, 6.5, '  '.$label, 1, 0);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(70, 6.5, $val.'  ', 1, 1, 'R');
        }

        // Milestones Table
        $pdf->Ln(5);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(0, 6, 'Project Milestones', 0, 1);

        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetFillColor(244, 245, 250);
        $pdf->Cell(74, 6.5, 'Milestone', 1, 0, 'L', true);
        $pdf->Cell(24, 6.5, 'Due Date', 1, 0, 'L', true);
        $pdf->Cell(20, 6.5, 'Weight', 1, 0, 'R', true);
        $pdf->Cell(34, 6.5, 'Billing (PKR)', 1, 0, 'R', true);
        $pdf->Cell(28, 6.5, 'Status', 1, 1, 'C', true);

        $pdf->SetFont('Arial', '', 8);
        if ($project->milestones->isEmpty()) {
            $pdf->Cell(180, 6.5, 'No milestones recorded.', 1, 1, 'C');
        } else {
            foreach ($project->milestones as $ms) {
                $pdf->Cell(74, 6, $this->clean(substr($ms->title, 0, 42)), 1, 0);
                $pdf->Cell(24, 6, $ms->due_date?->format('Y-m-d') ?? '-', 1, 0);
                $pdf->Cell(20, 6, $ms->weight_percent.'%', 1, 0, 'R');
                $pdf->Cell(34, 6, number_format($ms->billing_amount_minor / 100, 2), 1, 0, 'R');
                $pdf->Cell(28, 6, $ms->status, 1, 1, 'C');
            }
        }

        // Cost & Revenue Ledger
        $pdf->Ln(5);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(0, 6, 'Posted Cost & Revenue Ledger (GL)', 0, 1);

        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell(22, 6.5, 'Date', 1, 0, 'L', true);
        $pdf->Cell(24, 6.5, 'Entry #', 1, 0, 'L', true);
        $pdf->Cell(22, 6.5, 'Type', 1, 0, 'C', true);
        $pdf->Cell(58, 6.5, 'Description', 1, 0, 'L', true);
        $pdf->Cell(24, 6.5, 'GL Ref', 1, 0, 'L', true);
        $pdf->Cell(30, 6.5, 'Amount (PKR)', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 7.8);
        $postedEntries = $project->entries->where('status', 'POSTED');
        if ($postedEntries->isEmpty()) {
            $pdf->Cell(180, 6.5, 'No posted cost or revenue entries yet.', 1, 1, 'C');
        } else {
            foreach ($postedEntries as $e) {
                $pdf->Cell(22, 6, $e->entry_date?->format('Y-m-d') ?? '-', 1, 0);
                $pdf->Cell(24, 6, $e->entry_number, 1, 0);
                $pdf->Cell(22, 6, $e->entry_type, 1, 0, 'C');
                $pdf->Cell(58, 6, $this->clean(substr($e->description, 0, 34)), 1, 0);
                $pdf->Cell(24, 6, $e->glTransaction?->journal_number ?? '-', 1, 0);
                $pdf->Cell(30, 6, ($e->entry_type === 'REVENUE' ? '+' : '-').number_format($e->amount_minor / 100, 2), 1, 1, 'R');
            }
        }

        return $pdf->Output('S');
    }

    private function clean(?string $text): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', (string) ($text ?? ''));

        return $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', '', (string) $text);
    }
}
