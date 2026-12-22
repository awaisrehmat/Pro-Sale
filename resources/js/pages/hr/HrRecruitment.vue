<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const route = useRoute();
const router = useRouter();
const today = localDateString();

const activeTab = ref(['candidates', 'interviews'].includes(route.query.tab) ? route.query.tab : 'jobs');
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const canManage = computed(() => can('hr.manage'));

const lookups = ref({
    departments: [],
    designations: [],
    locations: [],
    shifts: [],
    employees_min: [],
});

const summary = ref({
    open_jobs_count: 0,
    open_vacancies: 0,
    total_candidates: 0,
    shortlisted_interviewing: 0,
    offers_issued: 0,
    hired_count: 0,
    scheduled_interviews: 0,
});

const jobs = ref([]);
const candidates = ref([]);
const interviews = ref([]);

const jobsPager = useClientPagination(jobs, 12);
const candidatesPager = useClientPagination(candidates, 15);
const interviewsPager = useClientPagination(interviews, 15);

const filters = reactive({
    department_id: '',
    job_opening_id: '',
    job_status: '',
    stage: '',
    round1_status: '',
    round2_status: '',
    round3_status: '',
    interview_status: '',
    round_number: '',
    min_rating: '',
    search: '',
});

// Cascading Filter: Department -> Job Openings
const filteredJobsForDropdown = computed(() =>
    filters.department_id
        ? jobs.value.filter((j) => String(j.department_id) === String(filters.department_id))
        : jobs.value
);

const openJobs = computed(() => jobs.value.filter((j) => ['OPEN', 'ON_HOLD'].includes(j.status)));

// Modal 1: Create / Edit Job Opening
const showJobModal = ref(false);
const editingJobId = ref(null);
const jobForm = reactive({
    title: '',
    department_id: '',
    designation_id: '',
    location_id: '',
    hiring_manager_id: '',
    employment_type: 'PERMANENT',
    vacancies: 1,
    min_experience_years: 1,
    education_required: '',
    skills_required: '',
    description: '',
    salary_min: 60000,
    salary_max: 120000,
    posting_date: today,
    closing_date: '',
    status: 'OPEN',
});

const jobModalDesignations = computed(() =>
    jobForm.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(jobForm.department_id))
        : lookups.value.designations
);

watch(
    () => jobForm.department_id,
    () => {
        if (jobForm.designation_id && !jobModalDesignations.value.some((d) => String(d.id) === String(jobForm.designation_id))) {
            jobForm.designation_id = '';
        }
    }
);

// Modal 2: Add Candidate
const showCandModal = ref(false);
const candForm = reactive({
    job_opening_id: '',
    name: '',
    email: '',
    phone: '',
    cnic: '',
    city: '',
    source: 'LINKEDIN',
    qualification: '',
    experience_years: 2,
    current_company: '',
    current_salary: '',
    expected_salary: '',
    notice_period_days: 30,
    rating: 3,
    stage: 'APPLIED',
    notes: '',
});

// Modal 3: Schedule / Evaluate Interview (Round 1 / 2 / 3)
const showIntModal = ref(false);
const intTargetCandidate = ref(null);
const intForm = reactive({
    round_number: 1,
    round_title: '',
    scheduled_at: `${today}T11:00`,
    mode: 'ONSITE',
    location_or_link: '',
    interviewer_employee_id: '',
    status: 'SCHEDULED',
    rating: 0,
    technical_score: 0,
    communication_score: 0,
    culture_score: 0,
    feedback: '',
});

// Modal 4: Issue Formal Job Offer
const showOfferModal = ref(false);
const offerTarget = ref(null);
const offerForm = reactive({
    offered_salary: '',
    offered_stipend: 0,
    offered_joining_date: today,
    offer_expiry_date: '',
    offer_notes: '',
});

// Modal 5: One-Click Hire & Onboard -> Employee 360°
const showHireModal = ref(false);
const hireTarget = ref(null);
const hireForm = reactive({
    employee_code: '',
    base_salary: '',
    stipend: 0,
    joining_date: today,
    department_id: '',
    designation_id: '',
    location_id: '',
    shift_id: '',
    employment_status: 'PROBATION',
    payment_mode: 'BANK',
});

const hireModalDesignations = computed(() =>
    hireForm.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(hireForm.department_id))
        : lookups.value.designations
);

watch(
    () => route.query.tab,
    (t) => {
        activeTab.value = ['candidates', 'interviews'].includes(String(t || '')) ? String(t) : 'jobs';
    }
);

function switchTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/hr/recruitment', query: tab === 'jobs' ? {} : { tab } });
}

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const fmtDateTime = (d) => (d ? String(d).replace('T', ' ').slice(0, 16) : '—');

const stageBadge = (st) => {
    if (st === 'HIRED') return 'success';
    if (st === 'OFFERED') return 'info';
    if (['SHORTLISTED', 'INTERVIEWING'].includes(st)) return 'warning';
    if (['REJECTED', 'WITHDRAWN'].includes(st)) return 'danger';
    return 'neutral';
};

const roundBadge = (st) => {
    if (st === 'PASSED') return 'success';
    if (st === 'SCHEDULED') return 'info';
    if (st === 'SKIPPED') return 'neutral';
    if (st === 'FAILED' || st === 'NO_SHOW') return 'danger';
    return 'neutral';
};

const roundShort = (st) => {
    if (st === 'PASSED') return 'Pass';
    if (st === 'SCHEDULED') return 'Sched';
    if (st === 'FAILED') return 'Fail';
    if (st === 'SKIPPED') return 'Skip';
    if (st === 'NO_SHOW') return 'No-Show';
    return '—';
};

