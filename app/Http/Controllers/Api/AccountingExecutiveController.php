<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\{AccountingExecutiveService, ChartOfAccountsService, FinancialStatementService};
use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Services\Pdf\FinancialStatementPdfService;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Validation\ValidationException;

class AccountingExecutiveController extends Controller
{
    public function __construct(
        private readonly AccountingExecutiveService $executive,
        private readonly FinancialStatementService $statements,
        private readonly ChartOfAccountsService $coa,
        private readonly FinancialStatementPdfService $pdfs,
    ) {}

    public function dashboard(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->executive->dashboard(),
        ]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->executive->cashFlowStatement($data['date_from'], $data['date_to']),
        ]);
    }

    public function statementPdf(Request $request, string $type): Response
    {
        [$payload, $bytes] = $this->resolveStatementPayload($request, $type, true);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$type.'-'.now()->format('Y-m-d').'.pdf"',
        ]);
    }

    public function statementCsv(Request $request, string $type): Response
    {
        [$payload] = $this->resolveStatementPayload($request, $type, false);
        $csv = $this->executive->statementToCsv($type, $payload);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$type.'-'.now()->format('Y-m-d').'.csv"',
        ]);
    }

    public function journalVoucherPdf(Transaction $transaction): Response
    {
        $bytes = $this->pdfs->journalVoucherPdf($transaction);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="journal-'.$transaction->journal_number.'.pdf"',
        ]);
    }

    public function subledgerSummary(string $controlKey): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->executive->subledgerSummary($controlKey),
        ]);
    }

    public function subledgerPartyEntries(Request $request, string $controlKey, int $partyId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->executive->subledgerPartyEntries(
                $controlKey,
                $partyId,
                $request->query('date_from'),
                $request->query('date_to'),
            ),
        ]);
    }

    private function resolveStatementPayload(Request $request, string $type, bool $renderPdf): array
    {
        $this->coa->ensureSeededForActiveCompany();
        $from = $request->query('date_from') ?: now()->startOfYear()->toDateString();
        $to = $request->query('date_to') ?: now()->toDateString();
        $asOf = $request->query('as_of') ?: $to;

        return match ($type) {
            'trial-balance' => (function () use ($request, $renderPdf) {
                $tb = $this->statements->trialBalance(
                    $request->query('date_from'),
                    $request->query('date_to'),
                    $request->filled('fiscal_period_id') ? $request->integer('fiscal_period_id') : null,
                );

                return [$tb, $renderPdf ? $this->pdfs->trialBalancePdf($tb) : null];
            })(),
            'income-statement' => (function () use ($from, $to, $renderPdf) {
                $is = $this->statements->incomeStatement($from, $to);

                return [$is, $renderPdf ? $this->pdfs->incomeStatementPdf($is) : null];
            })(),
            'balance-sheet' => (function () use ($asOf, $renderPdf) {
                $bs = $this->statements->balanceSheet($asOf);

                return [$bs, $renderPdf ? $this->pdfs->balanceSheetPdf($bs) : null];
            })(),
            'cash-flow' => (function () use ($from, $to, $renderPdf) {
                $cf = $this->executive->cashFlowStatement($from, $to);

                return [$cf, $renderPdf ? $this->pdfs->cashFlowPdf($cf) : null];
            })(),
            default => throw ValidationException::withMessages(['type' => "Unsupported financial statement type: {$type}."]),
        };
    }
}
