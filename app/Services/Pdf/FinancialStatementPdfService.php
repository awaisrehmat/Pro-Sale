<?php

namespace App\Services\Pdf;

use App\Models\{BankReconciliation, Setting, Transaction};
use FPDF;

class FinancialStatementPdfService
{
    public function trialBalancePdf(array $tb): string
    {
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));
        $periodLabel = trim(($tb['period']['from'] ?? 'Inception').' to '.($tb['period']['to'] ?? now()->toDateString()));

        $pdf = $this->makePdf($company, 'Trial Balance');
        $this->renderHeader($pdf, $company, 'STATUTORY TRIAL BALANCE', 'Period: '.$periodLabel, 'Currency: '.$currency);

        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(26, 7, ' Code', 1, 0, 'L', true);
        $pdf->Cell(72, 7, ' Account Title', 1, 0, 'L', true);
        $pdf->Cell(22, 7, ' Class', 1, 0, 'C', true);
        $pdf->Cell(27, 7, ' Debit', 1, 0, 'R', true);
        $pdf->Cell(27, 7, ' Credit', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($tb['rows'] as $row) {
            $pdf->Cell(26, 6.2, ' '.$this->text($row['account_code']), 1, 0, 'L');
            $pdf->Cell(72, 6.2, ' '.$this->text($this->shorten($row['name'], 38)), 1, 0, 'L');
            $pdf->Cell(22, 6.2, $this->text($row['account_class']), 1, 0, 'C');
            $pdf->Cell(27, 6.2, number_format($row['debit_minor'] / 100, 2).' ', 1, 0, 'R');
            $pdf->Cell(27, 6.2, number_format($row['credit_minor'] / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(120, 8, '  TOTAL TRIAL BALANCE ('.($tb['summary']['is_balanced'] ? 'BALANCED' : 'UNBALANCED').')', 1, 0, 'L', true);
        $pdf->Cell(27, 8, number_format($tb['summary']['total_debit_minor'] / 100, 2).' ', 1, 0, 'R', true);
        $pdf->Cell(27, 8, number_format($tb['summary']['total_credit_minor'] / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Prepared By (Accounts)', 'Chief Accountant', 'CFO / Director');

        return $pdf->Output('S');
    }

    public function incomeStatementPdf(array $is): string
    {
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));
        $periodLabel = ($is['period']['from'] ?? '').' to '.($is['period']['to'] ?? '');

        $pdf = $this->makePdf($company, 'Income Statement');
        $this->renderHeader($pdf, $company, 'STATEMENT OF PROFIT OR LOSS (P&L)', 'Period: '.$periodLabel, 'Currency: '.$currency);

        $this->renderStatementSection($pdf, 'REVENUE', $is['revenue_accounts'], $is['summary']['revenue_minor'], $currency);
        $this->renderStatementSection($pdf, 'COST OF GOODS SOLD (COGS)', $is['cogs_accounts'], $is['summary']['cogs_minor'], $currency);

        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(134, 7.5, '  GROSS PROFIT', 1, 0, 'L', true);
        $pdf->Cell(40, 7.5, $currency.' '.number_format($is['summary']['gross_profit_minor'] / 100, 2).' ', 1, 1, 'R', true);
        $pdf->Ln(3);

        $this->renderStatementSection($pdf, 'OPERATING EXPENSES', $is['expense_accounts'], $is['summary']['operating_expenses_minor'], $currency);

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(134, 8.5, '  NET PROFIT / (LOSS) FOR THE PERIOD', 1, 0, 'L', true);
        $pdf->Cell(40, 8.5, $currency.' '.number_format($is['summary']['net_profit_minor'] / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Prepared By (Accounts)', 'Chief Accountant', 'Managing Director');

        return $pdf->Output('S');
    }

    public function balanceSheetPdf(array $bs): string
    {
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Balance Sheet');
        $this->renderHeader($pdf, $company, 'STATEMENT OF FINANCIAL POSITION (BALANCE SHEET)', 'As Of: '.($bs['as_of'] ?? now()->toDateString()), 'Currency: '.$currency);

        $this->renderStatementSection($pdf, 'ASSETS', $bs['assets'], $bs['summary']['total_assets_minor'], $currency);
        $this->renderStatementSection($pdf, 'LIABILITIES', $bs['liabilities'], $bs['summary']['total_liabilities_minor'], $currency);

        $equityRows = collect($bs['equity'])->all();
        $equityRows[] = [
            'account_code' => 'CURRENT',
            'name' => 'Current Period Retained Earnings',
            'net_minor' => $bs['summary']['current_earnings_minor'],
        ];
        $this->renderStatementSection(
            $pdf,
            'EQUITY & RETAINED EARNINGS',
            $equityRows,
            $bs['summary']['total_equity_minor'] + $bs['summary']['current_earnings_minor'],
            $currency
        );

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(134, 8.5, '  TOTAL LIABILITIES & EQUITY ('.($bs['summary']['is_balanced'] ? 'BALANCED' : 'CHECK').')', 1, 0, 'L', true);
        $pdf->Cell(40, 8.5, $currency.' '.number_format($bs['summary']['total_liabilities_and_equity_minor'] / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Prepared By (Accounts)', 'External / Internal Audit', 'CFO / Director');

        return $pdf->Output('S');
    }

    public function cashFlowPdf(array $cf): string
    {
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));
        $periodLabel = ($cf['period']['from'] ?? '').' to '.($cf['period']['to'] ?? '');

        $pdf = $this->makePdf($company, 'Cash Flow Statement');
        $this->renderHeader($pdf, $company, 'STATEMENT OF CASH FLOWS (DIRECT METHOD)', 'Period: '.$periodLabel, 'Currency: '.$currency);

        foreach ([
            ['OPERATING ACTIVITIES', $cf['operating'], $cf['summary']['operating_net_minor']],
            ['INVESTING ACTIVITIES', $cf['investing'], $cf['summary']['investing_net_minor']],
            ['FINANCING ACTIVITIES', $cf['financing'], $cf['summary']['financing_net_minor']],
        ] as [$title, $rows, $net]) {
            $pdf->SetFillColor(241, 245, 249);
            $pdf->SetTextColor(15, 23, 42);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(174, 7, '  '.$title, 1, 1, 'L', true);

            $pdf->SetFont('Arial', '', 8.5);
            if (empty($rows)) {
                $pdf->SetTextColor(100, 116, 139);
                $pdf->Cell(174, 6.2, '  No cash movements recorded in this section.', 1, 1, 'L');
            } else {
                $pdf->SetTextColor(30, 36, 51);
                foreach ($rows as $r) {
                    $pdf->Cell(134, 6.2, '  '.$this->text($r['label']), 1, 0, 'L');
                    $pdf->Cell(40, 6.2, $currency.' '.number_format($r['net_minor'] / 100, 2).' ', 1, 1, 'R');
                }
            }
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->Cell(134, 6.8, '  Net Cash from '.$title, 1, 0, 'L');
            $pdf->Cell(40, 6.8, $currency.' '.number_format($net / 100, 2).' ', 1, 1, 'R');
            $pdf->Ln(3);
        }

        $pdf->SetFillColor(248, 250, 252);
        $pdf->SetTextColor(30, 36, 51);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(134, 7, '  Opening Cash & Bank Balance', 1, 0, 'L', true);
        $pdf->Cell(40, 7, $currency.' '.number_format($cf['summary']['opening_cash_minor'] / 100, 2).' ', 1, 1, 'R', true);
        $pdf->Cell(134, 7, '  Net Increase / (Decrease) in Cash', 1, 0, 'L', true);
        $pdf->Cell(40, 7, $currency.' '.number_format($cf['summary']['net_change_minor'] / 100, 2).' ', 1, 1, 'R', true);

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(134, 8.5, '  CLOSING CASH & BANK BALANCE', 1, 0, 'L', true);
        $pdf->Cell(40, 8.5, $currency.' '.number_format($cf['summary']['closing_cash_minor'] / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Treasury / Accounts', 'Finance Controller', 'CFO / Director');

        return $pdf->Output('S');
    }

    public function journalVoucherPdf(Transaction $tx): string
    {
        $tx->loadMissing(['entries.account:id,account_code,name', 'creator:id,name', 'fiscalPeriod']);
        $company = Setting::company();
        $currency = strtoupper((string) ($tx->currency_code ?: ($company['currency'] ?: 'PKR')));

        $pdf = $this->makePdf($company, 'Journal Voucher - '.$tx->journal_number);
        $this->renderHeader(
            $pdf,
            $company,
            'GENERAL LEDGER JOURNAL VOUCHER',
            'Voucher #: '.$tx->journal_number,
            'Posting Date: '.($tx->posting_date?->format('d M Y') ?? 'N/A')
        );

        $pdf->SetDrawColor(224, 228, 236);
        $metaRows = [
            ['Event Type', (string) $tx->event_type, 'Channel', (string) ($tx->posting_channel->value ?? $tx->posting_channel)],
            ['Prepared By', $tx->creator?->name ?? 'System', 'Fiscal Period', $tx->fiscalPeriod ? sprintf('%04d-%02d (%s)', $tx->fiscalPeriod->year, $tx->fiscalPeriod->month, $tx->fiscalPeriod->status->value ?? $tx->fiscalPeriod->status) : '-'],
            ['Narration', (string) ($tx->description ?: '-'), 'Entry Hash', substr((string) $tx->entry_hash, 0, 18).'...'],
        ];
        foreach ($metaRows as [$l1, $v1, $l2, $v2]) {
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(32, 7, ' '.$this->text($l1), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(57, 7, ' '.$this->text($this->shorten($v1, 32)), 1, 0, 'L', true);
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(32, 7, ' '.$this->text($l2), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(53, 7, ' '.$this->text($this->shorten($v2, 30)), 1, 1, 'L', true);
        }

        $pdf->Ln(6);
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(24, 7, ' Code', 1, 0, 'L', true);
        $pdf->Cell(54, 7, ' Account', 1, 0, 'L', true);
        $pdf->Cell(42, 7, ' Line Memo', 1, 0, 'L', true);
        $pdf->Cell(27, 7, ' Debit', 1, 0, 'R', true);
        $pdf->Cell(27, 7, ' Credit', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($tx->entries as $entry) {
            $pdf->Cell(24, 6.4, ' '.$this->text((string) ($entry->account?->account_code ?? '-')), 1, 0, 'L');
            $pdf->Cell(54, 6.4, ' '.$this->text($this->shorten((string) ($entry->account?->name ?? '-'), 28)), 1, 0, 'L');
            $pdf->Cell(42, 6.4, ' '.$this->text($this->shorten((string) ($entry->memo ?? '-'), 22)), 1, 0, 'L');
            $pdf->Cell(27, 6.4, $entry->debit_minor > 0 ? number_format($entry->debit_minor / 100, 2).' ' : '- ', 1, 0, 'R');
            $pdf->Cell(27, 6.4, $entry->credit_minor > 0 ? number_format($entry->credit_minor / 100, 2).' ' : '- ', 1, 1, 'R');
        }

        $pdf->SetFillColor(30, 41, 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(120, 8, '  VOUCHER TOTAL ('.$currency.')', 1, 0, 'L', true);
        $pdf->Cell(27, 8, number_format($tx->total_debit_minor / 100, 2).' ', 1, 0, 'R', true);
        $pdf->Cell(27, 8, number_format($tx->total_credit_minor / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Prepared By', 'Verified By (Audit)', 'Approved By (CFO)');

        return $pdf->Output('S');
    }

    public function bankReconciliationPdf(BankReconciliation $rec): string
    {
        $rec->loadMissing(['account:id,account_code,name', 'creator:id,name', 'finalizer:id,name', 'items.ledgerEntry.transaction:id,journal_number,description']);
        $company = Setting::company();
        $currency = strtoupper((string) ($company['currency'] ?: 'PKR'));

        $pdf = $this->makePdf($company, 'Bank Reconciliation - '.$rec->reconciliation_number);
        $this->renderHeader(
            $pdf,
            $company,
            'BANK & CASH RECONCILIATION STATEMENT',
            'Ref #: '.$rec->reconciliation_number,
            'Statement Date: '.($rec->statement_date?->format('d M Y') ?? 'N/A')
        );

        $pdf->SetDrawColor(224, 228, 236);
        $metaRows = [
            ['Bank / Cash Account', ($rec->account?->account_code ?? '').' - '.($rec->account?->name ?? 'Account'), 'Status', $rec->status],
            ['Prepared By', $rec->creator?->name ?? 'System', 'Finalized By', $rec->finalizer?->name ?? 'Pending'],
        ];
        foreach ($metaRows as [$l1, $v1, $l2, $v2]) {
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l1), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(55, 7, ' '.$this->text($this->shorten($v1, 30)), 1, 0, 'L', true);
            $pdf->SetFillColor(247, 249, 252);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->SetTextColor(71, 84, 103);
            $pdf->Cell(34, 7, ' '.$this->text($l2), 1, 0, 'L', true);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetFont('Arial', '', 8.5);
            $pdf->SetTextColor(16, 24, 40);
            $pdf->Cell(51, 7, ' '.$this->text($this->shorten($v2, 28)), 1, 1, 'L', true);
        }

        $pdf->Ln(6);
        $bridgeRows = [
            ['GL Book Balance as of Statement Date', $rec->book_balance_minor],
            ['Less: Unpresented Deposits (In Transit)', -$rec->unreconciled_deposits_minor],
            ['Add: Unpresented Cheques / Payments', $rec->unreconciled_payments_minor],
            ['Reconciled Cleared GL Balance', $rec->cleared_balance_minor],
            ['External Bank Statement Closing Balance', $rec->statement_closing_minor],
        ];
        $pdf->SetFillColor(238, 242, 255);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(49, 46, 129);
        $pdf->Cell(134, 7, '  Reconciliation Bridge Summary', 1, 0, 'L', true);
        $pdf->Cell(40, 7, ' Amount ('.$currency.') ', 1, 1, 'R', true);

        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(30, 36, 51);
        foreach ($bridgeRows as [$label, $minor]) {
            $pdf->Cell(134, 6.8, '  '.$this->text($label), 1, 0, 'L');
            $pdf->Cell(40, 6.8, number_format($minor / 100, 2).' ', 1, 1, 'R');
        }

        $pdf->SetFillColor($rec->difference_minor === 0 ? 6 : 153, $rec->difference_minor === 0 ? 95 : 27, $rec->difference_minor === 0 ? 70 : 27);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->Cell(134, 8, '  RECONCILIATION DIFFERENCE', 1, 0, 'L', true);
        $pdf->Cell(40, 8, $currency.' '.number_format($rec->difference_minor / 100, 2).' ', 1, 1, 'R', true);

        $this->renderSignatures($pdf, 'Prepared By (Treasury)', 'Checked By (Accounts)', 'Approved By (CFO)');

        return $pdf->Output('S');
    }

    private function renderStatementSection(FPDF $pdf, string $heading, iterable $rows, int $totalMinor, string $currency): void
    {
        $pdf->SetFillColor(241, 245, 249);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->Cell(174, 7, '  '.$heading, 1, 1, 'L', true);

        $pdf->SetFont('Arial', '', 8.5);
        $count = 0;
        foreach ($rows as $r) {
            $count++;
            $pdf->SetTextColor(30, 36, 51);
            $pdf->Cell(28, 6.2, ' '.$this->text((string) $r['account_code']), 1, 0, 'L');
            $pdf->Cell(106, 6.2, ' '.$this->text($this->shorten((string) $r['name'], 56)), 1, 0, 'L');
            $pdf->Cell(40, 6.2, $currency.' '.number_format(((int) $r['net_minor']) / 100, 2).' ', 1, 1, 'R');
        }
        if ($count === 0) {
            $pdf->SetTextColor(100, 116, 139);
            $pdf->Cell(174, 6.2, '  No activity in this section.', 1, 1, 'L');
        }

        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell(134, 6.8, '  Total '.$heading, 1, 0, 'L');
        $pdf->Cell(40, 6.8, $currency.' '.number_format($totalMinor / 100, 2).' ', 1, 1, 'R');
        $pdf->Ln(3);
    }

    private function renderSignatures(FPDF $pdf, string $left, string $center, string $right): void
    {
        $pdf->Ln(16);
        $y = $pdf->GetY();
        $pdf->SetDrawColor(148, 163, 184);
        $pdf->Line(18, $y, 68, $y);
        $pdf->Line(83, $y, 133, $y);
        $pdf->Line(145, $y, 192, $y);
        $pdf->Ln(2);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(16, 24, 40);
        $pdf->Cell(50, 4.5, $this->text($left), 0, 0, 'L');
        $pdf->SetX(83);
        $pdf->Cell(50, 4.5, $this->text($center), 0, 0, 'C');
        $pdf->SetX(145);
        $pdf->Cell(47, 4.5, $this->text($right), 0, 1, 'R');
    }

    private function makePdf(array $company, string $title): FPDF
    {
        $pdf = new class('P') extends FPDF {
            public string $companyFooter = '';

            public function Footer(): void
            {
                $this->SetY(-14);
                $this->SetDrawColor(220, 224, 230);
                $this->Line(18, $this->GetY(), $this->GetPageWidth() - 18, $this->GetY());
                $this->SetY(-11);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(130, 138, 152);
                $this->Cell(0, 5, $this->companyFooter.'  |  Statutory Double-Entry Financial Statement', 0, 0, 'C');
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

    private function renderHeader(FPDF $pdf, array $company, string $docTitle, string $right1, string $right2): void
    {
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

        $pdf->SetXY(126, 14.5);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetTextColor(52, 64, 84);
        $pdf->Cell(66, 5, $this->text($right1), 0, 1, 'R');
        $pdf->SetX(126);
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(66, 5, $this->text($right2), 0, 1, 'R');

        $pdf->SetDrawColor(16, 24, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line(18, 33, 192, 33);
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
