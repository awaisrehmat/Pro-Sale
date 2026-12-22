<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    designations: [],
    warning_reasons: [],
    employees_min: [],
});

const summary = ref({
    total_count: 0,
    first_count: 0,
    second_count: 0,
    final_count: 0,
    acknowledged_count: 0,
});
const warnings = ref([]);
const warningsPager = useClientPagination(warnings, 15);

const filters = reactive({
    department_id: '',
    designation_id: '',
    employee_id: '',
    warning_level: '',
    status: '',
    search: '',
});

// Issue Warning Modal
const showIssueModal = ref(false);
const issueDeptId = ref('');
const escalation = ref({ prior_active_count: 0, recommended_level: 'FIRST' });
const loadingEscalation = ref(false);
const issueForm = reactive({
    employee_id: '',
    warning_reason_id: '',
    override_level: false,
    warning_level: 'FIRST',
    severity: 'MODERATE',
    subject: '',
    incident_date: localDateString(),
    issue_date: localDateString(),
    fine: '',
    description: '',
    corrective_action: '',
    terminate_employee: false,
});

// View / Acknowledge / Revoke Modals
const viewingWarning = ref(null);
const ackTarget = ref(null);
const ackResponse = ref('');
const revokeTarget = ref(null);
const revokeReason = ref('');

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

const issueEmployees = computed(() =>
    issueDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(issueDeptId.value))
        : lookups.value.employees_min
);

const effectiveIssueLevel = computed(() =>
    issueForm.override_level ? issueForm.warning_level : escalation.value.recommended_level
);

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

watch(issueDeptId, () => {
    if (issueForm.employee_id && !issueEmployees.value.some((e) => String(e.id) === String(issueForm.employee_id))) {
        issueForm.employee_id = '';
    }
});

watch(
    () => issueForm.employee_id,
    async (empId) => {
        if (!empId) {
            escalation.value = { prior_active_count: 0, recommended_level: 'FIRST' };
            issueForm.warning_level = 'FIRST';
            return;
        }
        loadingEscalation.value = true;
        try {
            const res = await api.get(`/hr/warnings/escalation-preview/${empId}`);
            escalation.value = res.data.data || { prior_active_count: 0, recommended_level: 'FIRST' };
            if (!issueForm.override_level) {
                issueForm.warning_level = escalation.value.recommended_level;
            }
        } catch {
            escalation.value = { prior_active_count: 0, recommended_level: 'FIRST' };
        } finally {
            loadingEscalation.value = false;
        }
    }
);

watch(
    () => issueForm.warning_reason_id,
    (reasonId) => {
        if (!reasonId) return;
        const found = lookups.value.warning_reasons.find((r) => String(r.id) === String(reasonId));
        if (found) {
            issueForm.severity = found.severity || 'MODERATE';
            if (!issueForm.subject.trim()) {
                issueForm.subject = found.name;
            }
        }
    }
);

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const levelLabel = (lvl) => {
    if (lvl === 'FIRST') return 'First Warning';
    if (lvl === 'SECOND') return 'Second Warning';
    if (lvl === 'FINAL_TERMINATION') return 'Final / Termination';
    return lvl || '—';
};
const levelBadge = (lvl) => {
    if (lvl === 'FIRST') return 'warning';
    if (lvl === 'SECOND') return 'info';
    return 'danger';
};
const statusBadge = (st) => {
    if (st === 'ACKNOWLEDGED') return 'success';
    if (st === 'REVOKED') return 'neutral';
    return 'warning';
};

async function loadLookups() {
    try {
        const res = await api.get('/hr/settings/overview');
        const d = res.data.data || {};
        lookups.value = {
            departments: d.departments || [],
            designations: d.designations || [],
            warning_reasons: d.warning_reasons || [],
            employees_min: d.employees_min || [],
        };
    } catch {
        // Non-blocking fallback
    }
}

