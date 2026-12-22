<?php

namespace App\Http\Controllers\Api;

use App\Domain\Accounting\Services\ProjectAccountingService;
use App\Http\Controllers\Controller;
use App\Models\{Project, ProjectEntry, ProjectMilestone};
use App\Services\Pdf\ProjectPdfService;
use App\Support\{FinancialYearRule, TenantRule};
use Illuminate\Http\{JsonResponse, Request, Response};

class ProjectController extends Controller
{
    public function __construct(
        private readonly ProjectAccountingService $service,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $data = $this->service->overview($request->only([
            'department_id',
            'customer_id',
            'project_type',
            'status',
            'project_id',
            'entry_type',
            'search',
        ]));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'project_code' => ['nullable', 'string', 'max:40', TenantRule::unique('projects', 'project_code')],
            'name' => ['required', 'string', 'max:160'],
            'project_type' => ['required', 'in:CLIENT_CONTRACT,INTERNAL_CAPEX,OPERATIONAL,REAL_ESTATE,R_AND_D'],
            'customer_id' => ['nullable', 'integer', TenantRule::exists('customers')],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'manager_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'start_date' => ['required', 'date'],
            'target_end_date' => ['nullable', 'date'],
            'contract_value' => ['nullable', 'numeric', 'min:0'],
            'budget_cost' => ['nullable', 'numeric', 'min:0'],
            'progress_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'status' => ['nullable', 'in:PLANNING,ACTIVE,ON_HOLD,COMPLETED,CANCELLED'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $project = $this->service->createProject($data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Project {$project->project_code} ({$project->name}) created.",
            'data' => $project,
        ], 201);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'project_type' => ['sometimes', 'in:CLIENT_CONTRACT,INTERNAL_CAPEX,OPERATIONAL,REAL_ESTATE,R_AND_D'],
            'customer_id' => ['nullable', 'integer', TenantRule::exists('customers')],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'manager_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'start_date' => ['sometimes', 'date'],
            'target_end_date' => ['nullable', 'date'],
            'actual_end_date' => ['nullable', 'date'],
            'contract_value' => ['nullable', 'numeric', 'min:0'],
            'budget_cost' => ['nullable', 'numeric', 'min:0'],
            'progress_percent' => ['nullable', 'integer', 'min:0', 'max:100'],
            'status' => ['sometimes', 'in:PLANNING,ACTIVE,ON_HOLD,COMPLETED,CANCELLED'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->service->updateProject($project, $data);

        return response()->json([
            'success' => true,
            'message' => "Project {$updated->project_code} updated.",
            'data' => $updated,
        ]);
    }

    public function storeMilestone(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'due_date' => ['nullable', 'date'],
            'weight_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'billing_amount' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'in:PENDING,IN_PROGRESS,COMPLETED'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $ms = $this->service->addMilestone($project, $data);

        return response()->json([
            'success' => true,
            'message' => "Milestone '{$ms->title}' added to {$project->project_code}.",
            'data' => $ms,
        ], 201);
    }

    public function updateMilestoneStatus(Request $request, ProjectMilestone $milestone): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:PENDING,IN_PROGRESS,COMPLETED'],
        ]);

        $updated = $this->service->updateMilestoneStatus($milestone, $data['status']);

        return response()->json([
            'success' => true,
            'message' => "Milestone '{$updated->title}' marked {$updated->status}.",
            'data' => $updated,
        ]);
    }

    public function billMilestone(Request $request, ProjectMilestone $milestone): JsonResponse
    {
        $data = $request->validate([
            'billing_date' => ['required', 'date', FinancialYearRule::date()],
            'amount' => ['nullable', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:ar_invoice,bank_transfer,cash'],
            'reference_no' => ['nullable', 'string', 'max:80'],
        ]);

        $entry = $this->service->billMilestone($milestone, $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Milestone billed ({$entry->entry_number}) and posted to General Ledger.",
            'data' => $entry,
        ], 201);
    }

    public function storeEntry(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'entry_type' => ['required', 'in:COST,REVENUE'],
            'category' => ['required', 'in:MATERIAL,LABOR,SUBCONTRACTOR,OVERHEAD,EQUIPMENT,MILESTONE_BILLING,RETAINER,OTHER'],
            'entry_date' => ['required', 'date', FinancialYearRule::date()],
            'description' => ['required', 'string', 'max:300'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'in:bank_transfer,cash,ar_invoice,ap_credit'],
            'supplier_id' => ['nullable', 'integer', TenantRule::exists('suppliers')],
            'employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'reference_no' => ['nullable', 'string', 'max:80'],
        ]);

        $entry = $this->service->recordEntry($project, $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Project {$entry->entry_type} ({$entry->entry_number}) posted to General Ledger.",
            'data' => $entry,
        ], 201);
    }

    public function reverseEntry(Request $request, ProjectEntry $entry): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $reversed = $this->service->reverseEntry($entry, $data['reason'], $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Project entry {$reversed->entry_number} reversed and GL entry mirrored.",
            'data' => $reversed,
        ]);
    }

    public function profitabilityPdf(Project $project, ProjectPdfService $pdf): Response
    {
        $bytes = $pdf->profitabilityPdf($project);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="project-pnl-'.$project->project_code.'.pdf"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
