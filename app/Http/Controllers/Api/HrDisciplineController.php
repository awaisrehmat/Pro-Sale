<?php

namespace App\Http\Controllers\Api;

use App\Domain\Hr\Services\DisciplineAndEvaluationService;
use App\Http\Controllers\Controller;
use App\Models\{Employee, HrEmployeeWarning, HrEvaluationTemplate, HrPerformanceEvaluation};
use App\Services\Pdf\HrDisciplinePdfService;
use App\Support\TenantRule;
use Illuminate\Http\{JsonResponse, Request, Response};

class HrDisciplineController extends Controller
{
    public function __construct(
        protected DisciplineAndEvaluationService $service,
        protected HrDisciplinePdfService $pdfService,
    ) {}

    // =========================================================================
    // Disciplinary Warnings
    // =========================================================================
    public function warnings(Request $request): JsonResponse
    {
        $query = HrEmployeeWarning::with([
            'employee:id,employee_code,name,department_id,designation_id,designation,photo_path,status',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'warningReason:id,name,severity',
            'issuer:id,name',
        ])
            ->orderByDesc('issue_date')
            ->orderByDesc('id');

        if ($request->filled('department_id')) {
            $deptId = $request->integer('department_id');
            $query->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($request->filled('designation_id')) {
            $desigId = $request->integer('designation_id');
            $query->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('warning_level')) {
            $query->where('warning_level', $request->string('warning_level')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        } else {
            // Include all by default so KPI breakdown works smoothly
        }
        if ($request->filled('search')) {
            $term = '%'.trim((string) $request->input('search')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->where('warning_number', 'like', $term)
                    ->orWhere('subject', 'like', $term)
                    ->orWhereHas('employee', fn ($e) => $e->where('name', 'like', $term)->orWhere('employee_code', 'like', $term));
            });
        }

        $stats = HrEmployeeWarning::selectRaw("
            COUNT(*) as total_count,
            COALESCE(SUM(CASE WHEN warning_level = 'FIRST' AND status != 'REVOKED' THEN 1 ELSE 0 END), 0) as first_count,
            COALESCE(SUM(CASE WHEN warning_level = 'SECOND' AND status != 'REVOKED' THEN 1 ELSE 0 END), 0) as second_count,
            COALESCE(SUM(CASE WHEN warning_level = 'FINAL_TERMINATION' AND status != 'REVOKED' THEN 1 ELSE 0 END), 0) as final_count,
            COALESCE(SUM(CASE WHEN status = 'ACKNOWLEDGED' THEN 1 ELSE 0 END), 0) as acknowledged_count
        ")->first();

        return $this->ok([
            'summary' => [
                'total_count' => (int) ($stats->total_count ?? 0),
                'first_count' => (int) ($stats->first_count ?? 0),
                'second_count' => (int) ($stats->second_count ?? 0),
                'final_count' => (int) ($stats->final_count ?? 0),
                'acknowledged_count' => (int) ($stats->acknowledged_count ?? 0),
            ],
            'data' => $query->limit(250)->get(),
        ]);
    }

    public function escalationPreview(Employee $employee): JsonResponse
    {
        return $this->ok($this->service->escalationPreview($employee->id));
    }

    public function storeWarning(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'warning_reason_id' => ['nullable', 'integer', TenantRule::exists('hr_warning_reasons')],
            'override_level' => ['sometimes', 'boolean'],
            'warning_level' => ['nullable', 'in:FIRST,SECOND,FINAL_TERMINATION'],
            'severity' => ['nullable', 'in:MINOR,MODERATE,MAJOR'],
            'subject' => ['required', 'string', 'max:180'],
            'incident_date' => ['nullable', 'date'],
            'issue_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:3000'],
            'corrective_action' => ['nullable', 'string', 'max:1500'],
            'fine' => ['nullable', 'numeric', 'min:0'],
            'terminate_employee' => ['sometimes', 'boolean'],
        ]);

        $employee = Employee::findOrFail($data['employee_id']);
        $warning = $this->service->issueWarning($employee, $data, $request->user()?->id);