async function loadWarnings() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/hr/warnings', { params });
        summary.value = res.data.data?.summary || summary.value;
        warnings.value = res.data.data?.data || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load disciplinary warnings.';
    } finally {
        loading.value = false;
    }
}

function selectKpiLevel(level) {
    filters.warning_level = filters.warning_level === level ? '' : level;
    loadWarnings();
}

function resetFilters() {
    Object.assign(filters, {
        department_id: '',
        designation_id: '',
        employee_id: '',
        warning_level: '',
        status: '',
        search: '',
    });
    loadWarnings();
}

function openIssueModal() {
    issueDeptId.value = '';
    escalation.value = { prior_active_count: 0, recommended_level: 'FIRST' };
    Object.assign(issueForm, {
        employee_id: '',
        warning_reason_id: '',
        override_level: false,
        warning_level: 'FIRST',
        severity: 'MODERATE',
        subject: '',
        incident_date: localDateString(),
        issue_date: localDateString(),
        fine: '',
        description: '',
        corrective_action: '',
        terminate_employee: false,
    });
    showIssueModal.value = true;
}

async function submitWarning() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            employee_id: Number(issueForm.employee_id),
            warning_reason_id: issueForm.warning_reason_id ? Number(issueForm.warning_reason_id) : null,
            override_level: Boolean(issueForm.override_level),
            warning_level: effectiveIssueLevel.value,
            severity: issueForm.severity,
            subject: issueForm.subject,
            incident_date: issueForm.incident_date || issueForm.issue_date,
            issue_date: issueForm.issue_date,
            description: issueForm.description,
            corrective_action: issueForm.corrective_action || null,
            fine: issueForm.fine ? Number(issueForm.fine) : 0,
            terminate_employee: effectiveIssueLevel.value === 'FINAL_TERMINATION' ? Boolean(issueForm.terminate_employee) : false,
        };
        const res = await api.post('/hr/warnings', payload);
        success.value = res.data.message || 'Disciplinary warning issued.';
        showIssueModal.value = false;
        await Promise.all([loadWarnings(), loadLookups()]);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Failed to issue warning.';
    } finally {
        busy.value = false;
    }
}

function openAckModal(w) {
    ackTarget.value = w;
    ackResponse.value = w.employee_response || '';
}

async function submitAcknowledge() {
    if (!ackTarget.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/warnings/${ackTarget.value.id}/acknowledge`, {
            employee_response: ackResponse.value || null,
        });
        success.value = res.data.message || 'Warning acknowledged.';
        ackTarget.value = null;
        await loadWarnings();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to acknowledge warning.';
    } finally {
        busy.value = false;
    }
}

function openRevokeModal(w) {
    revokeTarget.value = w;
    revokeReason.value = '';
}

async function submitRevoke() {
    if (!revokeTarget.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/warnings/${revokeTarget.value.id}/revoke`, {
            reason: revokeReason.value,
        });
        success.value = res.data.message || 'Warning revoked.';
        revokeTarget.value = null;
        await loadWarnings();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to revoke warning.';
    } finally {
        busy.value = false;
    }
}

