<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';
import PayrollSessionBar from '../../components/payroll/PayrollSessionBar.vue';

const route = useRoute();
const router = useRouter();

const activeTab = ref(route.query.tab === 'revisions' ? 'revisions' : 'directory');
const selectedSessionId = ref(null);
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const notice = ref('');

const summary = ref({
    staff_count: 0,
    total_base_minor: 0,
    total_stipend_minor: 0,
    total_fixed_minor: 0,
    average_salary_minor: 0,
    ytd_increments_count: 0,
    ytd_increment_monthly_minor: 0,
    pending_revisions_count: 0,
});
const salaryRows = ref([]);
const revisions = ref([]);
const salaryPager = useClientPagination(salaryRows, 15);
const revisionsPager = useClientPagination(revisions, 15);

const departments = ref([]);
const designations = ref([]);
const locations = ref([]);
const allEmployees = ref([]);

const filters = reactive({
    search: '',
    department_id: '',
    designation_id: '',
    location_id: '',
    employee_id: '',
    payment_mode: '',
});

const revFilters = reactive({
    department_id: '',
    designation_id: '',
    employee_id: '',
    revision_type: '',
    status: '',
    year: String(new Date().getFullYear()),
});

const revisionTypes = [
    { value: 'ANNUAL_INCREMENT', label: 'Annual Increment' },
    { value: 'PROMOTION', label: 'Promotion' },
    { value: 'MERIT', label: 'Merit / Performance' },
    { value: 'MARKET_ADJUSTMENT', label: 'Market Adjustment' },
    { value: 'CONFIRMATION', label: 'Probation Confirmation' },
    { value: 'STIPEND_CHANGE', label: 'Stipend Change' },
    { value: 'ADJUSTMENT', label: 'Salary Adjustment' },
    { value: 'DEMOTION', label: 'Demotion / Reduction' },
    { value: 'INITIAL', label: 'Initial Offer' },
];

// Cascading options — Directory
const dirDesignations = computed(() =>
    filters.department_id
        ? designations.value.filter((d) => !d.department_id || String(d.department_id) === String(filters.department_id))
        : designations.value
);
const dirEmployees = computed(() =>
    allEmployees.value.filter((e) => {
        if (filters.department_id && String(e.department_id) !== String(filters.department_id)) return false;
        if (filters.designation_id && String(e.designation_id) !== String(filters.designation_id)) return false;
        return true;
    })
);
watch(
    () => filters.department_id,
    () => {
        if (filters.designation_id && !dirDesignations.value.some((d) => String(d.id) === String(filters.designation_id))) {
            filters.designation_id = '';
        }
        if (filters.employee_id && !dirEmployees.value.some((e) => String(e.id) === String(filters.employee_id))) {
            filters.employee_id = '';
        }
    }
);
watch(
    () => filters.designation_id,
    () => {
        if (filters.employee_id && !dirEmployees.value.some((e) => String(e.id) === String(filters.employee_id))) {
            filters.employee_id = '';
        }
    }
);

// Cascading options — Revisions Ledger
const revDesignations = computed(() =>
    revFilters.department_id
        ? designations.value.filter((d) => !d.department_id || String(d.department_id) === String(revFilters.department_id))
        : designations.value
);
const revEmployees = computed(() =>
    allEmployees.value.filter((e) => {
        if (revFilters.department_id && String(e.department_id) !== String(revFilters.department_id)) return false;
        if (revFilters.designation_id && String(e.designation_id) !== String(revFilters.designation_id)) return false;
        return true;
    })
);
watch(
    () => revFilters.department_id,
    () => {
        if (revFilters.designation_id && !revDesignations.value.some((d) => String(d.id) === String(revFilters.designation_id))) {
            revFilters.designation_id = '';
        }
        if (revFilters.employee_id && !revEmployees.value.some((e) => String(e.id) === String(revFilters.employee_id))) {
            revFilters.employee_id = '';
        }
    }
);
watch(
    () => revFilters.designation_id,
    () => {
        if (revFilters.employee_id && !revEmployees.value.some((e) => String(e.id) === String(revFilters.employee_id))) {
            revFilters.employee_id = '';
        }
    }
);

// Modal 1: Single Revise / Increment Salary
const showReviseModal = ref(false);
const reviseTarget = ref(null);
const showAdvancedPayout = ref(false);
const reviseForm = reactive({
    change_mode: 'PERCENTAGE',
    value: 10,
    new_stipend: 0,
    revision_type: 'ANNUAL_INCREMENT',
    effective_date: new Date().toISOString().slice(0, 10),
    apply_immediately: true,
    remarks: '',
    payment_mode: 'BANK',
    bank_name: '',
    iban: '',
    tax_exempt: false,
    eobi_enabled: true,
    pf_enabled: false,
    pf_employee_percent: 0,
});

const livePreview = computed(() => {
    const prevMinor = Number(reviseTarget.value?.base_salary_minor || 0);
    const val = Number(reviseForm.value || 0);
    let newMinor = prevMinor;
    let incMinor = 0;

    if (reviseForm.change_mode === 'PERCENTAGE') {
        incMinor = Math.round(prevMinor * (val / 100));
        newMinor = prevMinor + incMinor;
    } else if (reviseForm.change_mode === 'FIXED_AMOUNT') {
        incMinor = Math.round(val * 100);
        newMinor = prevMinor + incMinor;
    } else {
        newMinor = Math.round(val * 100);
        incMinor = newMinor - prevMinor;
    }

    const pct = prevMinor > 0 ? (incMinor / prevMinor) * 100 : newMinor > 0 ? 100 : 0;
    const perDay = newMinor > 0 ? Math.round(newMinor / 30) : 0;
    const perHour = newMinor > 0 ? Math.round(newMinor / 240) : 0;

    return {
        prevMinor,
        newMinor: Math.max(0, newMinor),
        incMinor,
        pct,
        perDay,
        perHour,
        annualDelta: incMinor * 12,
    };
});

