<?php

namespace App\Http\Controllers\Api;

use App\Domain\HR\Services\RecruitmentService;
use App\Http\Controllers\Controller;
use App\Models\{HrCandidate, HrJobOpening};
use App\Services\Pdf\HrRecruitmentPdfService;
use App\Support\TenantRule;
use Illuminate\Http\{JsonResponse, Request, Response};

class HrRecruitmentController extends Controller
{
    public function __construct(
        private readonly RecruitmentService $service,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $data = $this->service->overview($request->only([
            'department_id',
            'job_opening_id',
            'job_status',
            'stage',
            'round1_status',
            'round2_status',
            'round3_status',
            'interview_status',
            'round_number',
            'min_rating',
            'search',
        ]));

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function storeJob(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'designation_id' => ['nullable', 'integer', TenantRule::exists('hr_designations')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'hiring_manager_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'employment_type' => ['nullable', 'in:PERMANENT,CONTRACT,INTERNSHIP,PART_TIME'],
            'vacancies' => ['required', 'integer', 'min:1', 'max:500'],
            'min_experience_years' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'education_required' => ['nullable', 'string', 'max:160'],
            'skills_required' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:3000'],
            'salary_min' => ['nullable', 'numeric', 'min:0'],
            'salary_max' => ['nullable', 'numeric', 'min:0'],
            'posting_date' => ['nullable', 'date'],
            'closing_date' => ['nullable', 'date'],
            'status' => ['nullable', 'in:OPEN,ON_HOLD,FILLED,CLOSED'],
        ]);

        $job = $this->service->createJob($data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Job opening {$job->job_code} ({$job->title}) published.",
            'data' => $job,
        ], 201);
    }

    public function updateJob(Request $request, HrJobOpening $job): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:160'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'designation_id' => ['nullable', 'integer', TenantRule::exists('hr_designations')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'hiring_manager_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'employment_type' => ['sometimes', 'in:PERMANENT,CONTRACT,INTERNSHIP,PART_TIME'],
            'vacancies' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'min_experience_years' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'education_required' => ['nullable', 'string', 'max:160'],
            'skills_required' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:3000'],
            'salary_min' => ['nullable', 'numeric', 'min:0'],
            'salary_max' => ['nullable', 'numeric', 'min:0'],
            'posting_date' => ['nullable', 'date'],
            'closing_date' => ['nullable', 'date'],
            'status' => ['sometimes', 'in:OPEN,ON_HOLD,FILLED,CLOSED'],
        ]);

        $updated = $this->service->updateJob($job, $data);

        return response()->json([
            'success' => true,
            'message' => "Job opening {$updated->job_code} updated.",
            'data' => $updated,
        ]);
    }

    public function storeCandidate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'job_opening_id' => ['required', 'integer', TenantRule::exists('hr_job_openings')],
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'cnic' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:80'],
            'source' => ['nullable', 'in:LINKEDIN,JOB_PORTAL,REFERRAL,WALK_IN,AGENCY,OTHER'],
            'qualification' => ['nullable', 'string', 'max:160'],
            'experience_years' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'current_company' => ['nullable', 'string', 'max:150'],
            'current_salary' => ['nullable', 'numeric', 'min:0'],
            'expected_salary' => ['nullable', 'numeric', 'min:0'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'rating' => ['nullable', 'integer', 'min:0', 'max:5'],
            'stage' => ['nullable', 'in:APPLIED,SHORTLISTED,INTERVIEWING,OFFERED,REJECTED,WITHDRAWN'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $candidate = $this->service->createCandidate($data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Candidate {$candidate->candidate_code} ({$candidate->name}) added to pipeline.",
            'data' => $candidate,
        ], 201);
    }

    public function updateCandidateStage(Request $request, HrCandidate $candidate): JsonResponse
    {
        $data = $request->validate([
            'stage' => ['required', 'in:APPLIED,SHORTLISTED,INTERVIEWING,OFFERED,REJECTED,WITHDRAWN'],
            'rating' => ['nullable', 'integer', 'min:0', 'max:5'],
            'rejection_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->service->updateCandidateStage($candidate, $data);

        return response()->json([
            'success' => true,
            'message' => "Candidate {$updated->candidate_code} moved to {$updated->stage}.",
            'data' => $updated,
        ]);
    }

    public function upsertInterview(Request $request, HrCandidate $candidate): JsonResponse
    {
        $data = $request->validate([
            'round_number' => ['required', 'integer', 'in:1,2,3'],
            'round_title' => ['nullable', 'string', 'max:80'],
            'scheduled_at' => ['nullable', 'date'],
            'mode' => ['nullable', 'in:ONSITE,VIDEO,PHONE'],
            'location_or_link' => ['nullable', 'string', 'max:255'],
            'interviewer_employee_id' => ['nullable', 'integer', TenantRule::exists('employees')],
            'status' => ['required', 'in:SCHEDULED,PASSED,FAILED,SKIPPED,NO_SHOW'],
            'rating' => ['nullable', 'integer', 'min:0', 'max:5'],
            'technical_score' => ['nullable', 'integer', 'min:0', 'max:10'],
            'communication_score' => ['nullable', 'integer', 'min:0', 'max:10'],
            'culture_score' => ['nullable', 'integer', 'min:0', 'max:10'],
            'feedback' => ['nullable', 'string', 'max:2000'],
        ]);

        $interview = $this->service->upsertInterview($candidate, $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Round {$interview->round_number} interview updated ({$interview->status}) for {$candidate->name}.",
            'data' => $interview,
        ]);
    }

    public function issueOffer(Request $request, HrCandidate $candidate): JsonResponse
    {
        $data = $request->validate([
            'offered_salary' => ['required', 'numeric', 'gt:0'],
            'offered_stipend' => ['nullable', 'numeric', 'min:0'],
            'offered_joining_date' => ['required', 'date'],
            'offer_expiry_date' => ['nullable', 'date'],
            'offer_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $this->service->issueOffer($candidate, $data);

        return response()->json([
            'success' => true,
            'message' => "Job offer issued to {$updated->name}. Official Offer Letter PDF is ready.",
            'data' => $updated,
        ]);
    }

    public function hireCandidate(Request $request, HrCandidate $candidate): JsonResponse
    {
        $data = $request->validate([
            'employee_code' => ['nullable', 'string', 'max:40'],
            'base_salary' => ['nullable', 'numeric', 'gt:0'],
            'stipend' => ['nullable', 'numeric', 'min:0'],
            'joining_date' => ['nullable', 'date'],
            'department_id' => ['nullable', 'integer', TenantRule::exists('hr_departments')],
            'designation_id' => ['nullable', 'integer', TenantRule::exists('hr_designations')],
            'location_id' => ['nullable', 'integer', TenantRule::exists('hr_locations')],
            'shift_id' => ['nullable', 'integer', TenantRule::exists('hr_shifts')],
            'employment_status' => ['nullable', 'in:ACTIVE,PROBATION'],
            'payment_mode' => ['nullable', 'in:BANK,CASH'],
        ]);

        $result = $this->service->hireAndOnboard($candidate, $data, $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => "Candidate {$candidate->name} hired and onboarded as Employee {$result['employee']->employee_code}!",
            'data' => $result,
        ], 201);
    }

    public function offerLetterPdf(HrCandidate $candidate, HrRecruitmentPdfService $pdf): Response
    {
        $bytes = $pdf->offerLetterPdf($candidate);

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="offer-letter-'.$candidate->candidate_code.'.pdf"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
