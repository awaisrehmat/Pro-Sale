<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\BankReconciliationService;
use App\Http\Controllers\Controller;
use App\Models\BankReconciliation;
use App\Services\Pdf\FinancialStatementPdfService;
use App\Support\TenantRule;
use Illuminate\Http\{JsonResponse, Request, Response};

class BankReconciliationController extends Controller
{
    public function __construct(
        private readonly BankReconciliationService $reconciliations,
        private readonly FinancialStatementPdfService $pdfs,
    ) {}

    public function accounts(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->reconciliations->accounts(),
        ]);
    }

    public function workspace(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', TenantRule::exists('chart_of_accounts')],
            'statement_date' => ['required', 'date'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->reconciliations->workspace((int) $validated['account_id'], $validated['statement_date']),
        ]);
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['required', 'integer', TenantRule::exists('chart_of_accounts')],
            'statement_date' => ['required', 'date'],
            'statement_closing' => ['required', 'numeric'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'cleared_entry_ids' => ['present', 'array'],
            'cleared_entry_ids.*' => ['integer'],
        ]);

        $draft = $this->reconciliations->saveDraft($validated, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Reconciliation draft {$draft->reconciliation_number} saved.",
            'data' => $draft,
        ]);
    }

    public function finalize(Request $request, BankReconciliation $bankReconciliation): JsonResponse
    {
        $final = $this->reconciliations->finalize($bankReconciliation, $request->user()->id, $request->ip());

        return response()->json([
            'success' => true,
            'message' => "Bank reconciliation {$final->reconciliation_number} finalized.",
            'data' => $final,
        ]);
    }

    public function pdf(BankReconciliation $bankReconciliation): Response
    {
        $bytes = $this->pdfs->bankReconciliationPdf($bankReconciliation);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="bank-recon-'.$bankReconciliation->reconciliation_number.'.pdf"',
        ]);
    }
}