// Modal 2: Bulk Increment Studio
const showBulkModal = ref(false);
const bulkPreview = ref(null);
const bulkForm = reactive({
    department_id: '',
    designation_id: '',
    location_id: '',
    employment_type: '',
    change_mode: 'PERCENTAGE',
    value: 10,
    revision_type: 'ANNUAL_INCREMENT',
    effective_date: new Date().toISOString().slice(0, 10),
    apply_immediately: true,
    remarks: '',
});

const bulkDesignations = computed(() =>
    bulkForm.department_id
        ? designations.value.filter((d) => !d.department_id || String(d.department_id) === String(bulkForm.department_id))
        : designations.value
);
watch(
    () => bulkForm.department_id,
    () => {
        if (bulkForm.designation_id && !bulkDesignations.value.some((d) => String(d.id) === String(bulkForm.designation_id))) {
            bulkForm.designation_id = '';
        }
        bulkPreview.value = null;
    }
);
watch(
    () => [bulkForm.designation_id, bulkForm.location_id, bulkForm.employment_type, bulkForm.change_mode, bulkForm.value],
    () => {
        bulkPreview.value = null;
    }
);

// Modal 3: Employee Salary Details & History
const showHistoryModal = ref(false);
const historyDetail = ref(null);
const historyLoading = ref(false);

const money = (minor) =>
    'PKR ' +
    (Number(minor || 0) / 100).toLocaleString(undefined, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });

const signedMoney = (minor) => {
    const n = Number(minor || 0);
    if (n === 0) return 'PKR 0';
    return (n > 0 ? '+' : '-') + 'PKR ' + (Math.abs(n) / 100).toLocaleString(undefined, { maximumFractionDigits: 2 });
};

const fmtDate = (d) =>
    d ? new Date(d).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : '—';

const typeLabel = (code) => revisionTypes.find((t) => t.value === code)?.label || String(code || '').replaceAll('_', ' ');

const statusBadge = (s) =>
    s === 'APPLIED' ? 'success' : s === 'PENDING' ? 'warning' : s === 'REJECTED' ? 'danger' : 'neutral';

const initials = (name) =>
    String(name || 'E')
        .split(' ')
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

function switchTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/payroll/salaries', query: tab === 'revisions' ? { tab: 'revisions' } : {} });
    if (tab === 'revisions') loadRevisions();
    else loadDirectory();
}

watch(
    () => route.query.tab,
    (tab) => {
        const next = tab === 'revisions' ? 'revisions' : 'directory';
        if (activeTab.value !== next) {
            activeTab.value = next;
            if (next === 'revisions') loadRevisions();
            else loadDirectory();
        }
    }
);

async function loadMeta() {
    try {
        const ovRes = await api.get('/hr/settings/overview');
        const ov = ovRes.data.data || {};
        departments.value = ov.departments || [];
        designations.value = ov.designations || [];
        locations.value = ov.locations || [];
        allEmployees.value = ov.employees_min || [];
    } catch {}
}

async function loadDirectory() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        Object.entries(filters).forEach(([k, v]) => {
            if (v !== '' && v !== null) params[k] = v;
        });
        const { data } = await api.get('/payroll/salaries', { params });
        summary.value = data.data.summary || summary.value;
        salaryRows.value = data.data.data || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load employee salaries.';
    } finally {
        loading.value = false;
    }
}

async function loadRevisions() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        if (selectedSessionId.value) params.payroll_session_id = selectedSessionId.value;
        Object.entries(revFilters).forEach(([k, v]) => {
            if (v !== '' && v !== null) params[k] = v;
        });
        const { data } = await api.get('/payroll/salary-revisions', { params });
        revisions.value = data.data || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load salary revision history.';
    } finally {
        loading.value = false;
    }
}

function resetDirFilters() {
    Object.assign(filters, { search: '', department_id: '', designation_id: '', location_id: '', employee_id: '', payment_mode: '' });
    loadDirectory();
}

function resetRevFilters() {
    Object.assign(revFilters, { department_id: '', designation_id: '', employee_id: '', revision_type: '', status: '', year: String(new Date().getFullYear()) });
    loadRevisions();
}

function openRevise(row) {
    reviseTarget.value = row;
    showAdvancedPayout.value = false;
    Object.assign(reviseForm, {
        change_mode: 'PERCENTAGE',
        value: 10,
        new_stipend: Number(row.stipend_minor || 0) / 100,
        revision_type: 'ANNUAL_INCREMENT',
        effective_date: new Date().toISOString().slice(0, 10),
        apply_immediately: true,
        remarks: '',
        payment_mode: row.payment_mode || 'BANK',
        bank_name: row.bank_name || '',
        iban: row.iban || '',
        tax_exempt: Boolean(row.tax_exempt),
        eobi_enabled: Boolean(row.eobi_enabled),
        pf_enabled: Boolean(row.pf_enabled),
        pf_employee_percent: Number(row.pf_employee_percent || 0),
    });
    showReviseModal.value = true;
}

