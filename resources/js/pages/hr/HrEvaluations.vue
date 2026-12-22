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
const now = new Date();

const activeTab = ref(route.query.tab === 'templates' ? 'templates' : 'evaluations');
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    designations: [],
    employees_min: [],
});
const templates = ref([]);
const evaluations = ref([]);
const templatesPager = useClientPagination(templates, 15);
const evaluationsPager = useClientPagination(evaluations, 15);
const summary = ref({
    total_count: 0,
    avg_score_percent: 0,
    top_performers_count: 0,
    pip_count: 0,
});

const filters = reactive({
    department_id: '',
    designation_id: '',
    employee_id: '',
    review_type: '',
    grade: '',
    status: '',
});

// Appraisal Create/Edit Modal
const showEvalModal = ref(false);
const editingEvalId = ref(null);
const evalDeptId = ref('');
const evalForm = reactive({
    employee_id: '',
    template_id: '',
    reviewer_employee_id: '',
    cycle_label: `FY ${now.getFullYear()}-${now.getFullYear() + 1} Annual Review`,
    review_type: 'ANNUAL',
    period_from: `${now.getFullYear()}-01-01`,
    period_to: localDateString(),
    evaluation_date: localDateString(),
    recommended_action: 'NONE',
    status: 'FINALIZED',
    strengths: '',
    improvements: '',
    reviewer_comments: '',
    scores: [],
});

// KPI Template Builder Modal
const showTplModal = ref(false);
const editingTplId = ref(null);
const tplForm = reactive({
    code: '',
    name: '',
    department_id: '',
    description: '',
    is_active: true,
    criteria: [],
});

watch(
    () => route.query.tab,
    (t) => {
        activeTab.value = t === 'templates' ? 'templates' : 'evaluations';
    }
);

function switchTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/hr/evaluations', query: tab === 'templates' ? { tab: 'templates' } : {} });
}

// Cascading Dropdowns (Department -> Designation -> Employee)
const filterDesignations = computed(() =>
    filters.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(filters.department_id))
        : lookups.value.designations
);

const filterEmployees = computed(() =>
    lookups.value.employees_min.filter((e) => {
        if (filters.department_id && String(e.department_id) !== String(filters.department_id)) return false;
        if (filters.designation_id && String(e.designation_id) !== String(filters.designation_id)) return false;
        return true;
    })
);

const evalEmployees = computed(() =>
    evalDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(evalDeptId.value))
        : lookups.value.employees_min
);

const availableTemplatesForModal = computed(() => {
    const active = templates.value.filter((t) => t.is_active !== false);
    const selectedEmp = lookups.value.employees_min.find((e) => String(e.id) === String(evalForm.employee_id));
    const deptId = selectedEmp?.department_id || evalDeptId.value;
    if (!deptId) return active;
    return active.filter((t) => !t.department_id || String(t.department_id) === String(deptId));
});

watch(
    () => filters.department_id,
    () => {
        if (filters.designation_id && !filterDesignations.value.some((d) => String(d.id) === String(filters.designation_id))) {
            filters.designation_id = '';
        }
        if (filters.employee_id && !filterEmployees.value.some((e) => String(e.id) === String(filters.employee_id))) {
            filters.employee_id = '';
        }
    }
);

watch(
    () => filters.designation_id,
    () => {
        if (filters.employee_id && !filterEmployees.value.some((e) => String(e.id) === String(filters.employee_id))) {
            filters.employee_id = '';
        }
    }
);

watch(evalDeptId, () => {
    if (evalForm.employee_id && !evalEmployees.value.some((e) => String(e.id) === String(evalForm.employee_id))) {
        evalForm.employee_id = '';
    }
});

// Live Score & Automatic Grade Computation
const liveScoreSummary = computed(() => {
    let totalWeight = 0;
    let weightedSum = 0;
    for (const row of evalForm.scores) {
        const w = Math.max(0, Number(row.weight || 0));
        const max = Math.max(1, Number(row.max_score || 5));
        const sc = Math.min(max, Math.max(0, Number(row.score || 0)));
        totalWeight += w;
        weightedSum += (sc / max) * w;
    }
    const pct = totalWeight > 0 ? Math.round((weightedSum / totalWeight) * 10000) / 100 : 0;
    let grade = 'UNSATISFACTORY';
    if (pct >= 90) grade = 'OUTSTANDING';
    else if (pct >= 80) grade = 'EXCEEDS_EXPECTATIONS';
    else if (pct >= 70) grade = 'MEETS_EXPECTATIONS';
    else if (pct >= 55) grade = 'NEEDS_IMPROVEMENT';

    return { totalWeight: Math.round(totalWeight * 100) / 100, percent: pct, grade };
});