        return $this->ok($warning, "Warning {$warning->warning_number} ({$warning->warning_level}) issued to {$employee->name}.", 201);
    }

    public function acknowledgeWarning(Request $request, HrEmployeeWarning $warning): JsonResponse
    {
        $data = $request->validate(['employee_response' => ['nullable', 'string', 'max:2000']]);
        $updated = $this->service->acknowledgeWarning($warning, $data['employee_response'] ?? null);

        return $this->ok($updated, "Warning {$updated->warning_number} acknowledged.");
    }

    public function revokeWarning(Request $request, HrEmployeeWarning $warning): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $updated = $this->service->revokeWarning($warning, $data['reason']);

        return $this->ok($updated, "Warning {$updated->warning_number} revoked.");
    }

    public function warningLetterPdf(HrEmployeeWarning $warning): Response
    {
        $pdf = $this->pdfService->warningLetterPdf($warning);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="warning-'.$warning->warning_number.'.pdf"',
        ]);
    }

    // =========================================================================
    // KPI Evaluation Templates & Performance Appraisals
    // =========================================================================
    public function templates(): JsonResponse
    {
        $templates = HrEvaluationTemplate::with('department:id,code,name')
            ->withCount('evaluations')
            ->orderBy('name')
            ->get();

        return $this->ok($templates);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_evaluation_templates', 'code')],
            'name' => ['required', 'string', 'max:150'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'criteria' => ['required', 'array', 'min:1'],
            'criteria.*.category' => ['nullable', 'string', 'max:80'],
            'criteria.*.title' => ['required', 'string', 'max:150'],
            'criteria.*.description' => ['nullable', 'string', 'max:300'],
            'criteria.*.weight' => ['required', 'numeric', 'gt:0', 'max:100'],
            'criteria.*.max_score' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $tpl = $this->service->saveTemplate($data, $request->user()?->id);

        return $this->ok($tpl, "Evaluation template {$tpl->name} saved.", 201);
    }

    public function updateTemplate(Request $request, HrEvaluationTemplate $template): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', TenantRule::unique('hr_evaluation_templates', 'code')->ignore($template->id)],
            'name' => ['required', 'string', 'max:150'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'criteria' => ['required', 'array', 'min:1'],
            'criteria.*.category' => ['nullable', 'string', 'max:80'],
            'criteria.*.title' => ['required', 'string', 'max:150'],
            'criteria.*.description' => ['nullable', 'string', 'max:300'],
            'criteria.*.weight' => ['required', 'numeric', 'gt:0', 'max:100'],
            'criteria.*.max_score' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $tpl = $this->service->saveTemplate($data, $request->user()?->id, $template);

        return $this->ok($tpl, "Evaluation template {$tpl->name} updated.");
    }

    public function destroyTemplate(HrEvaluationTemplate $template): JsonResponse
    {
        if ($template->evaluations()->exists()) {
            $template->update(['is_active' => false]);

            return $this->ok(null, 'Template is in use by existing appraisals; marked inactive.');
        }
        $template->delete();

        return $this->ok(null, 'Evaluation template deleted.');
    }

    public function evaluations(Request $request): JsonResponse
    {
        $query = HrPerformanceEvaluation::with([
            'employee:id,employee_code,name,department_id,designation_id,designation,photo_path',
            'employee.department:id,code,name',
            'employee.designationRef:id,title',
            'template:id,code,name',
            'reviewer:id,employee_code,name',
        ])
            ->orderByDesc('evaluation_date')
            ->orderByDesc('id');

        if ($request->filled('department_id')) {
            $deptId = $request->integer('department_id');
            $query->whereHas('employee', fn ($q) => $q->where('department_id', $deptId));
        }
        if ($request->filled('designation_id')) {
            $desigId = $request->integer('designation_id');
            $query->whereHas('employee', fn ($q) => $q->where('designation_id', $desigId));
        }
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('grade')) {
            $query->where('grade', $request->string('grade')->toString());
        }
        if ($request->filled('review_type')) {
            $query->where('review_type', $request->string('review_type')->toString());
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        $stats = HrPerformanceEvaluation::selectRaw("
            COUNT(*) as total_count,
            COALESCE(AVG(overall_score_percent), 0) as avg_score,
            COALESCE(SUM(CASE WHEN grade IN ('OUTSTANDING', 'EXCEEDS_EXPECTATIONS') THEN 1 ELSE 0 END), 0) as top_performers_count,
            COALESCE(SUM(CASE WHEN grade IN ('NEEDS_IMPROVEMENT', 'UNSATISFACTORY') THEN 1 ELSE 0 END), 0) as pip_count
        ")->first();

        return $this->ok([
            'summary' => [
                'total_count' => (int) ($stats->total_count ?? 0),
                'avg_score_percent' => round((float) ($stats->avg_score ?? 0), 1),
                'top_performers_count' => (int) ($stats->top_performers_count ?? 0),
                'pip_count' => (int) ($stats->pip_count ?? 0),
            ],
            'data' => $query->limit(250)->get(),
        ]);
    }

    public function storeEvaluation(Request $request): JsonResponse
    {
        $data = $this->validateEvaluation($request);
        $employee = Employee::findOrFail($data['employee_id']);
        $eval = $this->service->saveEvaluation($employee, $data, $request->user()?->id);

        return $this->ok($eval, "Performance evaluation {$eval->evaluation_number} ({$eval->overall_score_percent}%) saved.", 201);
    }

    public function updateEvaluation(Request $request, HrPerformanceEvaluation $evaluation): JsonResponse
    {
        $data = $this->validateEvaluation($request);
        $employee = Employee::findOrFail($data['employee_id']);
        $eval = $this->service->saveEvaluation($employee, $data, $request->user()?->id, $evaluation);

        return $this->ok($eval, "Performance evaluation {$eval->evaluation_number} updated.");
    }

    public function evaluationReportPdf(HrPerformanceEvaluation $evaluation): Response
    {
        $pdf = $this->pdfService->appraisalReportPdf($evaluation);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="appraisal-'.$evaluation->evaluation_number.'.pdf"',
        ]);
    }

    // =========================================================================
    // Employee Self-Service (ESS) Warnings & Appraisals
    // =========================================================================
    public function essDiscipline(Request $request): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->first();
        if (! $employee) {
            return response()->json(['success' => false, 'message' => 'No employee profile linked to your account.'], 404);
        }

        return $this->ok([
            'warnings' => HrEmployeeWarning::with('warningReason:id,name,severity')
                ->where('employee_id', $employee->id)
                ->orderByDesc('issue_date')
                ->get(),
            'evaluations' => HrPerformanceEvaluation::with(['template:id,code,name', 'reviewer:id,name'])
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['FINALIZED', 'ACKNOWLEDGED'])
                ->orderByDesc('evaluation_date')
                ->get(),
        ]);
    }

    public function essAcknowledgeWarning(Request $request, HrEmployeeWarning $warning): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $warning->employee_id === (int) $employee->id, 403);

        $data = $request->validate(['employee_response' => ['nullable', 'string', 'max:2000']]);
        $updated = $this->service->acknowledgeWarning($warning, $data['employee_response'] ?? null);

        return $this->ok($updated, 'Warning letter acknowledged.');
    }

    public function essAcknowledgeEvaluation(Request $request, HrPerformanceEvaluation $evaluation): JsonResponse
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $evaluation->employee_id === (int) $employee->id, 403);

        $data = $request->validate(['employee_comments' => ['nullable', 'string', 'max:2000']]);
        $updated = $this->service->acknowledgeEvaluation($evaluation, $data['employee_comments'] ?? null);

        return $this->ok($updated, 'Performance appraisal acknowledged.');
    }

    public function essWarningPdf(Request $request, HrEmployeeWarning $warning): Response
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $warning->employee_id === (int) $employee->id, 403);

        return $this->warningLetterPdf($warning);
    }

    public function essEvaluationPdf(Request $request, HrPerformanceEvaluation $evaluation): Response
    {
        $employee = Employee::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless((int) $evaluation->employee_id === (int) $employee->id, 403);

        return $this->evaluationReportPdf($evaluation);
    }

    protected function validateEvaluation(Request $request): array
    {
        return $request->validate([
            'employee_id' => ['required', 'integer', TenantRule::exists('employees')],
            'template_id' => ['nullable', 'integer', TenantRule::exists('hr_evaluation_templates')],
            'reviewer_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'cycle_label' => ['required', 'string', 'max:80'],
            'review_type' => ['required', 'in:ANNUAL,PROBATION,QUARTERLY,MID_YEAR,PROMOTION'],
            'period_from' => ['required', 'date'],
            'period_to' => ['required', 'date', 'after_or_equal:period_from'],
            'evaluation_date' => ['required', 'date'],
            'recommended_action' => ['nullable', 'in:NONE,CONFIRM_PROBATION,SALARY_INCREMENT,PROMOTION,PIP_TRAINING'],
            'strengths' => ['nullable', 'string', 'max:2500'],
            'improvements' => ['nullable', 'string', 'max:2500'],
            'reviewer_comments' => ['nullable', 'string', 'max:2500'],
            'status' => ['nullable', 'in:DRAFT,FINALIZED'],
            'scores' => ['required', 'array', 'min:1'],
            'scores.*.key' => ['nullable', 'string', 'max:50'],
            'scores.*.category' => ['nullable', 'string', 'max:80'],
            'scores.*.title' => ['required', 'string', 'max:150'],
            'scores.*.weight' => ['required', 'numeric', 'gt:0', 'max:100'],
            'scores.*.max_score' => ['nullable', 'integer', 'min:1', 'max:10'],
            'scores.*.score' => ['required', 'numeric', 'min:0', 'max:10'],
            'scores.*.comment' => ['nullable', 'string', 'max:300'],
        ]);
    }

    protected function ok(mixed $data, string $message = 'OK', int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
