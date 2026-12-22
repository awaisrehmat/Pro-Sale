<?php

namespace App\Domain\HR\Services;

use App\Domain\Accounting\ValueObjects\Money;
use App\Models\{Employee, HrCandidate, HrEmployeeStatusLog, HrInterview, HrJobOpening, HrSalaryRevision, HrShift};
use App\Support\Numbers;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecruitmentService
{
    public const DEFAULT_ROUND_TITLES = [
        1 => 'Round 1 · HR Screening',
        2 => 'Round 2 · Technical / HOD Interview',
        3 => 'Round 3 · Executive / Final Interview',
    ];

    public function overview(array $filters = []): array
    {
        $jobsQuery = HrJobOpening::with([
            'department:id,code,name',
            'designation:id,title',
            'location:id,name',
            'hiringManager:id,employee_code,name',
        ])
            ->withCount([
                'candidates',
                'candidates as shortlisted_count' => fn ($q) => $q->whereIn('stage', ['SHORTLISTED', 'INTERVIEWING', 'OFFERED']),
                'candidates as hired_count' => fn ($q) => $q->where('stage', 'HIRED'),
            ])
            ->when(! empty($filters['department_id']), fn ($q) => $q->where('department_id', (int) $filters['department_id']))
            ->when(! empty($filters['job_status']), fn ($q) => $q->where('status', strtoupper((string) $filters['job_status'])))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $s = '%'.trim((string) $filters['search']).'%';
                $q->where(fn ($sub) => $sub->where('title', 'like', $s)->orWhere('job_code', 'like', $s));
            })
            ->latest('id');

        $jobs = $jobsQuery->get();

        $candQuery = HrCandidate::with([
            'jobOpening:id,job_code,title,department_id,designation_id,location_id,employment_type,status',
            'jobOpening.department:id,code,name',
            'jobOpening.designation:id,title',
            'hiredEmployee:id,employee_code,name,status',
            'interviews.interviewer:id,employee_code,name',
        ])
            ->when(! empty($filters['job_opening_id']), fn ($q) => $q->where('job_opening_id', (int) $filters['job_opening_id']))
            ->when(! empty($filters['department_id']), fn ($q) => $q->whereHas('jobOpening', fn ($j) => $j->where('department_id', (int) $filters['department_id'])))
            ->when(! empty($filters['stage']), fn ($q) => $q->where('stage', strtoupper((string) $filters['stage'])))
            ->when(! empty($filters['round1_status']), fn ($q) => $q->where('round1_status', strtoupper((string) $filters['round1_status'])))
            ->when(! empty($filters['round2_status']), fn ($q) => $q->where('round2_status', strtoupper((string) $filters['round2_status'])))
            ->when(! empty($filters['round3_status']), fn ($q) => $q->where('round3_status', strtoupper((string) $filters['round3_status'])))
            ->when(! empty($filters['min_rating']), fn ($q) => $q->where('rating', '>=', (int) $filters['min_rating']))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $s = '%'.trim((string) $filters['search']).'%';
                $q->where(fn ($sub) => $sub->where('name', 'like', $s)
                    ->orWhere('candidate_code', 'like', $s)
                    ->orWhere('email', 'like', $s)
                    ->orWhere('phone', 'like', $s));
            })
            ->latest('id');

        $candidates = $candQuery->get();

        $interviewsQuery = HrInterview::with([
            'candidate:id,candidate_code,name,email,phone,stage,rating',
            'jobOpening:id,job_code,title,department_id',
            'jobOpening.department:id,code,name',
            'interviewer:id,employee_code,name',
        ])
            ->when(! empty($filters['job_opening_id']), fn ($q) => $q->where('job_opening_id', (int) $filters['job_opening_id']))
            ->when(! empty($filters['interview_status']), fn ($q) => $q->where('status', strtoupper((string) $filters['interview_status'])))
            ->when(! empty($filters['round_number']), fn ($q) => $q->where('round_number', (int) $filters['round_number']))
            ->orderByDesc('scheduled_at')
            ->latest('id');

        $interviews = $interviewsQuery->get();

        $allJobs = HrJobOpening::all(['status', 'vacancies', 'filled_count']);
        $allCands = HrCandidate::all(['stage']);
        $allInts = HrInterview::all(['status']);

        $openVacancies = (int) $allJobs->where('status', 'OPEN')->sum(fn ($j) => max(0, $j->vacancies - $j->filled_count));

        return [
            'summary' => [
                'open_jobs_count' => $allJobs->where('status', 'OPEN')->count(),
                'open_vacancies' => $openVacancies,
                'total_candidates' => $allCands->count(),
                'shortlisted_interviewing' => $allCands->whereIn('stage', ['SHORTLISTED', 'INTERVIEWING'])->count(),
                'offers_issued' => $allCands->where('stage', 'OFFERED')->count(),
                'hired_count' => $allCands->where('stage', 'HIRED')->count(),
                'scheduled_interviews' => $allInts->where('status', 'SCHEDULED')->count(),
            ],
            'jobs' => $jobs,
            'candidates' => $candidates,
            'interviews' => $interviews,
        ];
    }

    public function createJob(array $data, int $userId): HrJobOpening
    {
        return HrJobOpening::create([
            'job_code' => Numbers::next('JOB', $data['posting_date'] ?? now()->toDateString()),
            'title' => trim((string) $data['title']),
            'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : null,
            'designation_id' => ! empty($data['designation_id']) ? (int) $data['designation_id'] : null,
            'location_id' => ! empty($data['location_id']) ? (int) $data['location_id'] : null,
            'hiring_manager_id' => ! empty($data['hiring_manager_id']) ? (int) $data['hiring_manager_id'] : null,
            'employment_type' => strtoupper((string) ($data['employment_type'] ?? 'PERMANENT')),
            'vacancies' => max(1, (int) ($data['vacancies'] ?? 1)),
            'filled_count' => 0,
            'min_experience_years' => (float) ($data['min_experience_years'] ?? 0),
            'education_required' => $data['education_required'] ?? null,
            'skills_required' => $data['skills_required'] ?? null,
            'description' => $data['description'] ?? null,
            'salary_min_minor' => isset($data['salary_min']) ? Money::fromDecimal($data['salary_min'])->minor : 0,
            'salary_max_minor' => isset($data['salary_max']) ? Money::fromDecimal($data['salary_max'])->minor : 0,
            'posting_date' => $data['posting_date'] ?? now()->toDateString(),
            'closing_date' => $data['closing_date'] ?? null,
            'status' => strtoupper((string) ($data['status'] ?? 'OPEN')),
            'created_by' => $userId,
        ])->fresh(['department:id,code,name', 'designation:id,title', 'location:id,name', 'hiringManager:id,employee_code,name']);
    }

    public function updateJob(HrJobOpening $job, array $data): HrJobOpening
    {
        $payload = [];
        foreach (['title', 'education_required', 'skills_required', 'description', 'posting_date', 'closing_date'] as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        foreach (['department_id', 'designation_id', 'location_id', 'hiring_manager_id'] as $fk) {
            if (array_key_exists($fk, $data)) {
                $payload[$fk] = ! empty($data[$fk]) ? (int) $data[$fk] : null;
            }
        }
        if (array_key_exists('employment_type', $data)) {
            $payload['employment_type'] = strtoupper((string) $data['employment_type']);
        }
        if (array_key_exists('vacancies', $data)) {
            $payload['vacancies'] = max(1, (int) $data['vacancies']);
        }
        if (array_key_exists('min_experience_years', $data)) {
            $payload['min_experience_years'] = (float) $data['min_experience_years'];
        }
        if (array_key_exists('salary_min', $data)) {
            $payload['salary_min_minor'] = Money::fromDecimal($data['salary_min'])->minor;
        }
        if (array_key_exists('salary_max', $data)) {
            $payload['salary_max_minor'] = Money::fromDecimal($data['salary_max'])->minor;
        }
        if (array_key_exists('status', $data)) {
            $payload['status'] = strtoupper((string) $data['status']);
        }

        $job->update($payload);

        return $job->fresh(['department:id,code,name', 'designation:id,title', 'location:id,name', 'hiringManager:id,employee_code,name']);
    }

    public function createCandidate(array $data, int $userId): HrCandidate
    {
        $job = HrJobOpening::findOrFail((int) $data['job_opening_id']);
        if (in_array($job->status, ['CLOSED', 'FILLED'], true)) {
            throw ValidationException::withMessages(['job_opening_id' => "Job {$job->job_code} is {$job->status} and no longer accepting candidates."]);
        }

        return HrCandidate::create([
            'job_opening_id' => $job->id,
            'candidate_code' => Numbers::next('CND', now()->toDateString()),
            'name' => trim((string) $data['name']),
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'cnic' => $data['cnic'] ?? null,
            'city' => $data['city'] ?? null,
            'source' => strtoupper((string) ($data['source'] ?? 'JOB_PORTAL')),
            'qualification' => $data['qualification'] ?? null,
            'experience_years' => (float) ($data['experience_years'] ?? 0),
            'current_company' => $data['current_company'] ?? null,
            'current_salary_minor' => isset($data['current_salary']) ? Money::fromDecimal($data['current_salary'])->minor : 0,
            'expected_salary_minor' => isset($data['expected_salary']) ? Money::fromDecimal($data['expected_salary'])->minor : 0,
            'notice_period_days' => (int) ($data['notice_period_days'] ?? 0),
            'rating' => min(5, max(0, (int) ($data['rating'] ?? 0))),
            'stage' => strtoupper((string) ($data['stage'] ?? 'APPLIED')),
            'notes' => $data['notes'] ?? null,
            'created_by' => $userId,
        ])->fresh(['jobOpening.department:id,code,name', 'jobOpening.designation:id,title', 'interviews']);
    }

    public function updateCandidateStage(HrCandidate $candidate, array $data): HrCandidate
    {
        if ($candidate->stage === 'HIRED') {
            throw ValidationException::withMessages(['stage' => 'Hired candidates are already onboarded as employees.']);
        }

        $stage = strtoupper((string) ($data['stage'] ?? $candidate->stage));
        $allowed = ['APPLIED', 'SHORTLISTED', 'INTERVIEWING', 'OFFERED', 'REJECTED', 'WITHDRAWN'];
        if (! in_array($stage, $allowed, true)) {
            throw ValidationException::withMessages(['stage' => 'Invalid candidate stage. Use the Hire action to onboard into HRMS.']);
        }

        $payload = ['stage' => $stage];
        if (array_key_exists('rating', $data) && $data['rating'] !== null) {
            $payload['rating'] = min(5, max(0, (int) $data['rating']));
        }
        if (array_key_exists('rejection_reason', $data)) {
            $payload['rejection_reason'] = $data['rejection_reason'];
        }
        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $data['notes'];
        }

        $candidate->update($payload);

        return $candidate->fresh(['jobOpening.department:id,code,name', 'jobOpening.designation:id,title', 'interviews']);
    }

    /**
     * Schedule or evaluate Interview Round 1, 2, or 3 and keep candidate round columns + overall rating synced.
     */
    public function upsertInterview(HrCandidate $candidate, array $data, int $userId): HrInterview
    {
        return DB::transaction(function () use ($candidate, $data, $userId) {
            $locked = HrCandidate::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($locked->stage === 'HIRED') {
                throw ValidationException::withMessages(['candidate' => 'Cannot modify interviews for an already hired candidate.']);
            }

            $round = (int) $data['round_number'];
            if (! in_array($round, [1, 2, 3], true)) {
                throw ValidationException::withMessages(['round_number' => 'Interview round must be 1, 2, or 3.']);
            }

            $status = strtoupper((string) ($data['status'] ?? 'SCHEDULED'));
            $interview = HrInterview::updateOrCreate(
                [
                    'candidate_id' => $locked->id,
                    'round_number' => $round,
                ],
                [
                    'job_opening_id' => $locked->job_opening_id,
                    'round_title' => ! empty($data['round_title']) ? (string) $data['round_title'] : self::DEFAULT_ROUND_TITLES[$round],
                    'scheduled_at' => $data['scheduled_at'] ?? null,
                    'mode' => strtoupper((string) ($data['mode'] ?? 'ONSITE')),
                    'location_or_link' => $data['location_or_link'] ?? null,
                    'interviewer_employee_id' => ! empty($data['interviewer_employee_id']) ? (int) $data['interviewer_employee_id'] : null,
                    'status' => $status,
                    'rating' => min(5, max(0, (int) ($data['rating'] ?? 0))),
                    'technical_score' => min(10, max(0, (int) ($data['technical_score'] ?? 0))),
                    'communication_score' => min(10, max(0, (int) ($data['communication_score'] ?? 0))),
                    'culture_score' => min(10, max(0, (int) ($data['culture_score'] ?? 0))),
                    'feedback' => $data['feedback'] ?? null,
                    'created_by' => $userId,
                ]
            );

            $roundCol = "round{$round}_status";
            $candUpdates = [$roundCol => $status];

            // Auto-advance candidate stage cleanly based on interview progress
            if (in_array($locked->stage, ['APPLIED', 'SHORTLISTED'], true) && in_array($status, ['SCHEDULED', 'PASSED'], true)) {
                $candUpdates['stage'] = 'INTERVIEWING';
            } elseif ($status === 'FAILED' && ! in_array($locked->stage, ['OFFERED', 'HIRED'], true)) {
                $candUpdates['stage'] = 'REJECTED';
                $candUpdates['rejection_reason'] = $data['feedback'] ?: "Did not clear {$interview->round_title}";
            }

            // Recompute average candidate star rating from scored interviews
            $scoredRatings = HrInterview::where('candidate_id', $locked->id)
                ->where('rating', '>', 0)
                ->pluck('rating');
            if ($scoredRatings->isNotEmpty()) {
                $candUpdates['rating'] = (int) round($scoredRatings->avg());
            }

            $locked->update($candUpdates);

            return $interview->fresh(['candidate', 'jobOpening', 'interviewer:id,employee_code,name']);
        });
    }

    /**
     * Issue formal Job Offer (unlocks official FPDF Job Offer Letter & One-Click Hire).
     */
    public function issueOffer(HrCandidate $candidate, array $data): HrCandidate
    {
        return DB::transaction(function () use ($candidate, $data) {
            $locked = HrCandidate::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($locked->stage === 'HIRED') {
                throw ValidationException::withMessages(['stage' => 'Candidate has already been hired and onboarded.']);
            }

            $salaryMinor = Money::fromDecimal($data['offered_salary'])->minor;
            $stipendMinor = isset($data['offered_stipend']) ? Money::fromDecimal($data['offered_stipend'])->minor : 0;
            if ($salaryMinor <= 0) {
                throw ValidationException::withMessages(['offered_salary' => 'Offered monthly base salary must be greater than zero.']);
            }

            $locked->update([
                'stage' => 'OFFERED',
                'offered_salary_minor' => $salaryMinor,
                'offered_stipend_minor' => $stipendMinor,
                'offered_joining_date' => $data['offered_joining_date'],
                'offer_expiry_date' => $data['offer_expiry_date'] ?? null,
                'offer_issued_at' => now(),
                'offer_notes' => $data['offer_notes'] ?? null,
            ]);

            return $locked->fresh(['jobOpening.department:id,code,name', 'jobOpening.designation:id,title', 'interviews']);
        });
    }

    /**
     * ONE-CLICK HIRE -> EMPLOYEE 360 ONBOARDING:
     * Atomically creates the live Employee record, initial Salary Revision, Status Log,
     * marks Candidate HIRED, increments Job filled_count, and auto-marks Job FILLED when vacancies are met!
     */
    public function hireAndOnboard(HrCandidate $candidate, array $data, int $userId): array
    {
        return DB::transaction(function () use ($candidate, $data, $userId) {
            $locked = HrCandidate::query()->with('jobOpening')->lockForUpdate()->findOrFail($candidate->id);
            if ($locked->stage === 'HIRED' || $locked->hired_employee_id) {
                throw ValidationException::withMessages(['stage' => 'This candidate has already been hired and converted into an employee.']);
            }

            $job = HrJobOpening::query()->lockForUpdate()->findOrFail($locked->job_opening_id);

            $baseMinor = isset($data['base_salary']) && $data['base_salary'] !== '' && $data['base_salary'] !== null
                ? Money::fromDecimal($data['base_salary'])->minor
                : ($locked->offered_salary_minor ?: $locked->expected_salary_minor);
            $stipendMinor = isset($data['stipend']) && $data['stipend'] !== '' && $data['stipend'] !== null
                ? Money::fromDecimal($data['stipend'])->minor
                : $locked->offered_stipend_minor;

            if ($baseMinor <= 0) {
                throw ValidationException::withMessages(['base_salary' => 'A positive base salary is required to onboard the hired employee.']);
            }

            $joiningDate = $data['joining_date'] ?? $locked->offered_joining_date?->toDateString() ?? now()->toDateString();
            $empCode = ! empty($data['employee_code'])
                ? strtoupper(trim((string) $data['employee_code']))
                : $this->nextEmployeeCode();

            if (Employee::where('employee_code', $empCode)->exists()) {
                throw ValidationException::withMessages(['employee_code' => "Employee code {$empCode} already exists."]);
            }

            $shiftId = ! empty($data['shift_id']) ? (int) $data['shift_id'] : HrShift::query()->value('id');
            $empStatus = strtoupper((string) ($data['employment_status'] ?? 'PROBATION'));
            if (! in_array($empStatus, ['ACTIVE', 'PROBATION'], true)) {
                $empStatus = 'PROBATION';
            }

            $employee = Employee::create([
                'employee_code' => $empCode,
                'name' => $locked->name,
                'email' => $locked->email,
                'phone' => $locked->phone,
                'cnic' => $locked->cnic,
                'department_id' => ! empty($data['department_id']) ? (int) $data['department_id'] : $job->department_id,
                'designation_id' => ! empty($data['designation_id']) ? (int) $data['designation_id'] : $job->designation_id,
                'designation' => $job->designation?->title ?? $job->title,
                'location_id' => ! empty($data['location_id']) ? (int) $data['location_id'] : $job->location_id,
                'shift_id' => $shiftId,
                'reporting_manager_id' => $job->hiring_manager_id,
                'employment_type' => $job->employment_type ?: 'PERMANENT',
                'joining_date' => $joiningDate,
                'probation_end_date' => $empStatus === 'PROBATION' ? date('Y-m-d', strtotime($joiningDate.' +90 days')) : null,
                'status' => $empStatus,
                'is_active' => true,
                'base_salary_minor' => $baseMinor,
                'stipend_minor' => $stipendMinor,
                'payment_mode' => strtoupper((string) ($data['payment_mode'] ?? 'BANK')),
                'last_salary_revised_at' => $joiningDate,
            ]);

            HrEmployeeStatusLog::create([
                'employee_id' => $employee->id,
                'from_status' => null,
                'to_status' => $empStatus,
                'effective_date' => $joiningDate,
                'reason' => "Hired & onboarded via Recruitment ({$job->job_code} / {$locked->candidate_code})",
                'changed_by' => $userId,
            ]);

            $perDayMinor = (int) round($baseMinor / 30);
            $perHourMinor = (int) round($perDayMinor / 8);
            $activeSessionId = \App\Models\PayrollSession::whereIn('status', ['OPEN', 'LOCKED'])->orderByDesc('id')->value('id');

            HrSalaryRevision::create([
                'employee_id' => $employee->id,
                'payroll_session_id' => $activeSessionId,
                'revision_number' => Numbers::next('SAL', $joiningDate),
                'revision_type' => 'INITIAL',
                'effective_date' => $joiningDate,
                'previous_base_minor' => 0,
                'new_base_minor' => $baseMinor,
                'previous_stipend_minor' => 0,
                'new_stipend_minor' => $stipendMinor,
                'increment_minor' => $baseMinor,
                'increment_percent' => 0,
                'per_day_minor' => $perDayMinor,
                'per_hour_minor' => $perHourMinor,
                'status' => 'APPLIED',
                'remarks' => "Initial offer package from {$job->job_code} ({$job->title})",
                'created_by' => $userId,
                'approved_by' => $userId,
                'approved_at' => now(),
                'applied_at' => now(),
            ]);

            // Allocate default current-year leave quotas for newly onboarded employee
            $hireYear = (int) date('Y', strtotime($joiningDate));
            $leaveTypes = \App\Models\HrLeaveType::where('is_active', true)->get();
            foreach ($leaveTypes as $lt) {
                $quota = (float) ($lt->annual_quota_days ?? 0);
                \App\Models\HrLeaveBalance::firstOrCreate(
                    ['employee_id' => $employee->id, 'leave_type_id' => $lt->id, 'year' => $hireYear],
                    [
                        'allocated_days' => $quota,
                        'carry_forward_days' => 0,
                        'used_days' => 0,
                        'pending_days' => 0,
                        'remaining_days' => $lt->is_paid ? $quota : 0,
                    ]
                );
            }

            $locked->update([
                'stage' => 'HIRED',
                'offered_salary_minor' => $baseMinor,
                'offered_stipend_minor' => $stipendMinor,
                'offered_joining_date' => $joiningDate,
                'hired_employee_id' => $employee->id,
                'hired_at' => now(),
            ]);

            $newFilled = $job->filled_count + 1;
            $job->update([
                'filled_count' => $newFilled,
                'status' => $newFilled >= $job->vacancies ? 'FILLED' : $job->status,
            ]);

            return [
                'candidate' => $locked->fresh(['jobOpening', 'hiredEmployee.department:id,code,name', 'hiredEmployee.designationRef:id,title']),
                'employee' => $employee->fresh(['department:id,code,name', 'designationRef:id,title', 'location:id,name']),
                'job' => $job->fresh(),
            ];
        });
    }

    private function nextEmployeeCode(): string
    {
        $existingMax = 0;
        foreach (Employee::where('employee_code', 'like', 'EMP-%')->pluck('employee_code') as $code) {
            if (preg_match('/(\d+)$/', (string) $code, $m)) {
                $existingMax = max($existingMax, (int) $m[1]);
            }
        }

        do {
            $code = \App\Support\Numbers::nextSequential('EMP', 'ALL', 'EMP-', 3, $existingMax);
            $existingMax++;
        } while (Employee::where('employee_code', $code)->exists());

        return $code;
    }
}