function setReviseMode(mode) {
    reviseForm.change_mode = mode;
    const base = Number(reviseTarget.value?.base_salary_minor || 0) / 100;
    if (mode === 'PERCENTAGE') reviseForm.value = 10;
    else if (mode === 'FIXED_AMOUNT') reviseForm.value = 5000;
    else reviseForm.value = Math.round(base * 1.1);
}

async function submitRevise() {
    if (!reviseTarget.value) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            payroll_session_id: selectedSessionId.value || null,
            change_mode: reviseForm.change_mode,
            value: Number(reviseForm.value),
            new_stipend: Number(reviseForm.new_stipend || 0),
            revision_type: reviseForm.revision_type,
            effective_date: reviseForm.effective_date,
            apply_immediately: reviseForm.apply_immediately,
            remarks: reviseForm.remarks || null,
        };
        if (showAdvancedPayout.value) {
            payload.payment_mode = reviseForm.payment_mode;
            payload.bank_name = reviseForm.bank_name || null;
            payload.iban = reviseForm.iban || null;
            payload.tax_exempt = reviseForm.tax_exempt;
            payload.eobi_enabled = reviseForm.eobi_enabled;
            payload.pf_enabled = reviseForm.pf_enabled;
            payload.pf_employee_percent = Number(reviseForm.pf_employee_percent || 0);
        }
        const { data } = await api.post(`/payroll/salaries/${reviseTarget.value.id}/revise`, payload);
        notice.value = data.message;
        showReviseModal.value = false;
        await Promise.all([loadDirectory(), loadRevisions()]);
        if (showHistoryModal.value && historyDetail.value?.employee?.id === reviseTarget.value.id) {
            await openHistory(reviseTarget.value);
        }
    } catch (e) {
        error.value = e.response?.data?.message || Object.values(e.response?.data?.errors || {}).flat().join(' ') || 'Unable to save salary revision.';
    } finally {
        busy.value = false;
    }
}

function openBulkModal() {
    bulkPreview.value = null;
    Object.assign(bulkForm, {
        department_id: '',
        designation_id: '',
        location_id: '',
        employment_type: '',
        change_mode: 'PERCENTAGE',
        value: 10,
        revision_type: 'ANNUAL_INCREMENT',
        effective_date: new Date().toISOString().slice(0, 10),
        apply_immediately: true,
        remarks: `Annual Salary Increment ${new Date().getFullYear()}`,
    });
    showBulkModal.value = true;
}

async function runBulk(dryRun) {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            ...bulkForm,
            value: Number(bulkForm.value),
            department_id: bulkForm.department_id || null,
            designation_id: bulkForm.designation_id || null,
            location_id: bulkForm.location_id || null,
            employment_type: bulkForm.employment_type || null,
            dry_run: dryRun,
        };
        const { data } = await api.post('/payroll/salaries/bulk-increment', payload);
        if (dryRun) {
            bulkPreview.value = data.data;
        } else {
            notice.value = data.message;
            showBulkModal.value = false;
            bulkPreview.value = null;
            await Promise.all([loadDirectory(), loadRevisions()]);
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to process bulk increment.';
    } finally {
        busy.value = false;
    }
}

async function openHistory(row) {
    showHistoryModal.value = true;
    historyLoading.value = true;
    historyDetail.value = null;
    try {
        const { data } = await api.get(`/payroll/salaries/${row.id}`);
        historyDetail.value = data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load employee salary history.';
        showHistoryModal.value = false;
    } finally {
        historyLoading.value = false;
    }
}

async function approveRev(rev) {
    if (!confirm(`Approve and apply ${rev.revision_number} (${money(rev.previous_base_minor)} → ${money(rev.new_base_minor)})?`)) return;
    busy.value = true;
    error.value = '';
    try {
        const { data } = await api.post(`/payroll/salary-revisions/${rev.id}/approve`);
        notice.value = data.message;
        await Promise.all([loadDirectory(), loadRevisions()]);
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to approve revision.';
    } finally {
        busy.value = false;
    }
}

async function rejectRev(rev) {
    const reason = prompt(`Reason for rejecting ${rev.revision_number}:`, '');
    if (reason === null) return;
    busy.value = true;
    error.value = '';
    try {
        const { data } = await api.post(`/payroll/salary-revisions/${rev.id}/reject`, { reason });
        notice.value = data.message;
        await Promise.all([loadDirectory(), loadRevisions()]);
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to reject revision.';
    } finally {
        busy.value = false;
    }
}

