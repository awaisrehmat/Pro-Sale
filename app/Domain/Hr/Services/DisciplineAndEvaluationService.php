<?php

namespace App\Domain\Hr\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Domain\Payroll\Services\PayrollSessionService;
use App\Models\{
    Employee,
    HrEmployeeStatusLog,
    HrEmployeeWarning,
    HrEvaluationTemplate,
    HrPayrollAdjustment,
    HrPerformanceEvaluation,
    HrWarningReason,
};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DisciplineAndEvaluationService
{
    public const WARNING_LEVELS = ['FIRST', 'SECOND', 'FINAL_TERMINATION'];

    public const REVIEW_TYPES = ['ANNUAL', 'PROBATION', 'QUARTERLY', 'MID_YEAR', 'PROMOTION'];

    public const RECOMMENDED_ACTIONS = ['NONE', 'CONFIRM_PROBATION', 'SALARY_INCREMENT', 'PROMOTION', 'PIP_TRAINING'];

    /**
     * Determine active warning count and recommended next warning stage for an employee.
     *
     * @return array{prior_active_count:int, recommended_level:string}
     */
    public function escalationPreview(int $employeeId): array
    {
        $priorCount = HrEmployeeWarning::where('employee_id', $employeeId)
            ->where('status', '!=', 'REVOKED')
            ->count();

        $recommended = match (true) {
            $priorCount === 0 => 'FIRST',
            $priorCount === 1 => 'SECOND',
            default => 'FINAL_TERMINATION',
        };

        return [
            'prior_active_count' => $priorCount,
            'recommended_level' => $recommended,
        ];
    }

    public function issueWarning(Employee $employee, array $payload, ?int $userId = null): HrEmployeeWarning
    {
        return DB::transaction(function () use ($employee, $payload, $userId): HrEmployeeWarning {
            $preview = $this->escalationPreview($employee->id);
            $level = ! empty($payload['override_level']) && ! empty($payload['warning_level'])
                ? strtoupper((string) $payload['warning_level'])
                : $preview['recommended_level'];

            if (! in_array($level, self::WARNING_LEVELS, true)) {
                $level = $preview['recommended_level'];
            }

            $reason = ! empty($payload['warning_reason_id'])
                ? HrWarningReason::find($payload['warning_reason_id'])
                : null;

            $severity = strtoupper((string) ($payload['severity'] ?? $reason?->severity ?? 'MODERATE'));
            $subject = trim((string) ($payload['subject'] ?? $reason?->name ?? 'Disciplinary Warning'));
            $issueDate = Carbon::parse($payload['issue_date'] ?? now()->toDateString());

            $fineMinor = ! empty($payload['fine']) && (float) $payload['fine'] > 0
                ? Money::fromDecimal($payload['fine'])->minor
                : 0;

            $warningNumber = $this->nextNumber(
                HrEmployeeWarning::class,
                'warning_number',
                'WRN',
                $employee->company_id,
                (int) $issueDate->year,
            );

            $payrollAdjId = null;
            if ($fineMinor > 0) {
                $activeSession = app(PayrollSessionService::class)->resolveOrActive(null, $userId);
                $adj = HrPayrollAdjustment::create([
                    'payroll_session_id' => $activeSession?->id,
                    'employee_id' => $employee->id,
                    'period_year' => $activeSession?->period_year ?? (int) $issueDate->year,
                    'period_month' => $activeSession?->period_month ?? (int) $issueDate->month,
                    'category' => 'FINE',
                    'direction' => 'DEDUCTION',
                    'title' => "Disciplinary Fine ({$warningNumber}): {$subject}",
                    'amount_minor' => $fineMinor,
                    'is_recurring' => false,
                    'is_taxable' => false,
                    'status' => 'APPROVED',
                    'notes' => "Auto-linked from warning {$warningNumber}",
                    'created_by' => $userId,
                    'approved_by' => $userId,
                ]);
                $payrollAdjId = $adj->id;
            }

            $warning = HrEmployeeWarning::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'warning_reason_id' => $reason?->id,
                'warning_number' => $warningNumber,
                'warning_level' => $level,
                'severity' => $severity,
                'subject' => $subject,
                'incident_date' => ! empty($payload['incident_date']) ? Carbon::parse($payload['incident_date'])->toDateString() : $issueDate->toDateString(),
                'issue_date' => $issueDate->toDateString(),
                'description' => trim((string) $payload['description']),
                'corrective_action' => ! empty($payload['corrective_action']) ? trim((string) $payload['corrective_action']) : null,
                'fine_minor' => $fineMinor,
                'payroll_adjustment_id' => $payrollAdjId,
                'status' => 'ISSUED',
                'issued_by' => $userId,
            ]);

            if ($level === 'FINAL_TERMINATION' && ! empty($payload['terminate_employee'])) {
                $oldStatus = $employee->status;
                $employee->update([
                    'status' => 'TERMINATED',
                    'status_changed_at' => $issueDate->toDateString(),
                    'exit_date' => $issueDate->toDateString(),
                    'is_active' => false,
                ]);
                HrEmployeeStatusLog::create([
                    'employee_id' => $employee->id,
                    'from_status' => $oldStatus,
                    'to_status' => 'TERMINATED',
                    'effective_date' => $issueDate->toDateString(),
                    'reason' => "Terminated on final disciplinary warning {$warningNumber}: {$subject}",
                    'changed_by' => $userId,
                ]);
            }

            return $warning->fresh(['employee.department', 'employee.designationRef', 'warningReason', 'issuer']);
        });
    }

    public function acknowledgeWarning(HrEmployeeWarning $warning, ?string $response = null): HrEmployeeWarning
    {
        if ($warning->status === 'REVOKED') {
            throw ValidationException::withMessages(['status' => 'Revoked warnings cannot be acknowledged.']);
        }

        $warning->update([
            'status' => 'ACKNOWLEDGED',
            'employee_response' => $response ? trim($response) : $warning->employee_response,
            'acknowledged_at' => $warning->acknowledged_at ?? now(),
        ]);

        return $warning->fresh(['employee.department', 'warningReason', 'issuer']);
    }

    public function revokeWarning(HrEmployeeWarning $warning, string $reason): HrEmployeeWarning
    {
        return DB::transaction(function () use ($warning, $reason): HrEmployeeWarning {
            if ($warning->status === 'REVOKED') {
                throw ValidationException::withMessages(['status' => 'Warning is already revoked.']);
            }

            if ($warning->payroll_adjustment_id) {
                HrPayrollAdjustment::where('id', $warning->payroll_adjustment_id)
                    ->where('status', '!=', 'APPLIED')
                    ->update(['status' => 'CANCELLED']);
            }

            $warning->update([
                'status' => 'REVOKED',
                'revoked_reason' => trim($reason),
                'revoked_at' => now(),
            ]);

            return $warning->fresh(['employee.department', 'warningReason', 'issuer']);
        });
    }

    public function saveTemplate(array $payload, ?int $userId = null, ?HrEvaluationTemplate $existing = null): HrEvaluationTemplate
    {
        $criteria = array_values((array) ($payload['criteria'] ?? []));
        if (empty($criteria)) {
            throw ValidationException::withMessages(['criteria' => 'Add at least one KPI / competency criterion.']);
        }

        $totalWeight = 0.0;
        $normalized = [];
        foreach ($criteria as $idx => $c) {
            $title = trim((string) ($c['title'] ?? ''));
            $weight = (float) ($c['weight'] ?? 0);
            $maxScore = max(1, (int) ($c['max_score'] ?? 5));
            if ($title === '' || $weight <= 0) {
                throw ValidationException::withMessages(["criteria.{$idx}" => 'Each criterion requires a title and positive weight (%).']);
            }
            $totalWeight += $weight;
            $normalized[] = [
                'key' => $c['key'] ?? ('kpi_'.($idx + 1)),
                'category' => trim((string) ($c['category'] ?? 'Core Competency')),
                'title' => $title,
                'description' => trim((string) ($c['description'] ?? '')),
                'weight' => round($weight, 2),
                'max_score' => $maxScore,
            ];
        }

        if (abs($totalWeight - 100.0) > 0.5) {
            throw ValidationException::withMessages([
                'criteria' => "Criteria weights must sum to 100% (currently {$totalWeight}%).",
            ]);
        }

        $attrs = [
            'department_id' => ! empty($payload['department_id']) ? (int) $payload['department_id'] : null,
            'code' => strtoupper(trim((string) $payload['code'])),
            'name' => trim((string) $payload['name']),
            'description' => ! empty($payload['description']) ? trim((string) $payload['description']) : null,
            'criteria_json' => $normalized,
            'is_active' => array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true,
        ];

        if ($existing) {
            $existing->update($attrs);

            return $existing->fresh('department:id,code,name');
        }

        $attrs['created_by'] = $userId;

        return HrEvaluationTemplate::create($attrs)->load('department:id,code,name');
    }

    public function saveEvaluation(Employee $employee, array $payload, ?int $userId = null, ?HrPerformanceEvaluation $existing = null): HrPerformanceEvaluation
    {
        return DB::transaction(function () use ($employee, $payload, $userId, $existing): HrPerformanceEvaluation {
            $scoresInput = array_values((array) ($payload['scores'] ?? []));
            if (empty($scoresInput)) {
                throw ValidationException::withMessages(['scores' => 'Provide KPI ratings for at least one criterion.']);
            }

            $totalWeight = 0.0;
            $weightedSum = 0.0;
            $scoredRows = [];

            foreach ($scoresInput as $idx => $row) {
                $weight = max(0.0, (float) ($row['weight'] ?? 0));
                $maxScore = max(1, (int) ($row['max_score'] ?? 5));
                $score = (float) ($row['score'] ?? 0);
                if ($score < 0 || $score > $maxScore) {
                    throw ValidationException::withMessages(["scores.{$idx}" => "Score must be between 0 and {$maxScore}."]);
                }

                $weightedPct = round(($score / $maxScore) * $weight, 2);
                $totalWeight += $weight;
                $weightedSum += $weightedPct;

                $scoredRows[] = [
                    'key' => $row['key'] ?? ('kpi_'.($idx + 1)),
                    'category' => trim((string) ($row['category'] ?? 'Core Competency')),
                    'title' => trim((string) ($row['title'] ?? 'KPI')),
                    'weight' => round($weight, 2),
                    'max_score' => $maxScore,
                    'score' => $score,
                    'weighted_percent' => $weightedPct,
                    'comment' => trim((string) ($row['comment'] ?? '')),
                ];
            }

            $overallPercent = $totalWeight > 0
                ? round(($weightedSum / $totalWeight) * 100, 2)
                : 0.0;

            $grade = $this->gradeFromScore($overallPercent);
            $evalDate = Carbon::parse($payload['evaluation_date'] ?? now()->toDateString());
            $status = strtoupper((string) ($payload['status'] ?? 'FINALIZED'));
            if (! in_array($status, ['DRAFT', 'FINALIZED'], true)) {
                $status = 'FINALIZED';
            }

            $attrs = [
                'employee_id' => $employee->id,
                'template_id' => ! empty($payload['template_id']) ? (int) $payload['template_id'] : null,
                'reviewer_employee_id' => ! empty($payload['reviewer_employee_id']) ? (int) $payload['reviewer_employee_id'] : $employee->reporting_manager_id,
                'cycle_label' => trim((string) $payload['cycle_label']),
                'review_type' => in_array(strtoupper((string) ($payload['review_type'] ?? 'ANNUAL')), self::REVIEW_TYPES, true)
                    ? strtoupper((string) $payload['review_type'])
                    : 'ANNUAL',
                'period_from' => Carbon::parse($payload['period_from'])->toDateString(),
                'period_to' => Carbon::parse($payload['period_to'])->toDateString(),
                'evaluation_date' => $evalDate->toDateString(),
                'scores_json' => $scoredRows,
                'overall_score_percent' => $overallPercent,
                'grade' => $grade,
                'recommended_action' => in_array(strtoupper((string) ($payload['recommended_action'] ?? 'NONE')), self::RECOMMENDED_ACTIONS, true)
                    ? strtoupper((string) $payload['recommended_action'])
                    : 'NONE',
                'strengths' => $payload['strengths'] ?? null,
                'improvements' => $payload['improvements'] ?? null,
                'reviewer_comments' => $payload['reviewer_comments'] ?? null,
                'status' => $status,
                'finalized_at' => $status === 'FINALIZED' ? ($existing?->finalized_at ?? now()) : null,
            ];

            if ($existing) {
                if ($existing->status === 'ACKNOWLEDGED') {
                    throw ValidationException::withMessages(['status' => 'Acknowledged appraisals are locked and cannot be modified.']);
                }
                $existing->update($attrs);

                return $existing->fresh(['employee.department', 'employee.designationRef', 'template', 'reviewer']);
            }

            $attrs['company_id'] = $employee->company_id;
            $attrs['evaluation_number'] = $this->nextNumber(
                HrPerformanceEvaluation::class,
                'evaluation_number',
                'APR',
                $employee->company_id,
                (int) $evalDate->year,
            );
            $attrs['created_by'] = $userId;

            return HrPerformanceEvaluation::create($attrs)->load(['employee.department', 'employee.designationRef', 'template', 'reviewer']);
        });
    }

    public function acknowledgeEvaluation(HrPerformanceEvaluation $evaluation, ?string $comments = null): HrPerformanceEvaluation
    {
        if ($evaluation->status === 'DRAFT') {
            throw ValidationException::withMessages(['status' => 'Only finalized evaluations can be acknowledged.']);
        }

        $evaluation->update([
            'status' => 'ACKNOWLEDGED',
            'employee_comments' => $comments ? trim($comments) : $evaluation->employee_comments,
            'acknowledged_at' => $evaluation->acknowledged_at ?? now(),
        ]);

        return $evaluation->fresh(['employee.department', 'template', 'reviewer']);
    }

    public function gradeFromScore(float $percent): string
    {
        return match (true) {
            $percent >= 90.0 => 'OUTSTANDING',
            $percent >= 80.0 => 'EXCEEDS_EXPECTATIONS',
            $percent >= 70.0 => 'MEETS_EXPECTATIONS',
            $percent >= 55.0 => 'NEEDS_IMPROVEMENT',
            default => 'UNSATISFACTORY',
        };
    }

    protected function nextNumber(string $modelClass, string $column, string $prefix, int $companyId, int $year): string
    {
        $head = "{$prefix}-{$year}-";
        $latest = $modelClass::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where($column, 'like', "{$head}%")
            ->orderByDesc('id')
            ->value($column);
        $existingMax = ($latest && preg_match('/(\d+)$/', (string) $latest, $m)) ? (int) $m[1] : 0;

        return \App\Support\Numbers::nextSequential($prefix, (string) $year, $head, 4, $existingMax, $companyId);
    }
}