const tplTotalWeight = computed(() =>
    Math.round(tplForm.criteria.reduce((sum, c) => sum + Number(c.weight || 0), 0) * 100) / 100
);

const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const gradeLabel = (g) => {
    const map = {
        OUTSTANDING: 'A+ · Outstanding',
        EXCEEDS_EXPECTATIONS: 'A · Exceeds Expectations',
        MEETS_EXPECTATIONS: 'B · Meets Expectations',
        NEEDS_IMPROVEMENT: 'C · Needs Improvement',
        UNSATISFACTORY: 'D · Unsatisfactory',
    };
    return map[g] || g || '—';
};
const gradeBadge = (g) => {
    if (g === 'OUTSTANDING' || g === 'EXCEEDS_EXPECTATIONS') return 'success';
    if (g === 'MEETS_EXPECTATIONS') return 'info';
    if (g === 'NEEDS_IMPROVEMENT') return 'warning';
    return 'danger';
};
const actionLabel = (a) => String(a || 'NONE').replaceAll('_', ' ');

async function loadLookups() {
    try {
        const res = await api.get('/hr/settings/overview');
        const d = res.data.data || {};
        lookups.value = {
            departments: d.departments || [],
            designations: d.designations || [],
            employees_min: d.employees_min || [],
        };
    } catch {
        // Non-blocking
    }
}

async function loadTemplates() {
    try {
        const res = await api.get('/hr/evaluation-templates');
        templates.value = res.data.data || [];
    } catch {
        templates.value = [];
    }
}

async function loadEvaluations() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/hr/evaluations', { params });
        summary.value = res.data.data?.summary || summary.value;
        evaluations.value = res.data.data?.data || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load performance evaluations.';
    } finally {
        loading.value = false;
    }
}

function resetFilters() {
    Object.assign(filters, {
        department_id: '',
        designation_id: '',
        employee_id: '',
        review_type: '',
        grade: '',
        status: '',
    });
    loadEvaluations();
}

function applyTemplateToScores(tplId) {
    const tpl = templates.value.find((t) => String(t.id) === String(tplId));
    if (!tpl || !Array.isArray(tpl.criteria_json)) return;
    evalForm.scores = tpl.criteria_json.map((c, idx) => ({
        key: c.key || `kpi_${idx + 1}`,
        category: c.category || 'Core Competency',
        title: c.title,
        weight: Number(c.weight || 20),
        max_score: Number(c.max_score || 5),
        score: Math.min(Number(c.max_score || 5), 4),
        comment: '',
    }));
}

function openNewEvaluationModal() {
    editingEvalId.value = null;
    evalDeptId.value = '';
    const defaultTpl = templates.value.find((t) => t.is_active !== false) || null;
    Object.assign(evalForm, {
        employee_id: '',
        template_id: defaultTpl ? defaultTpl.id : '',
        reviewer_employee_id: '',
        cycle_label: `FY ${now.getFullYear()}-${now.getFullYear() + 1} Annual Review`,
        review_type: 'ANNUAL',
        period_from: `${now.getFullYear()}-01-01`,
        period_to: localDateString(),
        evaluation_date: localDateString(),
        recommended_action: 'NONE',
        status: 'FINALIZED',
        strengths: '',
        improvements: '',
        reviewer_comments: '',
        scores: [],
    });
    if (defaultTpl) {
        applyTemplateToScores(defaultTpl.id);
    } else {
        evalForm.scores = [
            { key: 'kpi_1', category: 'Delivery', title: 'Goal Achievement & Work Quality', weight: 40, max_score: 5, score: 4, comment: '' },
            { key: 'kpi_2', category: 'Competency', title: 'Domain Expertise & Problem Solving', weight: 30, max_score: 5, score: 4, comment: '' },
            { key: 'kpi_3', category: 'Culture', title: 'Attendance, Teamwork & Ownership', weight: 30, max_score: 5, score: 4, comment: '' },
        ];
    }
    showEvalModal.value = true;
}