const jobStatusBadge = (st) => {
    if (st === 'OPEN') return 'success';
    if (st === 'FILLED') return 'info';
    if (st === 'ON_HOLD') return 'warning';
    return 'neutral';
};

const starsText = (n) => {
    const r = Math.min(5, Math.max(0, Number(n || 0)));
    return r > 0 ? '★'.repeat(r) + '☆'.repeat(5 - r) : 'Unrated';
};

async function loadLookups() {
    try {
        const res = await api.get('/hr/settings/overview');
        const d = res.data.data || {};
        lookups.value = {
            departments: d.departments || [],
            designations: d.designations || [],
            locations: d.locations || [],
            shifts: d.shifts || [],
            employees_min: d.employees_min || [],
        };
    } catch {}
}

async function loadOverview() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/hr/recruitment/overview', { params });
        const d = res.data.data || {};
        summary.value = d.summary || summary.value;
        jobs.value = d.jobs || [];
        candidates.value = d.candidates || [];
        interviews.value = d.interviews || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load recruitment workspace.';
    } finally {
        loading.value = false;
    }
}

function resetFilters() {
    Object.assign(filters, {
        department_id: '',
        job_opening_id: '',
        job_status: '',
        stage: '',
        round1_status: '',
        round2_status: '',
        round3_status: '',
        interview_status: '',
        round_number: '',
        min_rating: '',
        search: '',
    });
    loadOverview();
}

// Job Opening CRUD
function openJobModal(job = null) {
    editingJobId.value = job ? job.id : null;
    Object.assign(jobForm, {
        title: job?.title || '',
        department_id: job?.department_id || '',
        designation_id: job?.designation_id || '',
        location_id: job?.location_id || lookups.value.locations[0]?.id || '',
        hiring_manager_id: job?.hiring_manager_id || '',
        employment_type: job?.employment_type || 'PERMANENT',
        vacancies: job?.vacancies || 1,
        min_experience_years: job?.min_experience_years ?? 1,
        education_required: job?.education_required || '',
        skills_required: job?.skills_required || '',
        description: job?.description || '',
        salary_min: job ? Number((job.salary_min_minor || 0) / 100) : 60000,
        salary_max: job ? Number((job.salary_max_minor || 0) / 100) : 120000,
        posting_date: job?.posting_date ? fmtDate(job.posting_date) : today,
        closing_date: job?.closing_date ? fmtDate(job.closing_date) : '',
        status: job?.status || 'OPEN',
    });
    showJobModal.value = true;
}

async function submitJob() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...jobForm };
        for (const k of ['department_id', 'designation_id', 'location_id', 'hiring_manager_id', 'closing_date']) {
            if (payload[k] === '') payload[k] = null;
        }
        const res = editingJobId.value
            ? await api.put(`/hr/recruitment/jobs/${editingJobId.value}`, payload)
            : await api.post('/hr/recruitment/jobs', payload);
        success.value = res.data.message;
        showJobModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save job opening.';
    } finally {
        busy.value = false;
    }
}

// Add Candidate
function openCandModal(prefillJobId = '') {
    Object.assign(candForm, {
        job_opening_id: prefillJobId || openJobs.value[0]?.id || '',
        name: '',
        email: '',
        phone: '',
        cnic: '',
        city: '',
        source: 'LINKEDIN',
        qualification: '',
        experience_years: 2,
        current_company: '',
        current_salary: '',
        expected_salary: '',
        notice_period_days: 30,
        rating: 3,
        stage: 'APPLIED',
        notes: '',
    });
    showCandModal.value = true;
}

async function submitCandidate() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            ...candForm,
            job_opening_id: Number(candForm.job_opening_id),
            current_salary: candForm.current_salary !== '' ? Number(candForm.current_salary) : 0,
            expected_salary: candForm.expected_salary !== '' ? Number(candForm.expected_salary) : 0,
        };
        const res = await api.post('/hr/recruitment/candidates', payload);
        success.value = res.data.message;
        showCandModal.value = false;
        switchTab('candidates');
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to add candidate.';
    } finally {
        busy.value = false;
    }
}