async function openLetterPdf(revisionId) {
    const popup = window.open('', '_blank');
    try {
        const res = await api.get(`/payroll/salary-revisions/${revisionId}/letter/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        if (popup) popup.location.href = url;
        else window.location.href = url;
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (e) {
        if (popup) popup.close();
        error.value = e.response?.data?.message || 'Unable to generate salary revision letter PDF.';
    }
}

onMounted(async () => {
    await loadMeta();
    await Promise.all([loadDirectory(), loadRevisions()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Executive Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="payment" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Employee Salaries &amp; Increments</h1>
                    <p class="hrd-toolbar__sub">Manage employee compensation packages, per-day/hour rates, annual increments, bulk revisions &amp; increment letters</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/payroll" class="hrd-btn-ghost"><AppIcon name="calendar" :size="14" /> Salary Processing</RouterLink>
                <button type="button" class="hrd-btn-primary" @click="openBulkModal"><AppIcon name="plus" :size="14" /> Bulk Increment</button>
            </div>
        </div>

        <PayrollSessionBar v-model="selectedSessionId" @changed="loadRevisions" />

        <div v-if="notice" class="success-message">{{ notice }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 5 Executive KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(5, minmax(0, 1fr))">
            <button type="button" class="hrd-kpi hrd-kpi--primary" :class="{ active: activeTab === 'directory' }" @click="switchTab('directory')">
                <div class="hrd-kpi__icon"><AppIcon name="customer" :size="18" /></div>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.staff_count }}</span>
                    <span class="hrd-kpi__label">Active Payroll Staff</span>
                    <span class="hrd-kpi__hint">Eligible for monthly run</span>
                </div>
            </button>
            <button type="button" class="hrd-kpi hrd-kpi--indigo" @click="switchTab('directory')">
                <div class="hrd-kpi__icon"><AppIcon name="payment" :size="18" /></div>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(summary.total_base_minor) }}</span>
                    <span class="hrd-kpi__label">Monthly Base Total</span>
                    <span class="hrd-kpi__hint">Fixed base commitment</span>
                </div>
            </button>
            <button type="button" class="hrd-kpi hrd-kpi--info" @click="switchTab('directory')">
                <div class="hrd-kpi__icon"><AppIcon name="report" :size="18" /></div>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(summary.total_stipend_minor) }}</span>
                    <span class="hrd-kpi__label">Monthly Stipends</span>
                    <span class="hrd-kpi__hint">Fixed total {{ money(summary.total_fixed_minor) }}</span>
                </div>
            </button>
            <button type="button" class="hrd-kpi hrd-kpi--success" @click="switchTab('directory')">
                <div class="hrd-kpi__icon"><AppIcon name="dashboard" :size="18" /></div>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(summary.average_salary_minor) }}</span>
                    <span class="hrd-kpi__label">Avg Base Salary</span>
                    <span class="hrd-kpi__hint">Across active workforce</span>
                </div>
            </button>
            <button type="button" class="hrd-kpi hrd-kpi--warning" :class="{ active: activeTab === 'revisions' }" @click="switchTab('revisions')">
                <div class="hrd-kpi__icon"><AppIcon name="calendar" :size="18" /></div>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.ytd_increments_count }}</span>
                    <span class="hrd-kpi__label">YTD Increments</span>
                    <span class="hrd-kpi__hint">{{ signedMoney(summary.ytd_increment_monthly_minor) }}/mo · {{ summary.pending_revisions_count }} pending</span>
                </div>
            </button>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: activeTab === 'directory' }" @click="switchTab('directory')">
                <AppIcon name="customer" :size="14" /> Employee Salaries ({{ salaryRows.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'revisions' }" @click="switchTab('revisions')">
                <AppIcon name="report" :size="14" /> Salary Increments &amp; History ({{ revisions.length }})
            </button>
        </div>

        <!-- TAB 1: Employee Salaries Directory -->
        <template v-if="activeTab === 'directory'">
            <section class="hr-filter-card">
                <div class="hr-filter-head">
                    <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Search &amp; Cascading Filters</div>
                    <button type="button" class="hrd-btn-ghost" @click="resetDirFilters">Reset Filters</button>
                </div>
                <div class="hr-filter-grid-adv">
                    <div class="field">
                        <label>Search Name / Code</label>
                        <input v-model.trim="filters.search" placeholder="Name, EMP code, CNIC…" @keyup.enter="loadDirectory" />
                    </div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="filters.department_id" @change="loadDirectory">
                            <option value="">All Departments</option>
                            <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="filters.designation_id" @change="loadDirectory">
                            <option value="">All Designations</option>
                            <option v-for="d in dirDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Employee</label>
                        <select v-model="filters.employee_id" @change="loadDirectory">
                            <option value="">All Employees</option>
                            <option v-for="e in dirEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Location</label>
                        <select v-model="filters.location_id" @change="loadDirectory">
                            <option value="">All Locations</option>
                            <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Payout Mode</label>
                        <select v-model="filters.payment_mode" @change="loadDirectory">
                            <option value="">All Modes</option>
                            <option value="BANK">Bank Transfer</option>
                            <option value="CASH">Cash</option>
                        </select>
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h3 class="hrd-card__title">Employee Compensation Directory</h3>
                        <p class="hrd-card__sub">Click View for full revision history or Revise to apply an increment, promotion, or package update</p>
                    </div>
                    <button type="button" class="hrd-btn-ghost" @click="loadDirectory">Refresh</button>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <div v-if="loading" class="table-loading">Loading employee salaries…</div>
                        <table>
                            <thead>
                                <tr>
                                    <th>Emp Code</th>
                                    <th>Employee</th>
                                    <th>Dept &amp; Location</th>
                                    <th class="number">Monthly Salary</th>
                                    <th class="number">Per Day / Hour</th>
                                    <th class="number">Last Increment</th>
                                    <th>Revised On</th>
                                    <th>Mode</th>
                                    <th class="number">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in salaryPager.pagedItems.value" :key="row.id">
                                    <td><strong>{{ row.employee_code }}</strong></td>
                                    <td>
                                        <div class="hr-emp-cell">
                                            <div class="hr-avatar">
                                                <img v-if="row.photo_url" :src="row.photo_url" :alt="row.name" />
                                                <template v-else>{{ initials(row.name) }}</template>
                                            </div>
                                            <div>
                                                <RouterLink :to="`/hr/employees/${row.id}`" class="text-link" style="font-size: 13.5px">{{ row.name }}</RouterLink>
                                                <small>{{ row.designation || '—' }}</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <strong>{{ row.department?.name || 'Unassigned' }}</strong>
                                        <small>{{ row.location?.name || '—' }}</small>
                                    </td>
                                    <td class="number">
                                        <strong>{{ money(row.base_salary_minor) }}</strong>
                                        <small v-if="row.stipend_minor > 0">+ Stipend {{ money(row.stipend_minor) }}</small>
                                    </td>
                                    <td class="number">
                                        <strong>{{ money(row.per_day_minor) }}/day</strong>
                                        <small>{{ money(row.per_hour_minor) }}/hr</small>
                                    </td>
                                    <td class="number">
                                        <template v-if="row.last_increment_minor !== 0">
                                            <span class="status" :class="row.last_increment_minor > 0 ? 'success' : 'danger'">
                                                {{ signedMoney(row.last_increment_minor) }}
                                                <template v-if="row.last_increment_percent"> ({{ row.last_increment_percent > 0 ? '+' : '' }}{{ row.last_increment_percent }}%)</template>
                                            </span>
                                        </template>
                                        <span v-else class="status neutral">Initial</span>
                                    </td>
                                    <td>
                                        <strong>{{ fmtDate(row.last_salary_revised_at) }}</strong>
                                        <small>{{ row.revisions_count }} revision{{ row.revisions_count === 1 ? '' : 's' }}</small>
                                    </td>
                                    <td>
                                        <span class="status" :class="row.payment_mode === 'BANK' ? 'info' : 'warning'">{{ row.payment_mode }}</span>
                                    </td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 6px 10px" @click="openHistory(row)">History</button>
                                            <button type="button" class="hrd-btn-primary" style="padding: 6px 11px" @click="openRevise(row)">Revise / Increment</button>
                                            <button v-if="row.last_revision_id" type="button" class="hrd-btn-ghost" style="padding: 6px 9px" title="Download Latest Increment Letter PDF" @click="openLetterPdf(row.last_revision_id)">
                                                <AppIcon name="print" :size="13" />
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!loading && !salaryRows.length">
                                    <td colspan="9" class="empty-state">No employee salary records match the current filters.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="salaryPager.page.value" :last-page="salaryPager.lastPage.value" :total="salaryPager.total.value" :per-page="salaryPager.perPage.value" :loading="loading" @page-change="salaryPager.setPage" @per-page-change="salaryPager.setPerPage" />
                </div>
            </section>
        </template>

        <!-- TAB 2: Salary Increments & Revisions Ledger -->
        <template v-else>
            <section class="hr-filter-card">
                <div class="hr-filter-head">
                    <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Revision Ledger Filters</div>
                    <button type="button" class="hrd-btn-ghost" @click="resetRevFilters">Reset Filters</button>
                </div>
                <div class="hr-filter-grid-adv">
                    <div class="field">
                        <label>Department</label>
                        <select v-model="revFilters.department_id" @change="loadRevisions">
                            <option value="">All Departments</option>
                            <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="revFilters.designation_id" @change="loadRevisions">
                            <option value="">All Designations</option>
                            <option v-for="d in revDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Employee</label>
                        <select v-model="revFilters.employee_id" @change="loadRevisions">
                            <option value="">All Employees</option>
                            <option v-for="e in revEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Revision Type</label>
                        <select v-model="revFilters.revision_type" @change="loadRevisions">
                            <option value="">All Types</option>
                            <option v-for="t in revisionTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <select v-model="revFilters.status" @change="loadRevisions">
                            <option value="">All Statuses</option>
                            <option value="APPLIED">Applied</option>
                            <option value="PENDING">Pending Approval</option>
                            <option value="REJECTED">Rejected</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Effective Year</label>
                        <input v-model="revFilters.year" type="number" min="2020" max="2040" @change="loadRevisions" />
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h3 class="hrd-card__title">Salary Increment &amp; Revision Audit Ledger</h3>
                        <p class="hrd-card__sub">Complete chronological trail of individual revisions, promotions, and bulk annual increments</p>
                    </div>
                    <button type="button" class="hrd-btn-primary" @click="openBulkModal"><AppIcon name="plus" :size="14" /> New Bulk Increment</button>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <div v-if="loading" class="table-loading">Loading salary revisions…</div>
                        <table>
                            <thead>
                                <tr>
                                    <th>Ref #</th>
                                    <th>Employee</th>
                                    <th>Type</th>
                                    <th class="number">Previous Base</th>
                                    <th class="number">Increment</th>
                                    <th class="number">New Base</th>
                                    <th>Effective Date</th>
                                    <th>Status</th>
                                    <th class="number">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in revisionsPager.pagedItems.value" :key="r.id">
                                    <td>
                                        <strong>{{ r.revision_number }}</strong>
                                        <small v-if="r.batch_code">Batch {{ r.batch_code }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ r.employee?.name }}</strong>
                                        <small>{{ r.employee?.employee_code }} · {{ r.employee?.department?.name || '—' }}</small>
                                    </td>
                                    <td>
                                        <span class="status info">{{ typeLabel(r.revision_type) }}</span>
                                        <small v-if="r.remarks">{{ r.remarks }}</small>
                                    </td>
                                    <td class="number">{{ money(r.previous_base_minor) }}</td>
                                    <td class="number">
                                        <strong :style="{ color: r.increment_minor >= 0 ? '#16a34a' : '#dc2626' }">
                                            {{ signedMoney(r.increment_minor) }}
                                        </strong>
                                        <small>{{ r.increment_percent >= 0 ? '+' : '' }}{{ Number(r.increment_percent).toFixed(2) }}%</small>
                                    </td>
                                    <td class="number">
                                        <strong>{{ money(r.new_base_minor) }}</strong>
                                        <small>{{ money(r.per_day_minor) }}/day · {{ money(r.per_hour_minor) }}/hr</small>
                                    </td>
                                    <td>{{ fmtDate(r.effective_date) }}</td>
                                    <td><span class="status" :class="statusBadge(r.status)">{{ r.status }}</span></td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button v-if="r.status === 'PENDING'" type="button" class="hrd-btn-primary" style="padding: 5px 10px" :disabled="busy" @click="approveRev(r)">Approve &amp; Apply</button>
                                            <button v-if="r.status === 'PENDING'" type="button" class="hrd-btn-ghost danger-button" style="padding: 5px 10px" :disabled="busy" @click="rejectRev(r)">Reject</button>
                                            <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openLetterPdf(r.id)">
                                                <AppIcon name="print" :size="13" /> Letter PDF
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!loading && !revisions.length">
                                    <td colspan="9" class="empty-state">No salary revisions recorded yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="revisionsPager.page.value" :last-page="revisionsPager.lastPage.value" :total="revisionsPager.total.value" :per-page="revisionsPager.perPage.value" :loading="loading" @page-change="revisionsPager.setPage" @per-page-change="revisionsPager.setPerPage" />
                </div>
            </section>
        </template>

        <!-- MODAL 1: Revise / Increment Single Employee Salary -->
        <div v-if="showReviseModal && reviseTarget" class="modal-backdrop" @click.self="showReviseModal = false">
            <div class="detail-modal" style="width: min(760px, 100%)">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Salary Revision &amp; Increment</span>
                        <strong>{{ reviseTarget.name }} ({{ reviseTarget.employee_code }})</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="showReviseModal = false"><AppIcon name="close" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitRevise">
                    <!-- Current Record Banner -->
                    <div class="ep-salary-tiles" style="margin-bottom: 16px">
                        <div class="ep-sal-tile">
                            <span>Current Base</span>
                            <strong>{{ money(reviseTarget.base_salary_minor) }}</strong>
                        </div>
                        <div class="ep-sal-tile">
                            <span>Per Day / Hour</span>
                            <strong>{{ money(reviseTarget.per_day_minor) }}</strong>
                        </div>
                        <div class="ep-sal-tile green">
                            <span>Last Increment</span>
                            <strong>{{ signedMoney(reviseTarget.last_increment_minor) }}</strong>
                        </div>
                        <div class="ep-sal-tile">
                            <span>Last Revised</span>
                            <strong>{{ fmtDate(reviseTarget.last_salary_revised_at) }}</strong>
                        </div>
                    </div>

                    <!-- 3-Way Calculation Mode Switcher -->
                    <div class="field" style="margin-bottom: 14px">
                        <label>Calculation Method</label>
                        <div class="ep-pills" style="margin-bottom: 0">
                            <button type="button" :class="{ active: reviseForm.change_mode === 'PERCENTAGE' }" @click="setReviseMode('PERCENTAGE')">By Percentage (%)</button>
                            <button type="button" :class="{ active: reviseForm.change_mode === 'FIXED_AMOUNT' }" @click="setReviseMode('FIXED_AMOUNT')">By Fixed Increment (PKR)</button>
                            <button type="button" :class="{ active: reviseForm.change_mode === 'NEW_SALARY' }" @click="setReviseMode('NEW_SALARY')">Set New Base Salary (PKR)</button>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div class="field">
                            <label>
                                {{
                                    reviseForm.change_mode === 'PERCENTAGE'
                                        ? 'Increment Percentage (%)'
                                        : reviseForm.change_mode === 'FIXED_AMOUNT'
                                          ? 'Increment Amount (PKR)'
                                          : 'New Monthly Base Salary (PKR)'
                                }}
                            </label>
                            <input v-model.number="reviseForm.value" type="number" step="0.01" required />
                        </div>
                        <div class="field">
                            <label>Revision Type</label>
                            <select v-model="reviseForm.revision_type">
                                <option v-for="t in revisionTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Effective Date</label>
                            <input v-model="reviseForm.effective_date" type="date" required />
                        </div>
                        <div class="field">
                            <label>Monthly Stipend (PKR)</label>
                            <input v-model.number="reviseForm.new_stipend" type="number" min="0" step="0.01" />
                        </div>
                        <div class="field" style="grid-column: span 2">
                            <label>Remarks / Justification</label>
                            <input v-model="reviseForm.remarks" placeholder="e.g., Annual FY 2026–27 performance increment" />
                        </div>
                    </div>

                    <!-- Live Calculated Result Box -->
                    <div class="hr-form-section" style="margin-top: 14px">
                        <h3>Live Calculated Compensation Impact</h3>
                        <div class="ep-salary-tiles" style="margin-bottom: 0">
                            <div class="ep-sal-tile indigo">
                                <span>New Base Salary</span>
                                <strong>{{ money(livePreview.newMinor) }}</strong>
                            </div>
                            <div class="ep-sal-tile" :class="livePreview.incMinor >= 0 ? 'green' : 'red'">
                                <span>Monthly Change</span>
                                <strong>{{ signedMoney(livePreview.incMinor) }} ({{ livePreview.pct >= 0 ? '+' : '' }}{{ livePreview.pct.toFixed(2) }}%)</strong>
                            </div>
                            <div class="ep-sal-tile">
                                <span>New Per Day / Hr</span>
                                <strong>{{ money(livePreview.perDay) }} · {{ money(livePreview.perHour) }}/hr</strong>
                            </div>
                            <div class="ep-sal-tile">
                                <span>Annual Cost Delta</span>
                                <strong>{{ signedMoney(livePreview.annualDelta) }}</strong>
                            </div>
                        </div>
                    </div>

                    <!-- Optional Bank & Statutory Updates Toggle -->
                    <div style="margin: 12px 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px">
                        <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600">
                            <input v-model="reviseForm.apply_immediately" type="checkbox" style="width: auto" />
                            Apply immediately to employee salary (uncheck to submit as Pending Approval)
                        </label>
                        <button type="button" class="hr-filter-adv-btn" @click="showAdvancedPayout = !showAdvancedPayout">
                            {{ showAdvancedPayout ? 'Hide' : 'Also Edit' }} Bank &amp; Statutory Settings
                        </button>
                    </div>

                    <div v-if="showAdvancedPayout" class="hr-form-section">
                        <h3>Payout Mode &amp; Statutory Flags</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label>Payment Mode</label>
                                <select v-model="reviseForm.payment_mode">
                                    <option value="BANK">Bank Transfer</option>
                                    <option value="CASH">Cash</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Bank Name</label>
                                <input v-model="reviseForm.bank_name" placeholder="HBL / Meezan / UBL" />
                            </div>
                            <div class="field">
                                <label>IBAN / Account #</label>
                                <input v-model="reviseForm.iban" placeholder="PK..." />
                            </div>
                        </div>
                        <div style="display: flex; flex-wrap: wrap; gap: 18px; margin-top: 12px">
                            <label style="display: inline-flex; align-items: center; gap: 7px"><input v-model="reviseForm.tax_exempt" type="checkbox" style="width: auto" /> Tax Exempt</label>
                            <label style="display: inline-flex; align-items: center; gap: 7px"><input v-model="reviseForm.eobi_enabled" type="checkbox" style="width: auto" /> EOBI Enabled</label>
                            <label style="display: inline-flex; align-items: center; gap: 7px"><input v-model="reviseForm.pf_enabled" type="checkbox" style="width: auto" /> Provident Fund</label>
                            <div v-if="reviseForm.pf_enabled" style="display: inline-flex; align-items: center; gap: 6px">
                                <span>PF %:</span>
                                <input v-model.number="reviseForm.pf_employee_percent" type="number" min="0" max="50" step="0.5" style="width: 80px" />
                            </div>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showReviseModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">
                            {{ busy ? 'Saving…' : reviseForm.apply_immediately ? 'Apply Salary Revision' : 'Submit for Approval' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- MODAL 2: Bulk Salary Increment Studio -->
        <div v-if="showBulkModal" class="modal-backdrop" @click.self="showBulkModal = false">
            <div class="detail-modal" style="width: min(860px, 100%)">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Company / Department Increment Studio</span>
                        <strong>Bulk Salary Increment &amp; Cost Simulator</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="showBulkModal = false"><AppIcon name="close" /></button>
                </div>
                <div class="hr-modal-body">
                    <div class="hr-form-section">
                        <h3>1. Target Audience (Cascading Filters)</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label>Department</label>
                                <select v-model="bulkForm.department_id">
                                    <option value="">All Departments</option>
                                    <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Designation</label>
                                <select v-model="bulkForm.designation_id">
                                    <option value="">All Designations</option>
                                    <option v-for="d in bulkDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Location</label>
                                <select v-model="bulkForm.location_id">
                                    <option value="">All Locations</option>
                                    <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="hr-form-section">
                        <h3>2. Increment Rule</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label>Increment Mode</label>
                                <select v-model="bulkForm.change_mode">
                                    <option value="PERCENTAGE">Percentage (+%)</option>
                                    <option value="FIXED_AMOUNT">Fixed Amount (+PKR)</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>{{ bulkForm.change_mode === 'PERCENTAGE' ? 'Percentage (%)' : 'Fixed Amount (PKR)' }}</label>
                                <input v-model.number="bulkForm.value" type="number" step="0.01" required />
                            </div>
                            <div class="field">
                                <label>Revision Type</label>
                                <select v-model="bulkForm.revision_type">
                                    <option v-for="t in revisionTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Effective Date</label>
                                <input v-model="bulkForm.effective_date" type="date" required />
                            </div>
                            <div class="field" style="grid-column: span 2">
                                <label>Batch Remarks</label>
                                <input v-model="bulkForm.remarks" placeholder="e.g., Annual FY 2026–27 Cost of Living Adjustment" />
                            </div>
                        </div>
                        <label style="display: inline-flex; align-items: center; gap: 8px; margin-top: 10px; cursor: pointer; font-weight: 600">
                            <input v-model="bulkForm.apply_immediately" type="checkbox" style="width: auto" />
                            Apply immediately (uncheck to queue all revisions as Pending Approval)
                        </label>
                    </div>

                    <!-- Dry-Run Preview Results -->
                    <div v-if="bulkPreview" class="hr-form-section">
                        <h3>3. Cost Impact Simulation ({{ bulkPreview.affected_count }} Employees)</h3>
                        <div class="ep-salary-tiles">
                            <div class="ep-sal-tile">
                                <span>Current Monthly</span>
                                <strong>{{ money(bulkPreview.current_monthly_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile indigo">
                                <span>New Monthly</span>
                                <strong>{{ money(bulkPreview.new_monthly_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile green">
                                <span>Monthly Delta</span>
                                <strong>{{ signedMoney(bulkPreview.monthly_delta_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile">
                                <span>Annual Cost Delta</span>
                                <strong>{{ signedMoney(bulkPreview.annual_delta_minor) }}</strong>
                            </div>
                        </div>
                        <div class="table-wrap" style="max-height: 240px; overflow: auto; border: 1px solid var(--hr-border); border-radius: 10px">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Employee</th>
                                        <th>Dept</th>
                                        <th class="number">Current</th>
                                        <th class="number">Increment</th>
                                        <th class="number">New Base</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="r in bulkPreview.rows" :key="r.employee_id">
                                        <td><strong>{{ r.name }}</strong><small>{{ r.employee_code }}</small></td>
                                        <td>{{ r.department || '—' }}</td>
                                        <td class="number">{{ money(r.previous_base_minor) }}</td>
                                        <td class="number" style="color: #16a34a; font-weight: 700">{{ signedMoney(r.increment_minor) }} ({{ r.increment_percent }}%)</td>
                                        <td class="number"><strong>{{ money(r.new_base_minor) }}</strong></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showBulkModal = false">Close</button>
                        <button type="button" class="hrd-btn-ghost" :disabled="busy" @click="runBulk(true)">Preview Cost Impact</button>
                        <button type="button" class="hrd-btn-primary" :disabled="busy || !bulkPreview" @click="runBulk(false)">
                            {{ busy ? 'Processing…' : `Confirm & Apply (${bulkPreview?.affected_count || 0} Staff)` }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- MODAL 3: Employee Salary Details & Full Revision History -->
        <div v-if="showHistoryModal" class="modal-backdrop" @click.self="showHistoryModal = false">
            <div class="detail-modal" style="width: min(820px, 100%)">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Employee Compensation Dossier</span>
                        <strong>{{ historyDetail?.employee?.name || 'Loading…' }}</strong>
                    </div>
                    <div class="row-actions">
                        <button v-if="historyDetail?.employee" type="button" class="hrd-btn-primary" @click="openRevise(salaryRows.find((r) => r.id === historyDetail.employee.id) || historyDetail.employee)">
                            Revise / Increment
                        </button>
                        <button type="button" class="icon-only secondary" @click="showHistoryModal = false"><AppIcon name="close" /></button>
                    </div>
                </div>
                <div class="hr-modal-body">
                    <div v-if="historyLoading" class="empty-state">Loading salary history…</div>
                    <template v-else-if="historyDetail">
                        <div class="ep-salary-tiles">
                            <div class="ep-sal-tile indigo">
                                <span>Current Base Salary</span>
                                <strong>{{ money(historyDetail.employee.base_salary_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile">
                                <span>Monthly Stipend</span>
                                <strong>{{ money(historyDetail.employee.stipend_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile green">
                                <span>Per Day Rate</span>
                                <strong>{{ money(historyDetail.rates.per_day_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile">
                                <span>Per Hour Rate</span>
                                <strong>{{ money(historyDetail.rates.per_hour_minor) }}</strong>
                            </div>
                        </div>

                        <div v-if="historyDetail.recurring_components?.length" style="margin-bottom: 16px">
                            <h4 style="margin: 0 0 8px; font-size: 13.5px">Active Recurring Pay Components</h4>
                            <div class="hrd-chips">
                                <span
                                    v-for="c in historyDetail.recurring_components"
                                    :key="c.id"
                                    class="hrd-chip"
                                    :class="c.direction === 'EARNING' ? 'hrd-chip--success' : 'hrd-chip--danger'"
                                >
                                    {{ c.title }}: {{ c.direction === 'EARNING' ? '+' : '-' }}{{ money(c.amount_minor) }}
                                </span>
                            </div>
                        </div>

                        <h4 style="margin: 0 0 10px; font-size: 14px">Salary Revision &amp; Increment History</h4>
                        <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 10px">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Ref #</th>
                                        <th>Effective</th>
                                        <th>Type</th>
                                        <th class="number">Previous</th>
                                        <th class="number">Increment</th>
                                        <th class="number">New Base</th>
                                        <th>Status</th>
                                        <th class="number">Letter</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="rev in historyDetail.revisions" :key="rev.id">
                                        <td><strong>{{ rev.revision_number }}</strong></td>
                                        <td>{{ fmtDate(rev.effective_date) }}</td>
                                        <td>{{ typeLabel(rev.revision_type) }}<small v-if="rev.remarks">{{ rev.remarks }}</small></td>
                                        <td class="number">{{ money(rev.previous_base_minor) }}</td>
                                        <td class="number" :style="{ color: rev.increment_minor >= 0 ? '#16a34a' : '#dc2626', fontWeight: 700 }">
                                            {{ signedMoney(rev.increment_minor) }} ({{ rev.increment_percent >= 0 ? '+' : '' }}{{ Number(rev.increment_percent).toFixed(1) }}%)
                                        </td>
                                        <td class="number"><strong>{{ money(rev.new_base_minor) }}</strong></td>
                                        <td><span class="status" :class="statusBadge(rev.status)">{{ rev.status }}</span></td>
                                        <td class="number">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 9px" @click="openLetterPdf(rev.id)">PDF</button>
                                        </td>
                                    </tr>
                                    <tr v-if="!historyDetail.revisions?.length">
                                        <td colspan="8" class="empty-state">No salary revisions recorded yet. Click "Revise / Increment" to record the first revision.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</template>