function openEditEvaluationModal(ev) {
    editingEvalId.value = ev.id;
    evalDeptId.value = ev.employee?.department_id || '';
    Object.assign(evalForm, {
        employee_id: ev.employee_id,
        template_id: ev.template_id || '',
        reviewer_employee_id: ev.reviewer_employee_id || '',
        cycle_label: ev.cycle_label,
        review_type: ev.review_type,
        period_from: fmtDate(ev.period_from),
        period_to: fmtDate(ev.period_to),
        evaluation_date: fmtDate(ev.evaluation_date),
        recommended_action: ev.recommended_action || 'NONE',
        status: ev.status === 'DRAFT' ? 'DRAFT' : 'FINALIZED',
        strengths: ev.strengths || '',
        improvements: ev.improvements || '',
        reviewer_comments: ev.reviewer_comments || '',
        scores: (ev.scores_json || []).map((s, idx) => ({
            key: s.key || `kpi_${idx + 1}`,
            category: s.category || 'Core Competency',
            title: s.title,
            weight: Number(s.weight || 20),
            max_score: Number(s.max_score || 5),
            score: Number(s.score || 0),
            comment: s.comment || '',
        })),
    });
    showEvalModal.value = true;
}

function addEvalCriterionRow() {
    evalForm.scores.push({
        key: `kpi_${evalForm.scores.length + 1}`,
        category: 'KPI',
        title: '',
        weight: 10,
        max_score: 5,
        score: 4,
        comment: '',
    });
}

function removeEvalCriterionRow(idx) {
    if (evalForm.scores.length > 1) {
        evalForm.scores.splice(idx, 1);
    }
}

async function submitEvaluation() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            employee_id: Number(evalForm.employee_id),
            template_id: evalForm.template_id ? Number(evalForm.template_id) : null,
            reviewer_employee_id: evalForm.reviewer_employee_id ? Number(evalForm.reviewer_employee_id) : null,
            cycle_label: evalForm.cycle_label,
            review_type: evalForm.review_type,
            period_from: evalForm.period_from,
            period_to: evalForm.period_to,
            evaluation_date: evalForm.evaluation_date,
            recommended_action: evalForm.recommended_action,
            status: evalForm.status,
            strengths: evalForm.strengths || null,
            improvements: evalForm.improvements || null,
            reviewer_comments: evalForm.reviewer_comments || null,
            scores: evalForm.scores,
        };
        const res = editingEvalId.value
            ? await api.put(`/hr/evaluations/${editingEvalId.value}`, payload)
            : await api.post('/hr/evaluations', payload);
        success.value = res.data.message || 'Performance evaluation saved.';
        showEvalModal.value = false;
        await Promise.all([loadEvaluations(), loadTemplates()]);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save performance evaluation.';
    } finally {
        busy.value = false;
    }
}