async function quickStageChange(cand, stage) {
    let rejection_reason = null;
    if (stage === 'REJECTED') {
        rejection_reason = prompt(`Rejection reason for ${cand.name}:`);
        if (rejection_reason === null) return;
    }
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/recruitment/candidates/${cand.id}/stage`, { stage, rejection_reason });
        success.value = res.data.message;
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to update candidate stage.';
    } finally {
        busy.value = false;
    }
}

// Schedule / Score Interview Round 1/2/3
function openInterviewModal(cand, round = 1) {
    intTargetCandidate.value = cand;
    const existing = (cand.interviews || []).find((i) => Number(i.round_number) === Number(round));
    const defaultTitles = {
        1: 'Round 1 · HR Screening',
        2: 'Round 2 · Technical / HOD Interview',
        3: 'Round 3 · Executive / Final Interview',
    };
    Object.assign(intForm, {
        round_number: Number(round),
        round_title: existing?.round_title || defaultTitles[round] || `Round ${round}`,
        scheduled_at: existing?.scheduled_at ? String(existing.scheduled_at).slice(0, 16) : `${today}T11:00`,
        mode: existing?.mode || 'ONSITE',
        location_or_link: existing?.location_or_link || '',
        interviewer_employee_id: existing?.interviewer_employee_id || '',
        status: existing?.status || 'SCHEDULED',
        rating: existing?.rating || 0,
        technical_score: existing?.technical_score || 0,
        communication_score: existing?.communication_score || 0,
        culture_score: existing?.culture_score || 0,
        feedback: existing?.feedback || '',
    });
    showIntModal.value = true;
}

async function submitInterview() {
    if (!intTargetCandidate.value) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            ...intForm,
            interviewer_employee_id: intForm.interviewer_employee_id ? Number(intForm.interviewer_employee_id) : null,
            scheduled_at: intForm.scheduled_at || null,
        };
        const res = await api.post(`/hr/recruitment/candidates/${intTargetCandidate.value.id}/interviews`, payload);
        success.value = res.data.message;
        showIntModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save interview.';
    } finally {
        busy.value = false;
    }
}

// Issue Offer & Download Official FPDF Offer Letter
function openOfferModal(cand) {
    offerTarget.value = cand;
    const suggested = cand.offered_salary_minor || cand.expected_salary_minor || 8000000;
    Object.assign(offerForm, {
        offered_salary: Number((suggested / 100).toFixed(2)),
        offered_stipend: Number(((cand.offered_stipend_minor || 0) / 100).toFixed(2)),
        offered_joining_date: cand.offered_joining_date ? fmtDate(cand.offered_joining_date) : today,
        offer_expiry_date: cand.offer_expiry_date ? fmtDate(cand.offer_expiry_date) : '',
        offer_notes: cand.offer_notes || 'Standard 90-day probation period applies. Medical & annual leave benefits apply per company HR policy.',
    });
    showOfferModal.value = true;
}

async function submitOffer() {
    if (!offerTarget.value) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            ...offerForm,
            offer_expiry_date: offerForm.offer_expiry_date || null,
        };
        const res = await api.post(`/hr/recruitment/candidates/${offerTarget.value.id}/offer`, payload);
        success.value = res.data.message;
        showOfferModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to issue job offer.';
    } finally {
        busy.value = false;
    }
}

async function openOfferPdf(cand) {
    try {
        const res = await api.get(`/hr/recruitment/candidates/${cand.id}/offer/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate Offer Letter PDF.';
    }
}

// One-Click Hire -> Onboard into HRMS Employee 360°
function openHireModal(cand) {
    hireTarget.value = cand;
    const job = cand.job_opening || {};
    const pkg = cand.offered_salary_minor || cand.expected_salary_minor || 8000000;
    Object.assign(hireForm, {
        employee_code: '',
        base_salary: Number((pkg / 100).toFixed(2)),
        stipend: Number(((cand.offered_stipend_minor || 0) / 100).toFixed(2)),
        joining_date: cand.offered_joining_date ? fmtDate(cand.offered_joining_date) : today,
        department_id: job.department_id || '',
        designation_id: job.designation_id || '',
        location_id: job.location_id || lookups.value.locations[0]?.id || '',
        shift_id: lookups.value.shifts[0]?.id || '',
        employment_status: 'PROBATION',
        payment_mode: 'BANK',
    });
    showHireModal.value = true;
}