async function openWarningPdf(w) {
    try {
        const res = await api.get(`/hr/warnings/${w.id}/letter/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate Warning Letter PDF.';
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadWarnings()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="alert" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Disciplinary Warnings</h1>
                    <p class="hrd-toolbar__sub">
                        Progressive escalation tracker (First → Second → Final / Termination), official FPDF warning letters &amp; payroll fine sync
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/hr/evaluations" class="hrd-btn-ghost">
                    <AppIcon name="award" :size="14" /> Performance Evaluations
                </RouterLink>
                <button v-if="can('hr.discipline')" type="button" class="hrd-btn-primary" @click="openIssueModal">
                    <AppIcon name="plus" :size="14" /> Issue Warning
                </button>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 4 Clickable KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))">
            <button
                type="button"
                class="hrd-kpi hrd-kpi--primary"
                :class="{ active: filters.warning_level === '' }"
                @click="
                    filters.warning_level = '';
                    loadWarnings();
                "
            >
                <span class="hrd-kpi__icon"><AppIcon name="file" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.total_count }}</span>
                    <span class="hrd-kpi__label">Total Warnings</span>
                    <span class="hrd-kpi__hint">{{ summary.acknowledged_count }} acknowledged on file</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--warning"
                :class="{ active: filters.warning_level === 'FIRST' }"
                @click="selectKpiLevel('FIRST')"
            >
                <span class="hrd-kpi__icon"><AppIcon name="alert" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.first_count }}</span>
                    <span class="hrd-kpi__label">First Warnings</span>
                    <span class="hrd-kpi__hint">Stage 1 counselling &amp; notice</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--info"
                :class="{ active: filters.warning_level === 'SECOND' }"
                @click="selectKpiLevel('SECOND')"
            >
                <span class="hrd-kpi__icon"><AppIcon name="shield" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.second_count }}</span>
                    <span class="hrd-kpi__label">Second Warnings</span>
                    <span class="hrd-kpi__hint">Stage 2 escalated compliance</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--danger"
                :class="{ active: filters.warning_level === 'FINAL_TERMINATION' }"
                @click="selectKpiLevel('FINAL_TERMINATION')"
            >
                <span class="hrd-kpi__icon"><AppIcon name="lock" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.final_count }}</span>
                    <span class="hrd-kpi__label">Final / Termination</span>
                    <span class="hrd-kpi__hint">Stage 3 final show-cause / exit</span>
                </div>
            </button>
        </div>

        <!-- Cascading Filter Card -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Disciplinary Register</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadWarnings">Apply Filters</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadWarnings">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Designation</label>
                    <select v-model="filters.designation_id" @change="loadWarnings">
                        <option value="">All Designations</option>
                        <option v-for="dg in filterDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Employee</label>
                    <select v-model="filters.employee_id" @change="loadWarnings">
                        <option value="">All Employees</option>
                        <option v-for="e in filterEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Warning Stage</label>
                    <select v-model="filters.warning_level" @change="loadWarnings">
                        <option value="">All Stages</option>
                        <option value="FIRST">First Warning</option>
                        <option value="SECOND">Second Warning</option>
                        <option value="FINAL_TERMINATION">Final / Termination</option>
                    </select>
                </div>
                <div class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadWarnings">
                        <option value="">All Statuses</option>
                        <option value="ISSUED">Issued (Pending Ack)</option>
                        <option value="ACKNOWLEDGED">Acknowledged</option>
                        <option value="REVOKED">Revoked</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="Warning #, employee, subject..." @keyup.enter="loadWarnings" />
                </div>
            </div>
        </section>

        <!-- Warnings Table -->
        <section class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Disciplinary Case Ledger ({{ warnings.length }})</h2>
                    <p class="hrd-card__sub">Auditable log of issued warning letters, employee acknowledgements, and payroll penalty deductions</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading">
                    <span class="spinner dark"></span>
                    <span>Loading disciplinary register...</span>
                </div>
                <div v-else-if="!warnings.length" class="empty-state">
                    <strong>No disciplinary warnings match the active filters.</strong>
                    <span>Click "Issue Warning" above to record an incident and generate an official warning letter PDF.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Warning #</th>
                                <th>Employee</th>
                                <th>Stage &amp; Severity</th>
                                <th>Subject &amp; Reason</th>
                                <th>Issue Date</th>
                                <th class="number">Fine</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="w in warningsPager.pagedItems.value" :key="w.id">
                                <td>
                                    <strong>{{ w.warning_number }}</strong>
                                    <small v-if="w.issuer">By {{ w.issuer.name }}</small>
                                </td>
                                <td>
                                    <RouterLink
                                        v-if="w.employee"
                                        :to="`/hr/employees/${w.employee.id}`"
                                        style="font-weight: 700; color: var(--hr-primary); text-decoration: none"
                                    >
                                        {{ w.employee.name }}
                                    </RouterLink>
                                    <small>
                                        {{ w.employee?.employee_code }} · {{ w.employee?.department?.name || 'General' }}
                                    </small>
                                </td>
                                <td>
                                    <span class="status" :class="levelBadge(w.warning_level)">{{ levelLabel(w.warning_level) }}</span>
                                    <small style="margin-top: 3px">Severity: {{ w.severity }}</small>
                                </td>
                                <td>
                                    <strong>{{ w.subject }}</strong>
                                    <small>{{ w.warning_reason?.name || 'General Disciplinary Notice' }}</small>
                                </td>
                                <td>
                                    <strong>{{ fmtDate(w.issue_date) }}</strong>
                                    <small>Incident: {{ fmtDate(w.incident_date) }}</small>
                                </td>
                                <td class="number">
                                    <template v-if="w.fine_minor > 0">
                                        <strong style="color: #dc2626">{{ fmtMoney(w.fine_minor) }}</strong>
                                        <small v-if="w.payroll_adjustment_id">Synced to Payroll</small>
                                    </template>
                                    <span v-else style="color: var(--hr-muted)">None</span>
                                </td>
                                <td>
                                    <span class="status" :class="statusBadge(w.status)">{{ w.status }}</span>
                                    <small v-if="w.acknowledged_at">Ack: {{ fmtDate(w.acknowledged_at) }}</small>
                                    <small v-else-if="w.revoked_reason">{{ w.revoked_reason }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" title="View Dossier" @click="viewingWarning = w">
                                            <AppIcon name="eye" :size="13" /> View
                                        </button>
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" title="Official Warning Letter PDF" @click="openWarningPdf(w)">
                                            <AppIcon name="print" :size="13" /> PDF
                                        </button>
                                        <button
                                            v-if="can('hr.discipline') && w.status === 'ISSUED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #16a34a"
                                            @click="openAckModal(w)"
                                        >
                                            Acknowledge
                                        </button>
                                        <button
                                            v-if="can('hr.discipline') && w.status !== 'REVOKED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #dc2626"
                                            @click="openRevokeModal(w)"
                                        >
                                            Revoke
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="warningsPager.page.value" :last-page="warningsPager.lastPage.value" :total="warningsPager.total.value" :per-page="warningsPager.perPage.value" :loading="loading" @page-change="warningsPager.setPage" @per-page-change="warningsPager.setPerPage" />
            </div>
        </section>

        <!-- Modal: Issue Disciplinary Warning -->
        <div v-if="showIssueModal" class="modal-backdrop" @click.self="showIssueModal = false">
            <div class="detail-modal" style="max-width: 680px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Disciplinary Governance</span>
                        <strong>Issue Official Warning Letter</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="showIssueModal = false"><AppIcon name="close" :size="14" /></button>
                </div>

                <form class="hr-modal-body" @submit.prevent="submitWarning">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Filter by Department</label>
                            <select v-model="issueDeptId">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="issueForm.employee_id" required>
                                <option value="">Select Employee</option>
                                <option v-for="e in issueEmployees" :key="e.id" :value="e.id">
                                    {{ e.employee_code }} — {{ e.name }} ({{ e.designation || 'Staff' }})
                                </option>
                            </select>
                        </div>
                    </div>

                    <!-- Auto-Escalation Banner -->
                    <div
                        v-if="issueForm.employee_id"
                        style="margin: 12px 0; padding: 12px 14px; border-radius: 11px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt)"
                    >
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap">
                            <div>
                                <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; color: var(--hr-muted)">
                                    Progressive Escalation Check
                                </div>
                                <div style="margin-top: 3px; font-size: 13.5px">
                                    <span v-if="loadingEscalation">Checking employee disciplinary history...</span>
                                    <template v-else>
                                        Prior active warnings: <strong>{{ escalation.prior_active_count }}</strong> →
                                        Recommended Stage:
                                        <span class="status" :class="levelBadge(escalation.recommended_level)" style="margin-left: 4px">
                                            {{ levelLabel(escalation.recommended_level) }}
                                        </span>
                                    </template>
                                </div>
                            </div>
                            <label style="display: inline-flex; align-items: center; gap: 7px; font-size: 13px; font-weight: 600; cursor: pointer">
                                <input v-model="issueForm.override_level" type="checkbox" style="width: auto" />
                                Override Stage Manually
                            </label>
                        </div>
                    </div>

                    <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-top: 10px">
                        <div v-if="issueForm.override_level" class="field">
                            <label>Manual Warning Stage *</label>
                            <select v-model="issueForm.warning_level" required>
                                <option value="FIRST">First Warning</option>
                                <option value="SECOND">Second Warning</option>
                                <option value="FINAL_TERMINATION">Final / Termination</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Warning Reason Category</label>
                            <select v-model="issueForm.warning_reason_id">
                                <option value="">Custom / Select Reason</option>
                                <option v-for="r in lookups.warning_reasons" :key="r.id" :value="r.id">
                                    {{ r.name }} ({{ r.severity }})
                                </option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Severity *</label>
                            <select v-model="issueForm.severity" required>
                                <option value="MINOR">Minor</option>
                                <option value="MODERATE">Moderate</option>
                                <option value="MAJOR">Major</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: 1 / -1">
                            <label>Warning Letter Subject *</label>
                            <input v-model="issueForm.subject" required maxlength="180" placeholder="e.g. Repeated Unexcused Late Arrivals in Current Month" />
                        </div>
                        <div class="field">
                            <label>Incident Date</label>
                            <input v-model="issueForm.incident_date" type="date" />
                        </div>
                        <div class="field">
                            <label>Letter Issue Date *</label>
                            <input v-model="issueForm.issue_date" type="date" required />
                        </div>
                        <div class="field" style="grid-column: 1 / -1">
                            <label>Disciplinary Fine (PKR — optional, auto-posts as Payroll Deduction in active session)</label>
                            <input v-model="issueForm.fine" type="number" min="0" step="0.01" placeholder="0.00 (leave blank or 0 for written warning without fine)" />
                        </div>
                        <div class="field" style="grid-column: 1 / -1">
                            <label>Incident Details &amp; Policy Breach Description *</label>
                            <textarea
                                v-model="issueForm.description"
                                rows="3"
                                required
                                placeholder="Provide specific dates, facts, and policy references for the official warning letter..."
                            ></textarea>
                        </div>
                        <div class="field" style="grid-column: 1 / -1">
                            <label>Required Corrective Action &amp; Expected Improvement</label>
                            <textarea
                                v-model="issueForm.corrective_action"
                                rows="2"
                                placeholder="e.g. Strict adherence to 09:00 AM shift check-in; any further violation within 90 days will escalate disciplinary action."
                            ></textarea>
                        </div>

                        <!-- Final / Termination Option -->
                        <div
                            v-if="effectiveIssueLevel === 'FINAL_TERMINATION'"
                            class="field"
                            style="grid-column: 1 / -1; padding: 12px 14px; border-radius: 10px; background: rgba(220, 38, 38, 0.08); border: 1px solid rgba(220, 38, 38, 0.28)"
                        >
                            <label style="display: flex; align-items: center; gap: 9px; cursor: pointer; color: #dc2626; font-weight: 700; margin: 0">
                                <input v-model="issueForm.terminate_employee" type="checkbox" style="width: auto" />
                                Execute Employment Termination immediately (transitions status to TERMINATED &amp; logs exit audit trail)
                            </label>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showIssueModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">
                            {{ busy ? 'Issuing Warning...' : `Issue ${levelLabel(effectiveIssueLevel)}` }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal: View Warning Detail -->
        <div v-if="viewingWarning" class="modal-backdrop" @click.self="viewingWarning = null">
            <div class="detail-modal" style="max-width: 620px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ viewingWarning.warning_number }} · {{ levelLabel(viewingWarning.warning_level) }}</span>
                        <strong>{{ viewingWarning.subject }}</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="viewingWarning = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <div class="hr-modal-body" style="display: grid; gap: 12px">
                    <div class="hr-detail-grid">
                        <div class="hr-info-item"><span>Employee</span><strong>{{ viewingWarning.employee?.name }} ({{ viewingWarning.employee?.employee_code }})</strong></div>
                        <div class="hr-info-item"><span>Department</span><strong>{{ viewingWarning.employee?.department?.name || '—' }}</strong></div>
                        <div class="hr-info-item"><span>Incident / Issue Date</span><strong>{{ fmtDate(viewingWarning.incident_date) }} / {{ fmtDate(viewingWarning.issue_date) }}</strong></div>
                        <div class="hr-info-item"><span>Severity &amp; Status</span><strong>{{ viewingWarning.severity }} · {{ viewingWarning.status }}</strong></div>
                        <div class="hr-info-item"><span>Reason Category</span><strong>{{ viewingWarning.warning_reason?.name || 'Custom' }}</strong></div>
                        <div class="hr-info-item"><span>Disciplinary Fine</span><strong>{{ viewingWarning.fine_minor > 0 ? fmtMoney(viewingWarning.fine_minor) : 'None' }}</strong></div>
                    </div>
                    <div class="hr-info-item">
                        <span>Incident Description</span>
                        <p style="margin: 6px 0 0; line-height: 1.55">{{ viewingWarning.description }}</p>
                    </div>
                    <div v-if="viewingWarning.corrective_action" class="hr-info-item">
                        <span>Required Corrective Action</span>
                        <p style="margin: 6px 0 0; line-height: 1.55">{{ viewingWarning.corrective_action }}</p>
                    </div>
                    <div v-if="viewingWarning.employee_response" class="hr-info-item">
                        <span>Employee Acknowledgement / Response ({{ fmtDate(viewingWarning.acknowledged_at) }})</span>
                        <p style="margin: 6px 0 0; line-height: 1.55">{{ viewingWarning.employee_response }}</p>
                    </div>
                    <div v-if="viewingWarning.revoked_reason" class="hr-info-item">
                        <span>Revocation Reason ({{ fmtDate(viewingWarning.revoked_at) }})</span>
                        <p style="margin: 6px 0 0; color: #dc2626">{{ viewingWarning.revoked_reason }}</p>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="openWarningPdf(viewingWarning)">
                            <AppIcon name="print" :size="14" /> Open Warning Letter PDF
                        </button>
                        <button type="button" class="hrd-btn-primary" @click="viewingWarning = null">Close</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal: Acknowledge Warning -->
        <div v-if="ackTarget" class="modal-backdrop" @click.self="ackTarget = null">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ ackTarget.warning_number }}</span>
                        <strong>Record Employee Acknowledgement</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="ackTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitAcknowledge">
                    <div class="field">
                        <label>Employee Written Response / Remarks (Optional)</label>
                        <textarea
                            v-model="ackResponse"
                            rows="3"
                            placeholder="Record employee statement or signed acknowledgement remarks..."
                        ></textarea>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 12px">
                        <button type="button" class="hrd-btn-ghost" @click="ackTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Saving...' : 'Confirm Acknowledgement' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal: Revoke Warning -->
        <div v-if="revokeTarget" class="modal-backdrop" @click.self="revokeTarget = null">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ revokeTarget.warning_number }}</span>
                        <strong>Revoke Disciplinary Warning</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="revokeTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitRevoke">
                    <p style="margin: 0 0 12px; font-size: 13px; color: var(--hr-muted)">
                        Revoking this warning preserves the audit record as <strong>REVOKED</strong>, excludes it from future escalation counts, and automatically cancels any unapplied payroll fine.
                    </p>
                    <div class="field">
                        <label>Revocation Reason *</label>
                        <textarea v-model="revokeReason" rows="3" required placeholder="e.g. Appeal accepted by HR Committee with supporting medical proof"></textarea>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 12px">
                        <button type="button" class="hrd-btn-ghost" @click="revokeTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Revoking...' : 'Confirm Revocation' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