async function openEvaluationPdf(ev) {
    try {
        const res = await api.get(`/hr/evaluations/${ev.id}/report/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate Performance Appraisal PDF.';
    }
}

// KPI Templates Builder Actions
function openNewTemplateModal() {
    editingTplId.value = null;
    Object.assign(tplForm, {
        code: '',
        name: '',
        department_id: '',
        description: '',
        is_active: true,
        criteria: [
            { category: 'Job Delivery', title: 'KPI Target Achievement & Output Volume', description: '', weight: 30, max_score: 5 },
            { category: 'Quality', title: 'Accuracy, Quality & Attention to Detail', description: '', weight: 25, max_score: 5 },
            { category: 'Competency', title: 'Technical Skill & Problem Ownership', description: '', weight: 25, max_score: 5 },
            { category: 'Discipline', title: 'Punctuality, Collaboration & Compliance', description: '', weight: 20, max_score: 5 },
        ],
    });
    showTplModal.value = true;
}

function openEditTemplateModal(tpl) {
    editingTplId.value = tpl.id;
    Object.assign(tplForm, {
        code: tpl.code,
        name: tpl.name,
        department_id: tpl.department_id || '',
        description: tpl.description || '',
        is_active: tpl.is_active !== false,
        criteria: (tpl.criteria_json || []).map((c) => ({
            category: c.category || 'Core Competency',
            title: c.title || '',
            description: c.description || '',
            weight: Number(c.weight || 0),
            max_score: Number(c.max_score || 5),
        })),
    });
    showTplModal.value = true;
}

function addTplCriterion() {
    tplForm.criteria.push({
        category: 'Core Competency',
        title: '',
        description: '',
        weight: 10,
        max_score: 5,
    });
}

function distributeWeightsEqually() {
    const n = tplForm.criteria.length;
    if (!n) return;
    const base = Math.floor((100 / n) * 100) / 100;
    let used = 0;
    tplForm.criteria.forEach((c, idx) => {
        if (idx === n - 1) {
            c.weight = Math.round((100 - used) * 100) / 100;
        } else {
            c.weight = base;
            used += base;
        }
    });
}

async function submitTemplate() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            code: tplForm.code,
            name: tplForm.name,
            department_id: tplForm.department_id ? Number(tplForm.department_id) : null,
            description: tplForm.description || null,
            is_active: tplForm.is_active,
            criteria: tplForm.criteria,
        };
        const res = editingTplId.value
            ? await api.put(`/hr/evaluation-templates/${editingTplId.value}`, payload)
            : await api.post('/hr/evaluation-templates', payload);
        success.value = res.data.message || 'KPI template saved.';
        showTplModal.value = false;
        await loadTemplates();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save KPI template.';
    } finally {
        busy.value = false;
    }
}

async function deleteTemplate(tpl) {
    if (!confirm(`Delete or deactivate template "${tpl.name}"?`)) return;
    try {
        const res = await api.delete(`/hr/evaluation-templates/${tpl.id}`);
        success.value = res.data.message || 'Template removed.';
        await loadTemplates();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to remove template.';
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadTemplates(), loadEvaluations()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="award" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Performance Evaluations &amp; KPI Scorecards</h1>
                    <p class="hrd-toolbar__sub">
                        Weighted 100% KPI appraisal templates, probation &amp; annual reviews, automatic grade scoring &amp; printable FPDF scorecards
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/hr/warnings" class="hrd-btn-ghost">
                    <AppIcon name="alert" :size="14" /> Warnings
                </RouterLink>
                <button v-if="can('hr.discipline')" type="button" class="hrd-btn-ghost" @click="openNewTemplateModal">
                    <AppIcon name="settings" :size="14" /> New KPI Template
                </button>
                <button v-if="can('hr.discipline')" type="button" class="hrd-btn-primary" @click="openNewEvaluationModal">
                    <AppIcon name="plus" :size="14" /> New Appraisal
                </button>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 4 KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))">
            <button
                type="button"
                class="hrd-kpi hrd-kpi--primary"
                :class="{ active: !filters.grade }"
                @click="
                    filters.grade = '';
                    switchTab('evaluations');
                    loadEvaluations();
                "
            >
                <span class="hrd-kpi__icon"><AppIcon name="file" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.total_count }}</span>
                    <span class="hrd-kpi__label">Total Appraisals</span>
                    <span class="hrd-kpi__hint">{{ templates.length }} active KPI templates</span>
                </div>
            </button>

            <div class="hrd-kpi hrd-kpi--indigo" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="report" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.avg_score_percent }}%</span>
                    <span class="hrd-kpi__label">Company Avg Score</span>
                    <span class="hrd-kpi__hint">Weighted KPI benchmark</span>
                </div>
            </div>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--success"
                :class="{ active: filters.grade === 'OUTSTANDING' }"
                @click="
                    filters.grade = filters.grade === 'OUTSTANDING' ? '' : 'OUTSTANDING';
                    switchTab('evaluations');
                    loadEvaluations();
                "
            >
                <span class="hrd-kpi__icon"><AppIcon name="award" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.top_performers_count }}</span>
                    <span class="hrd-kpi__label">Top Performers (A+ / A)</span>
                    <span class="hrd-kpi__hint">Increment &amp; promotion pool</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--warning"
                :class="{ active: filters.grade === 'NEEDS_IMPROVEMENT' }"
                @click="
                    filters.grade = filters.grade === 'NEEDS_IMPROVEMENT' ? '' : 'NEEDS_IMPROVEMENT';
                    switchTab('evaluations');
                    loadEvaluations();
                "
            >
                <span class="hrd-kpi__icon"><AppIcon name="alert" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.pip_count }}</span>
                    <span class="hrd-kpi__label">Coaching / PIP Needed</span>
                    <span class="hrd-kpi__hint">Score below 70% threshold</span>
                </div>
            </button>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: activeTab === 'evaluations' }" @click="switchTab('evaluations')">
                <AppIcon name="award" :size="14" /> Performance Appraisals ({{ evaluations.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'templates' }" @click="switchTab('templates')">
                <AppIcon name="settings" :size="14" /> KPI Evaluation Templates ({{ templates.length }})
            </button>
        </div>

        <!-- TAB 1: Evaluations Register -->
        <template v-if="activeTab === 'evaluations'">
            <section class="hr-filter-card">
                <div class="hr-filter-head">
                    <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Performance Appraisals</div>
                    <div style="display: flex; gap: 8px">
                        <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                        <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadEvaluations">Apply</button>
                    </div>
                </div>
                <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                    <div class="field">
                        <label>Department</label>
                        <select v-model="filters.department_id" @change="loadEvaluations">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="filters.designation_id" @change="loadEvaluations">
                            <option value="">All Designations</option>
                            <option v-for="dg in filterDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Employee</label>
                        <select v-model="filters.employee_id" @change="loadEvaluations">
                            <option value="">All Employees</option>
                            <option v-for="e in filterEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Review Type</label>
                        <select v-model="filters.review_type" @change="loadEvaluations">
                            <option value="">All Review Types</option>
                            <option value="ANNUAL">Annual Review</option>
                            <option value="PROBATION">Probation Confirmation</option>
                            <option value="QUARTERLY">Quarterly Review</option>
                            <option value="MID_YEAR">Mid-Year Review</option>
                            <option value="PROMOTION">Promotion Assessment</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Grade</label>
                        <select v-model="filters.grade" @change="loadEvaluations">
                            <option value="">All Grades</option>
                            <option value="OUTSTANDING">A+ · Outstanding (≥90%)</option>
                            <option value="EXCEEDS_EXPECTATIONS">A · Exceeds Expectations (80–89%)</option>
                            <option value="MEETS_EXPECTATIONS">B · Meets Expectations (70–79%)</option>
                            <option value="NEEDS_IMPROVEMENT">C · Needs Improvement (55–69%)</option>
                            <option value="UNSATISFACTORY">D · Unsatisfactory (&lt;55%)</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <select v-model="filters.status" @change="loadEvaluations">
                            <option value="">All Statuses</option>
                            <option value="DRAFT">Draft</option>
                            <option value="FINALIZED">Finalized</option>
                            <option value="ACKNOWLEDGED">Acknowledged</option>
                        </select>
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Performance Appraisal Scorecards ({{ evaluations.length }})</h2>
                        <p class="hrd-card__sub">Weighted KPI evaluations linked to 360° employee dossiers and ESS acknowledgement</p>
                    </div>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div v-if="loading" class="dashboard-loading">
                        <span class="spinner dark"></span>
                        <span>Loading performance appraisals...</span>
                    </div>
                    <div v-else-if="!evaluations.length" class="empty-state">
                        <strong>No performance evaluations found.</strong>
                        <span>Click "New Appraisal" above to conduct a probation, quarterly, or annual KPI review.</span>
                    </div>
                    <div v-else class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Appraisal #</th>
                                    <th>Employee</th>
                                    <th>Cycle &amp; Period</th>
                                    <th>Reviewer</th>
                                    <th>Weighted Score</th>
                                    <th>Grade &amp; Action</th>
                                    <th>Status</th>
                                    <th class="number">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="ev in evaluationsPager.pagedItems.value" :key="ev.id">
                                    <td>
                                        <strong>{{ ev.evaluation_number }}</strong>
                                        <small>{{ fmtDate(ev.evaluation_date) }}</small>
                                    </td>
                                    <td>
                                        <RouterLink
                                            v-if="ev.employee"
                                            :to="`/hr/employees/${ev.employee.id}`"
                                            style="font-weight: 700; color: var(--hr-primary); text-decoration: none"
                                        >
                                            {{ ev.employee.name }}
                                        </RouterLink>
                                        <small>{{ ev.employee?.employee_code }} · {{ ev.employee?.department?.name || 'General' }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ ev.cycle_label }}</strong>
                                        <small>{{ ev.review_type }} · {{ fmtDate(ev.period_from) }} → {{ fmtDate(ev.period_to) }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ ev.reviewer?.name || 'HR Committee' }}</strong>
                                        <small v-if="ev.template">{{ ev.template.name }}</small>
                                    </td>
                                    <td>
                                        <div style="min-width: 120px">
                                            <strong>{{ Number(ev.overall_score_percent || 0).toFixed(1) }}%</strong>
                                            <div class="hr-comp-track" style="margin-top: 5px">
                                                <div
                                                    class="hr-comp-fill"
                                                    :class="ev.overall_score_percent >= 80 ? 'high' : ev.overall_score_percent >= 65 ? 'mid' : 'low'"
                                                    :style="{ width: Math.min(100, Number(ev.overall_score_percent || 0)) + '%' }"
                                                ></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="status" :class="gradeBadge(ev.grade)">{{ gradeLabel(ev.grade) }}</span>
                                        <small v-if="ev.recommended_action && ev.recommended_action !== 'NONE'" style="margin-top: 3px">
                                            Rec: {{ actionLabel(ev.recommended_action) }}
                                        </small>
                                    </td>
                                    <td>
                                        <span
                                            class="status"
                                            :class="ev.status === 'ACKNOWLEDGED' ? 'success' : ev.status === 'FINALIZED' ? 'info' : 'warning'"
                                        >
                                            {{ ev.status }}
                                        </span>
                                    </td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button
                                                v-if="can('hr.discipline') && ev.status !== 'ACKNOWLEDGED'"
                                                type="button"
                                                class="hrd-btn-ghost"
                                                style="padding: 5px 10px"
                                                @click="openEditEvaluationModal(ev)"
                                            >
                                                <AppIcon name="edit" :size="13" /> Edit
                                            </button>
                                            <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openEvaluationPdf(ev)">
                                                <AppIcon name="print" :size="13" /> Scorecard PDF
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="evaluationsPager.page.value" :last-page="evaluationsPager.lastPage.value" :total="evaluationsPager.total.value" :per-page="evaluationsPager.perPage.value" :loading="loading" @page-change="evaluationsPager.setPage" @per-page-change="evaluationsPager.setPerPage" />
                </div>
            </section>
        </template>

        <!-- TAB 2: KPI Evaluation Templates Builder -->
        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Weighted KPI Evaluation Templates ({{ templates.length }})</h2>
                    <p class="hrd-card__sub">Standardize department or company-wide competencies whose weights sum to 100%</p>
                </div>
                <button v-if="can('hr.discipline')" type="button" class="hrd-btn-primary" @click="openNewTemplateModal">
                    <AppIcon name="plus" :size="14" /> Create Template
                </button>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="!templates.length" class="empty-state">
                    <strong>No KPI evaluation templates configured yet.</strong>
                    <span>Create reusable 100%-weighted KPI templates for General Staff, Engineering, Sales, or Leadership reviews.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Template Name &amp; Scope</th>
                                <th>KPI Breakdown</th>
                                <th class="number">Used</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="tpl in templatesPager.pagedItems.value" :key="tpl.id">
                                <td><strong>{{ tpl.code }}</strong></td>
                                <td>
                                    <strong>{{ tpl.name }}</strong>
                                    <small>{{ tpl.department ? `Dept: ${tpl.department.name}` : 'Company-Wide Template' }}</small>
                                </td>
                                <td>
                                    <div style="display: flex; flex-wrap: wrap; gap: 5px">
                                        <span
                                            v-for="(c, idx) in tpl.criteria_json || []"
                                            :key="idx"
                                            class="hrd-chip hrd-chip--primary"
                                            style="font-weight: 600"
                                        >
                                            {{ c.title }} ({{ c.weight }}%)
                                        </span>
                                    </div>
                                </td>
                                <td class="number"><strong>{{ tpl.evaluations_count || 0 }}</strong></td>
                                <td>
                                    <span class="status" :class="tpl.is_active ? 'success' : 'neutral'">
                                        {{ tpl.is_active ? 'ACTIVE' : 'INACTIVE' }}
                                    </span>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="can('hr.discipline')" type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openEditTemplateModal(tpl)">
                                            <AppIcon name="edit" :size="13" /> Edit
                                        </button>
                                        <button
                                            v-if="can('hr.discipline')"
                                            type="button"
                                            class="secondary icon-only danger-button"
                                            @click="deleteTemplate(tpl)"
                                        >
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="templatesPager.page.value" :last-page="templatesPager.lastPage.value" :total="templatesPager.total.value" :per-page="templatesPager.perPage.value" @page-change="templatesPager.setPage" @per-page-change="templatesPager.setPerPage" />
            </div>
        </section>

        <!-- Modal: Create / Edit Performance Evaluation -->
        <div v-if="showEvalModal" class="modal-backdrop" @click.self="showEvalModal = false">
            <div class="detail-modal" style="max-width: 880px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Performance Management</span>
                        <strong>{{ editingEvalId ? 'Update Performance Appraisal' : 'New Performance Appraisal Scorecard' }}</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="showEvalModal = false"><AppIcon name="close" :size="14" /></button>
                </div>

                <form class="hr-modal-body" @submit.prevent="submitEvaluation">
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Filter Department</label>
                            <select v-model="evalDeptId">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="evalForm.employee_id" required>
                                <option value="">Select Employee</option>
                                <option v-for="e in evalEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Reviewer / Line Manager</label>
                            <select v-model="evalForm.reviewer_employee_id">
                                <option value="">Auto (Reporting Manager / HR)</option>
                                <option v-for="e in lookups.employees_min" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                            </select>
                        </div>

                        <div class="field">
                            <label>Load KPI Template</label>
                            <select v-model="evalForm.template_id" @change="applyTemplateToScores(evalForm.template_id)">
                                <option value="">Custom Scorecard</option>
                                <option v-for="t in availableTemplatesForModal" :key="t.id" :value="t.id">{{ t.code }} — {{ t.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Review Cycle Label *</label>
                            <input v-model="evalForm.cycle_label" required placeholder="FY 2026-2027 Annual Review" />
                        </div>
                        <div class="field">
                            <label>Review Type *</label>
                            <select v-model="evalForm.review_type" required>
                                <option value="ANNUAL">Annual Review</option>
                                <option value="PROBATION">Probation Confirmation</option>
                                <option value="QUARTERLY">Quarterly Review</option>
                                <option value="MID_YEAR">Mid-Year Review</option>
                                <option value="PROMOTION">Promotion Assessment</option>
                            </select>
                        </div>

                        <div class="field">
                            <label>Period From *</label>
                            <input v-model="evalForm.period_from" type="date" required />
                        </div>
                        <div class="field">
                            <label>Period To *</label>
                            <input v-model="evalForm.period_to" type="date" required />
                        </div>
                        <div class="field">
                            <label>Evaluation Date *</label>
                            <input v-model="evalForm.evaluation_date" type="date" required />
                        </div>
                    </div>

                    <!-- Live Weighted Score Banner -->
                    <div
                        style="margin: 14px 0 10px; padding: 12px 16px; border-radius: 12px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt); display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap"
                    >
                        <div>
                            <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; color: var(--hr-muted)">
                                Live Weighted KPI Score (Total Weight: {{ liveScoreSummary.totalWeight }}%)
                            </div>
                            <div style="display: flex; align-items: center; gap: 10px; margin-top: 4px">
                                <strong style="font-size: 22px; color: var(--hr-text)">{{ liveScoreSummary.percent.toFixed(2) }}%</strong>
                                <span class="status" :class="gradeBadge(liveScoreSummary.grade)">{{ gradeLabel(liveScoreSummary.grade) }}</span>
                            </div>
                        </div>
                        <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="addEvalCriterionRow">
                            <AppIcon name="plus" :size="13" /> Add KPI Criterion
                        </button>
                    </div>

                    <!-- Interactive KPI Rating Matrix -->
                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin-bottom: 14px">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width: 18%">Category</th>
                                    <th style="width: 28%">KPI / Competency *</th>
                                    <th style="width: 11%">Weight %</th>
                                    <th style="width: 20%">Rating (0–Max)</th>
                                    <th style="width: 19%">Comment</th>
                                    <th style="width: 4%"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(row, idx) in evalForm.scores" :key="idx">
                                    <td><input v-model="row.category" placeholder="Delivery" /></td>
                                    <td><input v-model="row.title" required placeholder="KPI criterion title" /></td>
                                    <td><input v-model.number="row.weight" type="number" min="1" max="100" step="0.5" required /></td>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 6px">
                                            <input
                                                v-model.number="row.score"
                                                type="number"
                                                min="0"
                                                :max="row.max_score || 5"
                                                step="0.5"
                                                required
                                                style="width: 72px"
                                            />
                                            <span style="font-size: 12.5px; color: var(--hr-muted); font-weight: 700">/ {{ row.max_score || 5 }}</span>
                                        </div>
                                    </td>
                                    <td><input v-model="row.comment" placeholder="Optional note" /></td>
                                    <td>
                                        <button
                                            v-if="evalForm.scores.length > 1"
                                            type="button"
                                            class="secondary icon-only danger-button"
                                            @click="removeEvalCriterionRow(idx)"
                                        >
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Recommended HR Action</label>
                            <select v-model="evalForm.recommended_action">
                                <option value="NONE">No Immediate Action</option>
                                <option value="CONFIRM_PROBATION">Confirm Probation Employment</option>
                                <option value="SALARY_INCREMENT">Recommend Salary Increment</option>
                                <option value="PROMOTION">Recommend Grade Promotion</option>
                                <option value="PIP_TRAINING">Place on Coaching / PIP Plan</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Appraisal Stage</label>
                            <select v-model="evalForm.status">
                                <option value="FINALIZED">Finalized (Visible in Employee ESS Portal)</option>
                                <option value="DRAFT">Save as Draft (HR / Manager Only)</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Key Strengths &amp; Achievements</label>
                            <textarea v-model="evalForm.strengths" rows="2" placeholder="Notable deliverables and leadership demonstrated..."></textarea>
                        </div>
                        <div class="field">
                            <label>Development Areas &amp; Next-Cycle Goals</label>
                            <textarea v-model="evalForm.improvements" rows="2" placeholder="Targeted skills or KPIs to strengthen..."></textarea>
                        </div>
                        <div class="field" style="grid-column: 1 / -1">
                            <label>Overall Reviewer Summary</label>
                            <textarea v-model="evalForm.reviewer_comments" rows="2" placeholder="Executive appraisal summary for the official PDF scorecard..."></textarea>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showEvalModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">
                            {{ busy ? 'Saving Appraisal...' : editingEvalId ? 'Update Appraisal' : 'Save Scorecard' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal: Create / Edit KPI Template -->
        <div v-if="showTplModal" class="modal-backdrop" @click.self="showTplModal = false">
            <div class="detail-modal" style="max-width: 820px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">KPI Framework Builder</span>
                        <strong>{{ editingTplId ? 'Edit KPI Evaluation Template' : 'Create KPI Evaluation Template' }}</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="showTplModal = false"><AppIcon name="close" :size="14" /></button>
                </div>

                <form class="hr-modal-body" @submit.prevent="submitTemplate">
                    <div class="form-grid" style="grid-template-columns: 1fr 2fr 1.3fr">
                        <div class="field">
                            <label>Template Code *</label>
                            <input v-model="tplForm.code" required maxlength="30" placeholder="TPL-SALES" />
                        </div>
                        <div class="field">
                            <label>Template Name *</label>
                            <input v-model="tplForm.name" required maxlength="150" placeholder="Sales & Revenue KPI Scorecard" />
                        </div>
                        <div class="field">
                            <label>Target Department</label>
                            <select v-model="tplForm.department_id">
                                <option value="">Company-Wide (All Depts)</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: 1 / -1">
                            <label>Description</label>
                            <input v-model="tplForm.description" maxlength="500" placeholder="Optional guidance for managers conducting this review" />
                        </div>
                    </div>

                    <div
                        style="margin: 14px 0 10px; padding: 10px 14px; border-radius: 10px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt); display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap"
                    >
                        <div>
                            <strong style="font-size: 13.5px">Total KPI Weight: </strong>
                            <span
                                class="status"
                                :class="Math.abs(tplTotalWeight - 100) <= 0.5 ? 'success' : 'danger'"
                            >
                                {{ tplTotalWeight }}% / 100%
                            </span>
                        </div>
                        <div style="display: flex; gap: 8px">
                            <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="distributeWeightsEqually">
                                Distribute 100% Equally
                            </button>
                            <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="addTplCriterion">
                                <AppIcon name="plus" :size="13" /> Add Criterion
                            </button>
                        </div>
                    </div>

                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin-bottom: 12px">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width: 22%">Category</th>
                                    <th style="width: 46%">Criterion Title *</th>
                                    <th style="width: 14%">Weight % *</th>
                                    <th style="width: 13%">Max Score</th>
                                    <th style="width: 5%"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(c, idx) in tplForm.criteria" :key="idx">
                                    <td><input v-model="c.category" placeholder="Competency" /></td>
                                    <td><input v-model="c.title" required placeholder="e.g. Monthly Sales Quota Attainment" /></td>
                                    <td><input v-model.number="c.weight" type="number" min="1" max="100" step="0.5" required /></td>
                                    <td><input v-model.number="c.max_score" type="number" min="1" max="10" required /></td>
                                    <td>
                                        <button
                                            v-if="tplForm.criteria.length > 1"
                                            type="button"
                                            class="secondary icon-only danger-button"
                                            @click="tplForm.criteria.splice(idx, 1)"
                                        >
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; cursor: pointer">
                        <input v-model="tplForm.is_active" type="checkbox" style="width: auto" />
                        Template is Active for New Appraisals
                    </label>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showTplModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy || Math.abs(tplTotalWeight - 100) > 0.5">
                            {{ busy ? 'Saving Template...' : 'Save KPI Template' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