async function submitHire() {
    if (!hireTarget.value) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...hireForm };
        for (const k of ['employee_code', 'department_id', 'designation_id', 'location_id', 'shift_id']) {
            if (payload[k] === '') payload[k] = null;
        }
        const res = await api.post(`/hr/recruitment/candidates/${hireTarget.value.id}/hire`, payload);
        success.value = res.data.message;
        showHireModal.value = false;
        await Promise.all([loadOverview(), loadLookups()]);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to hire & onboard candidate.';
    } finally {
        busy.value = false;
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadOverview()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="briefcase" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Recruitment &amp; Applicant Tracking (ATS)</h1>
                    <p class="hrd-toolbar__sub">
                        Job openings, candidate pipeline, 3-round structured interview scorecards, branded Offer Letters (PDF) &amp; one-click Employee 360° onboarding
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button v-if="canManage" type="button" class="hrd-btn-ghost" @click="openCandModal()">
                    <AppIcon name="plus" :size="14" /> Add Candidate
                </button>
                <button v-if="canManage" type="button" class="hrd-btn-primary" @click="openJobModal(null)">
                    <AppIcon name="plus" :size="14" /> Post Job Opening
                </button>
            </div>
        </section>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 6 Executive ATS KPIs -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
            <div class="hrd-kpi hrd-kpi--primary" @click="switchTab('jobs')">
                <span class="hrd-kpi__icon"><AppIcon name="briefcase" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.open_jobs_count }}</span>
                    <span class="hrd-kpi__label">Open Jobs</span>
                    <span class="hrd-kpi__hint">{{ summary.open_vacancies }} open vacanc{{ summary.open_vacancies === 1 ? 'y' : 'ies' }}</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--info" @click="switchTab('candidates')">
                <span class="hrd-kpi__icon"><AppIcon name="customer" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.total_candidates }}</span>
                    <span class="hrd-kpi__label">Total Applicants</span>
                    <span class="hrd-kpi__hint">Active talent pool</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--warning" @click="switchTab('interviews')">
                <span class="hrd-kpi__icon"><AppIcon name="calendar" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.scheduled_interviews }}</span>
                    <span class="hrd-kpi__label">Scheduled Interviews</span>
                    <span class="hrd-kpi__hint">{{ summary.shortlisted_interviewing }} in active screening</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--indigo" @click="switchTab('candidates'); filters.stage = 'OFFERED'; loadOverview()">
                <span class="hrd-kpi__icon"><AppIcon name="file" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.offers_issued }}</span>
                    <span class="hrd-kpi__label">Offers Extended</span>
                    <span class="hrd-kpi__hint">Pending joining acceptance</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--success" @click="switchTab('candidates'); filters.stage = 'HIRED'; loadOverview()">
                <span class="hrd-kpi__icon"><AppIcon name="award" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.hired_count }}</span>
                    <span class="hrd-kpi__label">Hired &amp; Onboarded</span>
                    <span class="hrd-kpi__hint">Converted into HRMS staff</span>
                </div>
            </div>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: activeTab === 'jobs' }" @click="switchTab('jobs')">
                <AppIcon name="briefcase" :size="14" /> Job Openings ({{ jobs.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'candidates' }" @click="switchTab('candidates')">
                <AppIcon name="customer" :size="14" /> Candidates &amp; Pipeline ({{ candidates.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'interviews' }" @click="switchTab('interviews')">
                <AppIcon name="calendar" :size="14" /> 3-Round Interviews ({{ interviews.length }})
            </button>
        </div>

        <!-- Cascading Filter Card -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Recruitment Pipeline</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadOverview">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(160px, 1fr))">
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="filters.job_opening_id = ''; loadOverview()">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div v-if="activeTab !== 'jobs'" class="field">
                    <label>Job Opening</label>
                    <select v-model="filters.job_opening_id" @change="loadOverview">
                        <option value="">All Jobs</option>
                        <option v-for="j in filteredJobsForDropdown" :key="j.id" :value="j.id">{{ j.job_code }} — {{ j.title }}</option>
                    </select>
                </div>
                <div v-if="activeTab === 'jobs'" class="field">
                    <label>Job Status</label>
                    <select v-model="filters.job_status" @change="loadOverview">
                        <option value="">All Statuses</option>
                        <option value="OPEN">Open</option>
                        <option value="ON_HOLD">On Hold</option>
                        <option value="FILLED">Filled</option>
                        <option value="CLOSED">Closed</option>
                    </select>
                </div>
                <template v-if="activeTab === 'candidates'">
                    <div class="field">
                        <label>Stage</label>
                        <select v-model="filters.stage" @change="loadOverview">
                            <option value="">All Stages</option>
                            <option value="APPLIED">Applied</option>
                            <option value="SHORTLISTED">Shortlisted</option>
                            <option value="INTERVIEWING">Interviewing</option>
                            <option value="OFFERED">Offered</option>
                            <option value="HIRED">Hired</option>
                            <option value="REJECTED">Rejected</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>1st Interview</label>
                        <select v-model="filters.round1_status" @change="loadOverview">
                            <option value="">Any</option>
                            <option value="NOT_SCHEDULED">Not Scheduled</option>
                            <option value="SCHEDULED">Scheduled</option>
                            <option value="PASSED">Passed</option>
                            <option value="FAILED">Failed</option>
                            <option value="SKIPPED">Skipped</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>2nd Interview</label>
                        <select v-model="filters.round2_status" @change="loadOverview">
                            <option value="">Any</option>
                            <option value="NOT_SCHEDULED">Not Scheduled</option>
                            <option value="SCHEDULED">Scheduled</option>
                            <option value="PASSED">Passed</option>
                            <option value="FAILED">Failed</option>
                            <option value="SKIPPED">Skipped</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Min Rating</label>
                        <select v-model="filters.min_rating" @change="loadOverview">
                            <option value="">Any Rating</option>
                            <option value="5">★★★★★ (5)</option>
                            <option value="4">★★★★+ (4+)</option>
                            <option value="3">★★★+ (3+)</option>
                        </select>
                    </div>
                </template>
                <template v-if="activeTab === 'interviews'">
                    <div class="field">
                        <label>Round</label>
                        <select v-model="filters.round_number" @change="loadOverview">
                            <option value="">All Rounds</option>
                            <option value="1">Round 1 (HR)</option>
                            <option value="2">Round 2 (Technical/HOD)</option>
                            <option value="3">Round 3 (Executive)</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Interview Status</label>
                        <select v-model="filters.interview_status" @change="loadOverview">
                            <option value="">All Statuses</option>
                            <option value="SCHEDULED">Scheduled</option>
                            <option value="PASSED">Passed</option>
                            <option value="FAILED">Failed</option>
                            <option value="SKIPPED">Skipped</option>
                            <option value="NO_SHOW">No-Show</option>
                        </select>
                    </div>
                </template>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="Title, candidate, code, phone..." @keyup.enter="loadOverview" />
                </div>
            </div>
        </section>

        <!-- ==================== TAB 1: JOB OPENINGS ==================== -->
        <section v-if="activeTab === 'jobs'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Active &amp; Historical Job Openings ({{ jobs.length }})</h2>
                    <p class="hrd-card__sub">Track approved vacancies, budgeted salary bands, applicants, and hiring progress</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading job openings...</span></div>
                <div v-else-if="!jobs.length" class="empty-state">
                    <strong>No job openings posted yet.</strong>
                    <span>Click "Post Job Opening" above to create your first vacancy requisition.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Job Code &amp; Title</th>
                                <th>Department &amp; Location</th>
                                <th>Vacancies Filled</th>
                                <th class="number">Salary Band</th>
                                <th class="number">Pipeline</th>
                                <th>Closing Date</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="j in jobsPager.pagedItems.value" :key="j.id">
                                <td>
                                    <strong>{{ j.title }}</strong>
                                    <small>{{ j.job_code }} · {{ j.employment_type }} · {{ j.min_experience_years }}+ yrs</small>
                                </td>
                                <td>
                                    <strong>{{ j.department?.name || 'General' }}</strong>
                                    <small>{{ j.location?.name || 'Head Office' }} {{ j.hiring_manager ? `· Mgr: ${j.hiring_manager.name}` : '' }}</small>
                                </td>
                                <td>
                                    <div style="min-width: 115px">
                                        <strong>{{ j.filled_count }} / {{ j.vacancies }} filled</strong>
                                        <div class="hr-comp-track" style="margin-top: 4px">
                                            <div class="hr-comp-fill high" :style="{ width: Math.min(100, Math.round((j.filled_count / Math.max(1, j.vacancies)) * 100)) + '%' }"></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="number">
                                    <strong>{{ fmtMoney(j.salary_min_minor) }} – {{ fmtMoney(j.salary_max_minor) }}</strong>
                                    <small v-if="j.education_required">{{ j.education_required }}</small>
                                </td>
                                <td class="number">
                                    <strong>{{ j.candidates_count || 0 }} applied</strong>
                                    <small>{{ j.shortlisted_count || 0 }} active · {{ j.hired_count || 0 }} hired</small>
                                </td>
                                <td>{{ fmtDate(j.closing_date) }}<small>Posted {{ fmtDate(j.posting_date) }}</small></td>
                                <td><span class="status" :class="jobStatusBadge(j.status)">{{ j.status }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 9px; font-size: 12px"
                                            @click="filters.job_opening_id = j.id; switchTab('candidates'); loadOverview()"
                                        >
                                            Applicants
                                        </button>
                                        <button
                                            v-if="canManage && j.status === 'OPEN'"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 9px; font-size: 12px"
                                            @click="openCandModal(j.id)"
                                        >
                                            + Candidate
                                        </button>
                                        <button v-if="canManage" type="button" class="hrd-btn-ghost" style="padding: 5px 8px" @click="openJobModal(j)">
                                            <AppIcon name="edit" :size="13" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="jobsPager.page.value"
                    :last-page="jobsPager.lastPage.value"
                    :total="jobsPager.total.value"
                    :per-page="jobsPager.perPage.value"
                    :loading="loading"
                    @page-change="jobsPager.setPage"
                    @per-page-change="jobsPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== TAB 2: CANDIDATES & 3-ROUND PIPELINE ==================== -->
        <section v-else-if="activeTab === 'candidates'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Candidates &amp; 3-Round Evaluation Pipeline ({{ candidates.length }})</h2>
                    <p class="hrd-card__sub">Click R1 / R2 / R3 badges on any candidate to schedule or score interviews, issue Offer Letters (PDF), or Hire &amp; Onboard into HRMS</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading candidates...</span></div>
                <div v-else-if="!candidates.length" class="empty-state">
                    <strong>No candidates match your filters.</strong>
                    <span>Click "Add Candidate" above to record an applicant against an open vacancy.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Candidate</th>
                                <th>Applied Role</th>
                                <th>Exp &amp; Expected</th>
                                <th>3-Round Interviews (Click to Score)</th>
                                <th>Rating</th>
                                <th>Stage</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in candidatesPager.pagedItems.value" :key="c.id">
                                <td>
                                    <strong>{{ c.name }}</strong>
                                    <small>{{ c.candidate_code }} · {{ c.phone || c.email || '—' }} · {{ c.source }}</small>
                                </td>
                                <td>
                                    <strong>{{ c.job_opening?.title || '—' }}</strong>
                                    <small>{{ c.job_opening?.job_code }} · {{ c.job_opening?.department?.name || 'General' }}</small>
                                </td>
                                <td>
                                    <strong>{{ c.experience_years }} yrs</strong>
                                    <small>Exp: {{ c.expected_salary_minor ? fmtMoney(c.expected_salary_minor) : '—' }}</small>
                                </td>
                                <td>
                                    <div style="display: flex; gap: 5px; flex-wrap: wrap">
                                        <button type="button" class="status" :class="roundBadge(c.round1_status)" style="cursor: pointer; border: 0" :disabled="!canManage || c.stage === 'HIRED'" @click="openInterviewModal(c, 1)">
                                            R1: {{ roundShort(c.round1_status) }}
                                        </button>
                                        <button type="button" class="status" :class="roundBadge(c.round2_status)" style="cursor: pointer; border: 0" :disabled="!canManage || c.stage === 'HIRED'" @click="openInterviewModal(c, 2)">
                                            R2: {{ roundShort(c.round2_status) }}
                                        </button>
                                        <button type="button" class="status" :class="roundBadge(c.round3_status)" style="cursor: pointer; border: 0" :disabled="!canManage || c.stage === 'HIRED'" @click="openInterviewModal(c, 3)">
                                            R3: {{ roundShort(c.round3_status) }}
                                        </button>
                                    </div>
                                </td>
                                <td style="color: #d97706; font-weight: 700; white-space: nowrap">{{ starsText(c.rating) }}</td>
                                <td>
                                    <span class="status" :class="stageBadge(c.stage)">{{ c.stage }}</span>
                                    <small v-if="c.offered_salary_minor">Offer: {{ fmtMoney(c.offered_salary_minor) }}</small>
                                    <small v-if="c.hired_employee">
                                        <RouterLink :to="`/hr/employees/${c.hired_employee.id}`" style="color: var(--hr-primary); font-weight: 700">
                                            → {{ c.hired_employee.employee_code }}
                                        </RouterLink>
                                    </small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button
                                            v-if="canManage && c.stage === 'APPLIED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 4px 8px; font-size: 12px"
                                            :disabled="busy"
                                            @click="quickStageChange(c, 'SHORTLISTED')"
                                        >
                                            Shortlist
                                        </button>
                                        <button
                                            v-if="canManage && ['APPLIED', 'SHORTLISTED', 'INTERVIEWING'].includes(c.stage)"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 4px 8px; font-size: 12px"
                                            @click="openOfferModal(c)"
                                        >
                                            Issue Offer
                                        </button>
                                        <button
                                            v-if="c.offered_salary_minor > 0 || c.stage === 'OFFERED' || c.stage === 'HIRED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 4px 8px; font-size: 12px"
                                            @click="openOfferPdf(c)"
                                        >
                                            <AppIcon name="print" :size="12" /> Offer PDF
                                        </button>
                                        <button
                                            v-if="canManage && ['SHORTLISTED', 'INTERVIEWING', 'OFFERED'].includes(c.stage)"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 10px; font-size: 12px"
                                            @click="openHireModal(c)"
                                        >
                                            Hire &amp; Onboard
                                        </button>
                                        <button
                                            v-if="canManage && !['HIRED', 'REJECTED'].includes(c.stage)"
                                            type="button"
                                            class="hrd-btn-ghost danger-button"
                                            style="padding: 4px 8px; font-size: 12px"
                                            @click="quickStageChange(c, 'REJECTED')"
                                        >
                                            Reject
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="candidatesPager.page.value"
                    :last-page="candidatesPager.lastPage.value"
                    :total="candidatesPager.total.value"
                    :per-page="candidatesPager.perPage.value"
                    :loading="loading"
                    @page-change="candidatesPager.setPage"
                    @per-page-change="candidatesPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== TAB 3: 3-ROUND INTERVIEWS & SCORECARDS ==================== -->
        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Interview Schedule &amp; Scorecards ({{ interviews.length }})</h2>
                    <p class="hrd-card__sub">All Round 1 (HR), Round 2 (Technical/HOD), and Round 3 (Executive) interviews with competency scores</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading interviews...</span></div>
                <div v-else-if="!interviews.length" class="empty-state">
                    <strong>No interviews scheduled yet.</strong>
                    <span>Open the Candidates tab and click R1 / R2 / R3 on any applicant to schedule or evaluate an interview.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Candidate</th>
                                <th>Job &amp; Round</th>
                                <th>Date, Mode &amp; Panelist</th>
                                <th>Competency Scores</th>
                                <th>Rating</th>
                                <th>Result</th>
                                <th class="number">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="iv in interviewsPager.pagedItems.value" :key="iv.id">
                                <td>
                                    <strong>{{ iv.candidate?.name }}</strong>
                                    <small>{{ iv.candidate?.candidate_code }} · Stage: {{ iv.candidate?.stage }}</small>
                                </td>
                                <td>
                                    <strong>{{ iv.round_title }}</strong>
                                    <small>{{ iv.job_opening?.title }} ({{ iv.job_opening?.department?.name || 'General' }})</small>
                                </td>
                                <td>
                                    <strong>{{ fmtDateTime(iv.scheduled_at) }} · {{ iv.mode }}</strong>
                                    <small>{{ iv.interviewer ? `Panel: ${iv.interviewer.name}` : 'HR Panel' }} {{ iv.location_or_link ? `· ${iv.location_or_link}` : '' }}</small>
                                </td>
                                <td>
                                    <small>Tech: <strong>{{ iv.technical_score }}/10</strong> · Comm: <strong>{{ iv.communication_score }}/10</strong> · Culture: <strong>{{ iv.culture_score }}/10</strong></small>
                                    <small v-if="iv.feedback" style="color: var(--hr-muted)">{{ iv.feedback }}</small>
                                </td>
                                <td style="color: #d97706; font-weight: 700">{{ starsText(iv.rating) }}</td>
                                <td><span class="status" :class="roundBadge(iv.status)">{{ iv.status }}</span></td>
                                <td class="number">
                                    <button
                                        v-if="canManage && iv.candidate?.stage !== 'HIRED'"
                                        type="button"
                                        class="hrd-btn-ghost"
                                        style="padding: 5px 10px; font-size: 12px"
                                        @click="openInterviewModal(candidates.find((x) => x.id === iv.candidate_id) || iv.candidate, iv.round_number)"
                                    >
                                        Update Scorecard
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="interviewsPager.page.value"
                    :last-page="interviewsPager.lastPage.value"
                    :total="interviewsPager.total.value"
                    :per-page="interviewsPager.perPage.value"
                    :loading="loading"
                    @page-change="interviewsPager.setPage"
                    @per-page-change="interviewsPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== MODAL 1: JOB OPENING ==================== -->
        <div v-if="showJobModal" class="modal-backdrop" @click.self="showJobModal = false">
            <div class="detail-modal" style="max-width: 720px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Vacancy Requisition</span>
                        <strong>{{ editingJobId ? 'Edit Job Opening' : 'Post New Job Opening' }}</strong>
                    </div>
                    <button type="button" class="secondary icon-only" @click="showJobModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitJob">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field" style="grid-column: span 2"><label>Job Title *</label><input v-model="jobForm.title" required placeholder="e.g. Senior Accounts Officer / Full-Stack Engineer" /></div>
                        <div class="field">
                            <label>Department</label>
                            <select v-model="jobForm.department_id">
                                <option value="">Select Department</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Designation</label>
                            <select v-model="jobForm.designation_id">
                                <option value="">Select Designation</option>
                                <option v-for="dg in jobModalDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Office Location</label>
                            <select v-model="jobForm.location_id">
                                <option value="">Select Location</option>
                                <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Hiring Manager</label>
                            <select v-model="jobForm.hiring_manager_id">
                                <option value="">Select Manager</option>
                                <option v-for="e in lookups.employees_min" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employment Type</label>
                            <select v-model="jobForm.employment_type">
                                <option value="PERMANENT">Permanent</option>
                                <option value="CONTRACT">Contract</option>
                                <option value="INTERNSHIP">Internship</option>
                                <option value="PART_TIME">Part-Time</option>
                            </select>
                        </div>
                        <div class="field"><label>Vacancies *</label><input v-model.number="jobForm.vacancies" type="number" min="1" required /></div>
                        <div class="field"><label>Budget Min Salary (PKR)</label><input v-model.number="jobForm.salary_min" type="number" min="0" /></div>
                        <div class="field"><label>Budget Max Salary (PKR)</label><input v-model.number="jobForm.salary_max" type="number" min="0" /></div>
                        <div class="field"><label>Min Experience (Years)</label><input v-model.number="jobForm.min_experience_years" type="number" step="0.5" min="0" /></div>
                        <div class="field"><label>Education Required</label><input v-model="jobForm.education_required" placeholder="e.g. BBA / BSCS / ACCA" /></div>
                        <div class="field"><label>Posting Date</label><input v-model="jobForm.posting_date" type="date" /></div>
                        <div class="field"><label>Closing Date</label><input v-model="jobForm.closing_date" type="date" /></div>
                        <div class="field">
                            <label>Status</label>
                            <select v-model="jobForm.status">
                                <option value="OPEN">Open</option>
                                <option value="ON_HOLD">On Hold</option>
                                <option value="FILLED">Filled</option>
                                <option value="CLOSED">Closed</option>
                            </select>
                        </div>
                        <div class="field"><label>Key Skills</label><input v-model="jobForm.skills_required" placeholder="ERP, IFRS, Excel, SQL..." /></div>
                        <div class="field" style="grid-column: span 2"><label>Job Description</label><textarea v-model="jobForm.description" rows="3" placeholder="Core responsibilities and deliverables..."></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showJobModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">{{ editingJobId ? 'Save Changes' : 'Publish Opening' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 2: ADD CANDIDATE ==================== -->
        <div v-if="showCandModal" class="modal-backdrop" @click.self="showCandModal = false">
            <div class="detail-modal" style="max-width: 680px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Applicant Intake</span><strong>Add New Candidate</strong></div>
                    <button type="button" class="secondary icon-only" @click="showCandModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitCandidate">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field" style="grid-column: span 2">
                            <label>Applying for Job Opening *</label>
                            <select v-model="candForm.job_opening_id" required>
                                <option value="">Select Open Job</option>
                                <option v-for="j in openJobs" :key="j.id" :value="j.id">{{ j.job_code }} — {{ j.title }} ({{ j.department?.name || 'General' }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Full Name *</label><input v-model="candForm.name" required placeholder="Candidate full name" /></div>
                        <div class="field"><label>Email</label><input v-model="candForm.email" type="email" placeholder="candidate@email.com" /></div>
                        <div class="field"><label>Phone</label><input v-model="candForm.phone" placeholder="0300-1234567" /></div>
                        <div class="field"><label>CNIC</label><input v-model="candForm.cnic" placeholder="35202-1234567-1" /></div>
                        <div class="field">
                            <label>Source</label>
                            <select v-model="candForm.source">
                                <option value="LINKEDIN">LinkedIn</option>
                                <option value="JOB_PORTAL">Job Portal</option>
                                <option value="REFERRAL">Employee Referral</option>
                                <option value="WALK_IN">Walk-In</option>
                                <option value="AGENCY">Recruitment Agency</option>
                                <option value="OTHER">Other</option>
                            </select>
                        </div>
                        <div class="field"><label>Experience (Years)</label><input v-model.number="candForm.experience_years" type="number" step="0.5" min="0" /></div>
                        <div class="field"><label>Qualification</label><input v-model="candForm.qualification" placeholder="e.g. MBA Finance" /></div>
                        <div class="field"><label>Current Company</label><input v-model="candForm.current_company" placeholder="Current employer" /></div>
                        <div class="field"><label>Current Salary (PKR)</label><input v-model.number="candForm.current_salary" type="number" min="0" /></div>
                        <div class="field"><label>Expected Salary (PKR)</label><input v-model.number="candForm.expected_salary" type="number" min="0" /></div>
                        <div class="field"><label>Notice Period (Days)</label><input v-model.number="candForm.notice_period_days" type="number" min="0" /></div>
                        <div class="field">
                            <label>Initial Rating (0–5)</label>
                            <select v-model.number="candForm.rating">
                                <option :value="0">Unrated</option>
                                <option :value="1">★ (1)</option>
                                <option :value="2">★★ (2)</option>
                                <option :value="3">★★★ (3)</option>
                                <option :value="4">★★★★ (4)</option>
                                <option :value="5">★★★★★ (5)</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Screening Notes</label><textarea v-model="candForm.notes" rows="2"></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showCandModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Add to Pipeline</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 3: 3-ROUND INTERVIEW SCORECARD ==================== -->
        <div v-if="showIntModal && intTargetCandidate" class="modal-backdrop" @click.self="showIntModal = false">
            <div class="detail-modal" style="max-width: 640px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Round {{ intForm.round_number }} Interview &amp; Scorecard</span>
                        <strong>{{ intTargetCandidate.name }} ({{ intTargetCandidate.candidate_code }})</strong>
                    </div>
                    <button type="button" class="secondary icon-only" @click="showIntModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitInterview">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Interview Round *</label>
                            <select v-model.number="intForm.round_number">
                                <option :value="1">Round 1 · HR Screening</option>
                                <option :value="2">Round 2 · Technical / HOD</option>
                                <option :value="3">Round 3 · Executive Final</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Status / Outcome *</label>
                            <select v-model="intForm.status" required>
                                <option value="SCHEDULED">Scheduled</option>
                                <option value="PASSED">Passed</option>
                                <option value="FAILED">Failed (Auto-Rejects Candidate)</option>
                                <option value="SKIPPED">Skipped</option>
                                <option value="NO_SHOW">No-Show</option>
                            </select>
                        </div>
                        <div class="field"><label>Date &amp; Time</label><input v-model="intForm.scheduled_at" type="datetime-local" /></div>
                        <div class="field">
                            <label>Mode</label>
                            <select v-model="intForm.mode">
                                <option value="ONSITE">On-Site</option>
                                <option value="VIDEO">Video Call</option>
                                <option value="PHONE">Phone</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Interviewer / Panelist</label>
                            <select v-model="intForm.interviewer_employee_id">
                                <option value="">Select Employee</option>
                                <option v-for="e in lookups.employees_min" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Meeting Room / Video Link</label><input v-model="intForm.location_or_link" placeholder="Board Room A / Meet link" /></div>
                        <div class="field"><label>Technical Score (0–10)</label><input v-model.number="intForm.technical_score" type="number" min="0" max="10" /></div>
                        <div class="field"><label>Communication Score (0–10)</label><input v-model.number="intForm.communication_score" type="number" min="0" max="10" /></div>
                        <div class="field"><label>Culture Fit (0–10)</label><input v-model.number="intForm.culture_score" type="number" min="0" max="10" /></div>
                        <div class="field">
                            <label>Overall Star Rating (0–5)</label>
                            <select v-model.number="intForm.rating">
                                <option :value="0">Not Rated Yet</option>
                                <option :value="1">★ (1)</option>
                                <option :value="2">★★ (2)</option>
                                <option :value="3">★★★ (3)</option>
                                <option :value="4">★★★★ (4)</option>
                                <option :value="5">★★★★★ (5)</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Panel Feedback &amp; Remarks</label><textarea v-model="intForm.feedback" rows="3" placeholder="Strengths, concerns, recommendation..."></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showIntModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Save Interview</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 4: ISSUE FORMAL JOB OFFER ==================== -->
        <div v-if="showOfferModal && offerTarget" class="modal-backdrop" @click.self="showOfferModal = false">
            <div class="detail-modal" style="max-width: 540px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Employment Offer &amp; Official PDF</span>
                        <strong>Issue Offer to {{ offerTarget.name }}</strong>
                    </div>
                    <button type="button" class="secondary icon-only" @click="showOfferModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitOffer">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Offered Base Salary (PKR) *</label><input v-model.number="offerForm.offered_salary" type="number" min="1" step="0.01" required /></div>
                        <div class="field"><label>Monthly Stipend (PKR)</label><input v-model.number="offerForm.offered_stipend" type="number" min="0" step="0.01" /></div>
                        <div class="field"><label>Proposed Joining Date *</label><input v-model="offerForm.offered_joining_date" type="date" required /></div>
                        <div class="field"><label>Offer Expiry Date</label><input v-model="offerForm.offer_expiry_date" type="date" /></div>
                        <div class="field" style="grid-column: span 2"><label>Offer Terms &amp; Notes</label><textarea v-model="offerForm.offer_notes" rows="3"></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showOfferModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Issue Offer &amp; Unlock PDF</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 5: ONE-CLICK HIRE & ONBOARD ==================== -->
        <div v-if="showHireModal && hireTarget" class="modal-backdrop" @click.self="showHireModal = false">
            <div class="detail-modal" style="max-width: 600px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">One-Click Hire → Employee 360° Onboarding</span>
                        <strong>Hire &amp; Onboard {{ hireTarget.name }}</strong>
                    </div>
                    <button type="button" class="secondary icon-only" @click="showHireModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitHire">
                    <p style="font-size: 13px; color: var(--hr-muted); margin: 0 0 12px">
                        Creates the live Employee record, logs the initial Salary Revision, updates vacancy fill count, and auto-closes the Job Opening once all seats are filled.
                    </p>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Employee Code (blank = auto)</label><input v-model="hireForm.employee_code" placeholder="Auto e.g. EMP-012" /></div>
                        <div class="field"><label>Joining Date *</label><input v-model="hireForm.joining_date" type="date" required /></div>
                        <div class="field"><label>Final Base Salary (PKR) *</label><input v-model.number="hireForm.base_salary" type="number" min="1" step="0.01" required /></div>
                        <div class="field"><label>Monthly Stipend (PKR)</label><input v-model.number="hireForm.stipend" type="number" min="0" step="0.01" /></div>
                        <div class="field">
                            <label>Department</label>
                            <select v-model="hireForm.department_id">
                                <option value="">From Job Opening</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Designation</label>
                            <select v-model="hireForm.designation_id">
                                <option value="">From Job Opening</option>
                                <option v-for="dg in hireModalDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Assigned Shift</label>
                            <select v-model="hireForm.shift_id">
                                <option value="">Default Shift</option>
                                <option v-for="s in lookups.shifts" :key="s.id" :value="s.id">{{ s.name }} ({{ s.start_time }}–{{ s.end_time }})</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Initial Status</label>
                            <select v-model="hireForm.employment_status">
                                <option value="PROBATION">Probation (90 Days)</option>
                                <option value="ACTIVE">Active (Confirmed)</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showHireModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Confirm Hire &amp; Create Employee</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
