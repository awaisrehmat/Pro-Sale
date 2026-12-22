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
const previewBusy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    designations: [],
});
const allEmployees = ref([]);
const eligibleEmployees = ref([]);
const settlements = ref([]);
const settlementsPager = useClientPagination(settlements, 15);
const summary = ref({
    total_count: 0,
    initiated_count: 0,
    approved_count: 0,
    paid_count: 0,
    pending_payout_minor: 0,
    total_paid_minor: 0,
});

const filters = reactive({
    department_id: '',
    designation_id: '',
    employee_id: '',
    exit_type: '',
    status: '',
    search: '',
});

// Initiate / Edit Settlement Modal
const showFormModal = ref(false);
const editingSettlement = ref(null);
const formDeptId = ref('');
const previewData = ref(null);
const form = reactive({
    employee_id: '',
    exit_type: 'RESIGNATION',
    notice_date: localDateString(),
    last_working_date: localDateString(),
    notice_period_days: 30,
    waive_notice_shortfall: false,
    unpaid_salary_days: '',
    encashable_leave_days: '',
    gratuity: '',
    other_earnings: '',
    tax_deduction: '',
    other_deductions: '',
    exit_reason: '',
    notes: '',
});

// Clearance & Full Detail Workspace Modal
const activeCase = ref(null);
const clearanceEdit = reactive({
    id: null,
    department_code: '',
    status: 'CLEARED',
    asset_deduction: '',
    remarks: '',
});

// Split Cash/Bank Disbursement Modal
const disburseTarget = ref(null);
const disburseForm = reactive({
    paid_bank: 0,
    paid_cash: 0,
    payment_date: localDateString(),
    payment_reference: '',
});

const canManageExit = computed(() => can('hr.manage') || can('payroll.manage'));
const canFinancePost = computed(() => can('payroll.manage'));

// Cascading Dropdowns (Department -> Designation -> Employee)
const filterDesignations = computed(() =>
    filters.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(filters.department_id))
        : lookups.value.designations
);

const filterEmployees = computed(() =>
    allEmployees.value.filter((e) => {
        if (filters.department_id && String(e.department_id) !== String(filters.department_id)) return false;
        if (filters.designation_id && String(e.designation_id) !== String(filters.designation_id)) return false;
        return true;
    })
);

const formEmployees = computed(() => {
    const pool = editingSettlement.value ? allEmployees.value : eligibleEmployees.value;
    return formDeptId.value ? pool.filter((e) => String(e.department_id) === String(formDeptId.value)) : pool;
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

watch(formDeptId, () => {
    if (!editingSettlement.value && form.employee_id && !formEmployees.value.some((e) => String(e.id) === String(form.employee_id))) {
        form.employee_id = '';
    }
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const statusBadge = (st) => {
    if (st === 'PAID') return 'success';
    if (st === 'APPROVED') return 'info';
    if (st === 'INITIATED') return 'warning';
    return 'neutral';
};
const clrBadge = (st) => {
    if (st === 'CLEARED') return 'success';
    if (st === 'WAIVED') return 'info';
    return 'warning';
};

const disburseSplitDiffMinor = computed(() => {
    if (!disburseTarget.value) return 0;
    const bankM = Math.round(Number(disburseForm.paid_bank || 0) * 100);
    const cashM = Math.round(Number(disburseForm.paid_cash || 0) * 100);
    return (disburseTarget.value.net_payable_minor || 0) - (bankM + cashM);
});

async function loadLookups() {
    try {
        const res = await api.get('/hr/settings/overview');
        const d = res.data.data || {};
        lookups.value = {
            departments: d.departments || [],
            designations: d.designations || [],
        };
    } catch {
        // Non-blocking
    }
}

async function loadSettlements() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/hr/final-settlements', { params });
        const payload = res.data.data || {};
        summary.value = payload.summary || summary.value;
        allEmployees.value = payload.all_employees || [];
        eligibleEmployees.value = payload.eligible_employees || [];
        settlements.value = payload.data || [];

        if (activeCase.value) {
            const refreshed = settlements.value.find((s) => s.id === activeCase.value.id);
            if (refreshed) activeCase.value = refreshed;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load Final Settlements.';
    } finally {
        loading.value = false;
    }
}

function selectKpiStatus(st) {
    filters.status = filters.status === st ? '' : st;
    loadSettlements();
}

function resetFilters() {
    Object.assign(filters, {
        department_id: '',
        designation_id: '',
        employee_id: '',
        exit_type: '',
        status: '',
        search: '',
    });
    loadSettlements();
}

async function runLivePreview(resetOverrides = false) {
    if (!form.employee_id || !form.last_working_date) {
        previewData.value = null;
        return;
    }
    if (resetOverrides) {
        form.unpaid_salary_days = '';
        form.encashable_leave_days = '';
        form.gratuity = '';
    }
    previewBusy.value = true;
    try {
        const payload = {
            settlement_id: editingSettlement.value?.id || null,
            employee_id: Number(form.employee_id),
            exit_type: form.exit_type,
            notice_date: form.notice_date || null,
            last_working_date: form.last_working_date,
            notice_period_days: Number(form.notice_period_days || 0),
            waive_notice_shortfall: Boolean(form.waive_notice_shortfall),
        };
        if (form.unpaid_salary_days !== '') payload.unpaid_salary_days = Number(form.unpaid_salary_days);
        if (form.encashable_leave_days !== '') payload.encashable_leave_days = Number(form.encashable_leave_days);
        if (form.gratuity !== '') payload.gratuity = Number(form.gratuity);
        if (form.other_earnings !== '') payload.other_earnings = Number(form.other_earnings);
        if (form.tax_deduction !== '') payload.tax_deduction = Number(form.tax_deduction);
        if (form.other_deductions !== '') payload.other_deductions = Number(form.other_deductions);

        const res = await api.post('/hr/final-settlements/preview', payload);
        previewData.value = res.data.data;
        if (form.unpaid_salary_days === '') form.unpaid_salary_days = previewData.value.unpaid_salary_days;
        if (form.encashable_leave_days === '') form.encashable_leave_days = previewData.value.encashable_leave_days;
        if (form.gratuity === '') form.gratuity = Number((previewData.value.gratuity_minor || 0) / 100).toFixed(2);
    } catch {
        // Silent live preview error
    } finally {
        previewBusy.value = false;
    }
}

function openInitiateModal() {
    editingSettlement.value = null;
    formDeptId.value = '';
    previewData.value = null;
    const today = localDateString();
    Object.assign(form, {
        employee_id: '',
        exit_type: 'RESIGNATION',
        notice_date: today,
        last_working_date: today,
        notice_period_days: 30,
        waive_notice_shortfall: false,
        unpaid_salary_days: '',
        encashable_leave_days: '',
        gratuity: '',
        other_earnings: '',
        tax_deduction: '',
        other_deductions: '',
        exit_reason: '',
        notes: '',
    });
    showFormModal.value = true;
}

function openEditModal(s) {
    editingSettlement.value = s;
    formDeptId.value = s.employee?.department_id || '';
    Object.assign(form, {
        employee_id: s.employee_id,
        exit_type: s.exit_type,
        notice_date: fmtDate(s.notice_date) === '—' ? '' : fmtDate(s.notice_date),
        last_working_date: fmtDate(s.last_working_date),
        notice_period_days: s.notice_period_days,
        waive_notice_shortfall: Boolean(s.waive_notice_shortfall),
        unpaid_salary_days: s.unpaid_salary_days,
        encashable_leave_days: s.encashable_leave_days,
        gratuity: Number((s.gratuity_minor || 0) / 100).toFixed(2),
        other_earnings: Number((s.other_earnings_minor || 0) / 100).toFixed(2),
        tax_deduction: Number((s.tax_deduction_minor || 0) / 100).toFixed(2),
        other_deductions: Number(((s.breakdown_json?.manual_other_deductions_minor ?? s.other_deductions_minor) || 0) / 100).toFixed(2),
        exit_reason: s.exit_reason || '',
        notes: s.notes || '',
    });
    showFormModal.value = true;
    runLivePreview(false);
}

async function submitSettlementForm() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            employee_id: Number(form.employee_id),
            exit_type: form.exit_type,
            notice_date: form.notice_date || null,
            last_working_date: form.last_working_date,
            notice_period_days: Number(form.notice_period_days || 0),
            waive_notice_shortfall: Boolean(form.waive_notice_shortfall),
            unpaid_salary_days: form.unpaid_salary_days !== '' ? Number(form.unpaid_salary_days) : 0,
            encashable_leave_days: form.encashable_leave_days !== '' ? Number(form.encashable_leave_days) : 0,
            gratuity: form.gratuity !== '' ? Number(form.gratuity) : 0,
            other_earnings: form.other_earnings !== '' ? Number(form.other_earnings) : 0,
            tax_deduction: form.tax_deduction !== '' ? Number(form.tax_deduction) : 0,
            other_deductions: form.other_deductions !== '' ? Number(form.other_deductions) : 0,
            exit_reason: form.exit_reason || null,
            notes: form.notes || null,
        };
        const res = editingSettlement.value
            ? await api.put(`/hr/final-settlements/${editingSettlement.value.id}`, payload)
            : await api.post('/hr/final-settlements', payload);
        success.value = res.data.message || 'Final settlement saved.';
        showFormModal.value = false;
        await loadSettlements();
        activeCase.value = res.data.data;
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save final settlement.';
    } finally {
        busy.value = false;
    }
}

function openCaseDrawer(s) {
    activeCase.value = s;
    clearanceEdit.id = null;
}

function startClearanceSignOff(clr) {
    clearanceEdit.id = clr.id;
    clearanceEdit.department_code = clr.department_code;
    clearanceEdit.status = clr.status === 'PENDING' ? 'CLEARED' : clr.status;
    clearanceEdit.asset_deduction = clr.asset_deduction_minor > 0 ? Number(clr.asset_deduction_minor / 100).toFixed(2) : '';
    clearanceEdit.remarks = clr.remarks || '';
}

async function saveClearanceSignOff() {
    if (!clearanceEdit.id) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/final-settlements/clearances/${clearanceEdit.id}`, {
            status: clearanceEdit.status,
            asset_deduction: clearanceEdit.asset_deduction !== '' ? Number(clearanceEdit.asset_deduction) : 0,
            remarks: clearanceEdit.remarks || null,
        });
        success.value = res.data.message;
        clearanceEdit.id = null;
        activeCase.value = res.data.data;
        await loadSettlements();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to update clearance gate.';
    } finally {
        busy.value = false;
    }
}

async function clearAllGates(s) {
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/final-settlements/${s.id}/clear-all`, {
            remarks: 'Consolidated HR & Department Exit Clearance completed',
        });
        success.value = res.data.message;
        activeCase.value = res.data.data;
        await loadSettlements();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to clear departments.';
    } finally {
        busy.value = false;
    }
}

async function approveSettlement(s) {
    if (
        !confirm(
            `Approve Final Settlement ${s.settlement_number} for ${s.employee?.name}? This recovers active loans, transitions the employee to exited status, and posts the immutable General Ledger accrual.`
        )
    ) {
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/final-settlements/${s.id}/approve`);
        success.value = res.data.message;
        activeCase.value = res.data.data;
        await loadSettlements();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to approve final settlement.';
    } finally {
        busy.value = false;
    }
}

function openDisburseModal(s) {
    disburseTarget.value = s;
    const total = Number((s.net_payable_minor || 0) / 100);
    const preferCash = s.employee?.payment_mode === 'CASH';
    disburseForm.paid_bank = preferCash ? 0 : Number(total.toFixed(2));
    disburseForm.paid_cash = preferCash ? Number(total.toFixed(2)) : 0;
    disburseForm.payment_date = localDateString();
    disburseForm.payment_reference = `FNS-${s.settlement_number}`;
}

function setDisbursePreset(mode) {
    if (!disburseTarget.value) return;
    const total = Number(((disburseTarget.value.net_payable_minor || 0) / 100).toFixed(2));
    if (mode === 'BANK') {
        disburseForm.paid_bank = total;
        disburseForm.paid_cash = 0;
    } else if (mode === 'CASH') {
        disburseForm.paid_bank = 0;
        disburseForm.paid_cash = total;
    } else {
        const half = Number((total / 2).toFixed(2));
        disburseForm.paid_bank = half;
        disburseForm.paid_cash = Number((total - half).toFixed(2));
    }
}

async function submitDisbursement() {
    if (!disburseTarget.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/final-settlements/${disburseTarget.value.id}/disburse`, {
            paid_bank: Number(disburseForm.paid_bank || 0),
            paid_cash: Number(disburseForm.paid_cash || 0),
            payment_date: disburseForm.payment_date,
            payment_reference: disburseForm.payment_reference || null,
        });
        success.value = res.data.message;
        disburseTarget.value = null;
        activeCase.value = res.data.data;
        await loadSettlements();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to disburse final settlement.';
    } finally {
        busy.value = false;
    }
}

async function cancelSettlement(s) {
    if (!confirm(`Cancel unposted Final Settlement ${s.settlement_number}?`)) return;
    try {
        const res = await api.post(`/hr/final-settlements/${s.id}/cancel`);
        success.value = res.data.message;
        activeCase.value = null;
        await loadSettlements();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to cancel settlement.';
    }
}

async function openPdf(s, type = 'statement') {
    const endpoint =
        type === 'experience'
            ? `/hr/final-settlements/${s.id}/experience-letter/pdf`
            : `/hr/final-settlements/${s.id}/statement/pdf`;
    try {
        const res = await api.get(endpoint, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate PDF document.';
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadSettlements()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="briefcase" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Resignation, Exit Clearance &amp; Final Settlement</h1>
                    <p class="hrd-toolbar__sub">
                        4-department exit clearance gates (HOD, IT, Admin, Finance), tenure gratuity, leave encashment, loan recovery &amp; split Bank/Cash GL payout
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/hr/settings?tab=policies" class="hrd-btn-ghost">
                    <AppIcon name="settings" :size="14" /> Gratuity &amp; HR Policies
                </RouterLink>
                <button v-if="canManageExit" type="button" class="hrd-btn-primary" @click="openInitiateModal">
                    <AppIcon name="plus" :size="14" /> Initiate Exit &amp; Settlement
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
                :class="{ active: filters.status === '' }"
                @click="
                    filters.status = '';
                    loadSettlements();
                "
            >
                <span class="hrd-kpi__icon"><AppIcon name="briefcase" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.total_count }}</span>
                    <span class="hrd-kpi__label">Total Exit Cases</span>
                    <span class="hrd-kpi__hint">Resignations &amp; terminations</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--warning"
                :class="{ active: filters.status === 'INITIATED' }"
                @click="selectKpiStatus('INITIATED')"
            >
                <span class="hrd-kpi__icon"><AppIcon name="shield" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.initiated_count }}</span>
                    <span class="hrd-kpi__label">Clearance In Progress</span>
                    <span class="hrd-kpi__hint">HOD · IT · Admin · Finance gates</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--info"
                :class="{ active: filters.status === 'APPROVED' }"
                @click="selectKpiStatus('APPROVED')"
            >
                <span class="hrd-kpi__icon"><AppIcon name="ledger" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtMoney(summary.pending_payout_minor) }}</span>
                    <span class="hrd-kpi__label">Approved Awaiting Payout ({{ summary.approved_count }})</span>
                    <span class="hrd-kpi__hint">Posted to Net Salary Payable GL</span>
                </div>
            </button>

            <button
                type="button"
                class="hrd-kpi hrd-kpi--success"
                :class="{ active: filters.status === 'PAID' }"
                @click="selectKpiStatus('PAID')"
            >
                <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtMoney(summary.total_paid_minor) }}</span>
                    <span class="hrd-kpi__label">Settled &amp; Disbursed ({{ summary.paid_count }})</span>
                    <span class="hrd-kpi__hint">Full &amp; final closed cases</span>
                </div>
            </button>
        </div>

        <!-- Cascading Filters -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Final Settlements</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadSettlements">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadSettlements">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Designation</label>
                    <select v-model="filters.designation_id" @change="loadSettlements">
                        <option value="">All Designations</option>
                        <option v-for="dg in filterDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Employee</label>
                    <select v-model="filters.employee_id" @change="loadSettlements">
                        <option value="">All Employees</option>
                        <option v-for="e in filterEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Exit Type</label>
                    <select v-model="filters.exit_type" @change="loadSettlements">
                        <option value="">All Exit Types</option>
                        <option value="RESIGNATION">Resignation</option>
                        <option value="TERMINATION">Termination</option>
                        <option value="CONTRACT_END">Contract Completion</option>
                        <option value="RETIREMENT">Retirement</option>
                    </select>
                </div>
                <div class="field">
                    <label>Stage</label>
                    <select v-model="filters.status" @change="loadSettlements">
                        <option value="">All Stages</option>
                        <option value="INITIATED">Clearance In Progress</option>
                        <option value="APPROVED">Finance Approved (Unpaid)</option>
                        <option value="PAID">Disbursed &amp; Closed</option>
                        <option value="CANCELLED">Cancelled</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="FNS #, employee name..." @keyup.enter="loadSettlements" />
                </div>
            </div>
        </section>

        <!-- Final Settlements Ledger -->
        <section class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Exit &amp; Final Settlement Ledger ({{ settlements.length }})</h2>
                    <p class="hrd-card__sub">Click "Clearance &amp; Details" on any case to sign off department clearances, approve GL accrual, or post split Bank/Cash payout</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading">
                    <span class="spinner dark"></span>
                    <span>Loading exit &amp; final settlement ledger...</span>
                </div>
                <div v-else-if="!settlements.length" class="empty-state">
                    <strong>No exit or final settlement cases recorded yet.</strong>
                    <span>Click "Initiate Exit &amp; Settlement" above to compute gratuity, leave encashment, and loan recovery for a departing employee.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Settlement #</th>
                                <th>Employee</th>
                                <th>Exit Type &amp; LWD</th>
                                <th>Clearance Gates</th>
                                <th class="number">Gross Dues</th>
                                <th class="number">Recoveries</th>
                                <th class="number">Net Payable</th>
                                <th>Stage</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="s in settlementsPager.pagedItems.value" :key="s.id">
                                <td>
                                    <strong>{{ s.settlement_number }}</strong>
                                    <small>{{ Math.round((s.tenure_days || 0) / 365 * 10) / 10 }} yrs tenure</small>
                                </td>
                                <td>
                                    <RouterLink
                                        v-if="s.employee"
                                        :to="`/hr/employees/${s.employee.id}`"
                                        style="font-weight: 700; color: var(--hr-primary); text-decoration: none"
                                    >
                                        {{ s.employee.name }}
                                    </RouterLink>
                                    <small>{{ s.employee?.employee_code }} · {{ s.employee?.department?.name || 'General' }}</small>
                                </td>
                                <td>
                                    <strong>{{ s.exit_type }}</strong>
                                    <small>LWD: {{ fmtDate(s.last_working_date) }}</small>
                                </td>
                                <td>
                                    <div style="display: flex; flex-wrap: wrap; gap: 4px">
                                        <span
                                            v-for="clr in s.clearances || []"
                                            :key="clr.id"
                                            class="status"
                                            :class="clrBadge(clr.status)"
                                            style="font-size: 11.5px; padding: 2px 7px"
                                        >
                                            {{ clr.department_code }}
                                        </span>
                                    </div>
                                </td>
                                <td class="number">
                                    <strong>{{ fmtMoney(s.total_earnings_minor) }}</strong>
                                    <small v-if="s.gratuity_minor > 0">Incl. Gratuity</small>
                                </td>
                                <td class="number">
                                    <span style="color: #dc2626; font-weight: 700">{{ fmtMoney(s.total_deductions_minor) }}</span>
                                    <small v-if="s.loan_recovery_minor > 0">Loan: {{ fmtMoney(s.loan_recovery_minor) }}</small>
                                </td>
                                <td class="number">
                                    <strong style="font-size: 14px">{{ fmtMoney(s.net_payable_minor) }}</strong>
                                    <small v-if="s.status === 'PAID' && (s.paid_bank_minor > 0 || s.paid_cash_minor > 0)">
                                        Bank {{ fmtMoney(s.paid_bank_minor) }} · Cash {{ fmtMoney(s.paid_cash_minor) }}
                                    </small>
                                </td>
                                <td>
                                    <span class="status" :class="statusBadge(s.status)">{{ s.status }}</span>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openCaseDrawer(s)">
                                            <AppIcon name="shield" :size="13" /> Clearance &amp; Details
                                        </button>
                                        <button
                                            v-if="s.status === 'APPROVED' && canFinancePost"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 11px"
                                            @click="openDisburseModal(s)"
                                        >
                                            Disburse
                                        </button>
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" title="Final Settlement Statement PDF" @click="openPdf(s, 'statement')">
                                            <AppIcon name="print" :size="13" /> Statement
                                        </button>
                                        <button
                                            v-if="s.status === 'APPROVED' || s.status === 'PAID'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px"
                                            title="Experience & Relieving Certificate PDF"
                                            @click="openPdf(s, 'experience')"
                                        >
                                            <AppIcon name="award" :size="13" /> Exp. Cert
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="settlementsPager.page.value" :last-page="settlementsPager.lastPage.value" :total="settlementsPager.total.value" :per-page="settlementsPager.perPage.value" :loading="loading" @page-change="settlementsPager.setPage" @per-page-change="settlementsPager.setPerPage" />
            </div>
        </section>

        <!-- Modal 1: Initiate / Edit Exit & Final Settlement Calculator -->
        <div v-if="showFormModal" class="modal-backdrop" @click.self="showFormModal = false">
            <div class="detail-modal" style="max-width: 880px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Exit &amp; Separation Engine</span>
                        <strong>{{ editingSettlement ? `Edit Final Settlement ${editingSettlement.settlement_number}` : 'Initiate Exit & Final Settlement' }}</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="showFormModal = false"><AppIcon name="close" :size="14" /></button>
                </div>

                <form class="hr-modal-body" @submit.prevent="submitSettlementForm">
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Filter Department</label>
                            <select v-model="formDeptId" :disabled="Boolean(editingSettlement)">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="form.employee_id" :disabled="Boolean(editingSettlement)" required @change="runLivePreview(true)">
                                <option value="">Select Employee</option>
                                <option v-for="e in formEmployees" :key="e.id" :value="e.id">
                                    {{ e.employee_code }} — {{ e.name }} ({{ e.status }})
                                </option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Exit Type *</label>
                            <select v-model="form.exit_type" required @change="runLivePreview(false)">
                                <option value="RESIGNATION">Resignation</option>
                                <option value="TERMINATION">Termination</option>
                                <option value="CONTRACT_END">Contract Completion</option>
                                <option value="RETIREMENT">Retirement</option>
                            </select>
                        </div>

                        <div class="field">
                            <label>Notice Intimation Date</label>
                            <input v-model="form.notice_date" type="date" @change="runLivePreview(false)" />
                        </div>
                        <div class="field">
                            <label>Last Working Date (LWD) *</label>
                            <input v-model="form.last_working_date" type="date" required @change="runLivePreview(true)" />
                        </div>
                        <div class="field">
                            <label>Required Notice Period (Days)</label>
                            <input v-model.number="form.notice_period_days" type="number" min="0" max="180" @change="runLivePreview(false)" />
                        </div>
                    </div>

                    <div style="margin: 10px 0 14px">
                        <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; cursor: pointer">
                            <input v-model="form.waive_notice_shortfall" type="checkbox" style="width: auto" @change="runLivePreview(false)" />
                            Waive Notice Period Shortfall Deduction (if notice served is shorter than required days)
                        </label>
                    </div>

                    <!-- Entitlements & Deductions Inputs -->
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Unpaid Salary Days</label>
                            <input v-model="form.unpaid_salary_days" type="number" min="0" max="60" step="0.5" @change="runLivePreview(false)" />
                        </div>
                        <div class="field">
                            <label>
                                Encashable Leave Days
                                <span v-if="previewData" style="font-weight: 400; color: var(--hr-muted)">
                                    (Avail: {{ previewData.available_encashable_leave_days }}d)
                                </span>
                            </label>
                            <input v-model="form.encashable_leave_days" type="number" min="0" max="365" step="0.5" @change="runLivePreview(false)" />
                        </div>
                        <div class="field">
                            <label>
                                Tenure Gratuity (PKR)
                                <span v-if="previewData" style="font-weight: 400; color: var(--hr-muted)">
                                    ({{ previewData.gratuity_eligible ? `${previewData.gratuity_years} yrs eligible` : `< ${previewData.gratuity_policy_start_days}d policy` }})
                                </span>
                            </label>
                            <input v-model="form.gratuity" type="number" min="0" step="0.01" @change="runLivePreview(false)" />
                        </div>

                        <div class="field">
                            <label>Other Arrears / Bonus (PKR)</label>
                            <input v-model="form.other_earnings" type="number" min="0" step="0.01" placeholder="0.00" @change="runLivePreview(false)" />
                        </div>
                        <div class="field">
                            <label>Withholding Tax Deduction (PKR)</label>
                            <input v-model="form.tax_deduction" type="number" min="0" step="0.01" placeholder="0.00" @change="runLivePreview(false)" />
                        </div>
                        <div class="field">
                            <label>Manual Other Deductions (PKR)</label>
                            <input v-model="form.other_deductions" type="number" min="0" step="0.01" placeholder="0.00" @change="runLivePreview(false)" />
                        </div>
                    </div>

                    <!-- Live Settlement Calculation Summary Box -->
                    <div
                        v-if="previewData"
                        style="margin: 14px 0; padding: 14px 16px; border-radius: 12px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt)"
                    >
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px">
                            <strong style="font-size: 13.5px">
                                Live Final Settlement Preview
                                <span v-if="previewBusy" style="font-weight: 400; color: var(--hr-muted)">(recalculating...)</span>
                            </strong>
                            <span style="font-size: 12.5px; color: var(--hr-muted)">
                                Base: {{ fmtMoney(previewData.base_salary_snapshot_minor) }} · Daily Rate: {{ fmtMoney(previewData.per_day_rate_minor) }} · Tenure: {{ previewData.tenure_days }} days
                            </span>
                        </div>
                        <div class="ep-salary-tiles" style="margin-bottom: 8px">
                            <div class="ep-sal-tile green">
                                <span>Total Gross Entitlements</span>
                                <strong>{{ fmtMoney(previewData.total_earnings_minor) }}</strong>
                                <small>Salary {{ fmtMoney(previewData.unpaid_salary_minor) }} + Leave {{ fmtMoney(previewData.leave_encashment_minor) }} + Gratuity {{ fmtMoney(previewData.gratuity_minor) }}</small>
                            </div>
                            <div class="ep-sal-tile red">
                                <span>Loan &amp; Advance Recovery</span>
                                <strong>{{ fmtMoney(previewData.loan_recovery_minor) }}</strong>
                                <small>Active Loan Bal: {{ fmtMoney(previewData.active_loans_total_minor) }}</small>
                            </div>
                            <div class="ep-sal-tile">
                                <span>Shortfall, Tax &amp; Other Ded.</span>
                                <strong>{{ fmtMoney(previewData.notice_shortfall_deduction_minor + previewData.tax_deduction_minor + previewData.other_deductions_minor) }}</strong>
                                <small>Notice Shortfall: {{ previewData.notice_shortfall_days }}d</small>
                            </div>
                            <div class="ep-sal-tile indigo">
                                <span>Net Settlement Payable</span>
                                <strong>{{ fmtMoney(previewData.net_payable_minor) }}</strong>
                                <small>GL Expense: {{ fmtMoney(previewData.net_expense_minor) }}</small>
                            </div>
                        </div>
                        <div
                            v-if="previewData.unrecovered_loan_minor > 0"
                            style="padding: 8px 12px; border-radius: 8px; background: rgba(217, 119, 6, 0.12); color: #b45309; font-size: 12.5px; font-weight: 600"
                        >
                            Note: Active loan balance exceeds net settlement dues by {{ fmtMoney(previewData.unrecovered_loan_minor) }}. Collect the excess via Manual Loan Repayment before signing off Finance Clearance.
                        </div>
                    </div>

                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Reason for Separation</label>
                            <textarea v-model="form.exit_reason" rows="2" placeholder="e.g. Voluntary resignation for higher studies / career move"></textarea>
                        </div>
                        <div class="field">
                            <label>HR / Finance Notes</label>
                            <textarea v-model="form.notes" rows="2" placeholder="Special handover or payout instructions..."></textarea>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showFormModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">
                            {{ busy ? 'Saving...' : editingSettlement ? 'Update Final Settlement' : 'Initiate Exit & Generate Clearances' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 2: Exit Clearance & Final Settlement Case Workspace -->
        <div v-if="activeCase" class="modal-backdrop" @click.self="activeCase = null">
            <div class="detail-modal" style="max-width: 860px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ activeCase.settlement_number }} · {{ activeCase.exit_type }} · {{ activeCase.status }}</span>
                        <strong>{{ activeCase.employee?.name }} ({{ activeCase.employee?.employee_code }}) — Exit Clearance &amp; Settlement</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="activeCase = null"><AppIcon name="close" :size="14" /></button>
                </div>

                <div class="hr-modal-body" style="display: grid; gap: 14px">
                    <!-- Summary Tiles -->
                    <div class="ep-salary-tiles" style="margin-bottom: 0">
                        <div class="ep-sal-tile green"><span>Gross Entitlements</span><strong>{{ fmtMoney(activeCase.total_earnings_minor) }}</strong></div>
                        <div class="ep-sal-tile red"><span>Loan Recovery</span><strong>{{ fmtMoney(activeCase.loan_recovery_minor) }}</strong></div>
                        <div class="ep-sal-tile"><span>Total Deductions</span><strong>{{ fmtMoney(activeCase.total_deductions_minor) }}</strong></div>
                        <div class="ep-sal-tile indigo"><span>Net Payable</span><strong>{{ fmtMoney(activeCase.net_payable_minor) }}</strong></div>
                    </div>

                    <!-- 4-Department Exit Clearance Checklist -->
                    <div style="border: 1px solid var(--hr-border); border-radius: 12px; overflow: hidden">
                        <div
                            style="padding: 11px 15px; background: var(--hr-surface-alt); border-bottom: 1px solid var(--hr-border); display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap"
                        >
                            <div>
                                <strong style="font-size: 14px">Multi-Department Exit Clearance Checklist</strong>
                                <div style="font-size: 12px; color: var(--hr-muted)">
                                    All 4 gates must be CLEARED or WAIVED before Finance Approval unlocks
                                </div>
                            </div>
                            <button
                                v-if="activeCase.status === 'INITIATED' && !activeCase.all_cleared && canManageExit"
                                type="button"
                                class="hrd-btn-ghost"
                                style="padding: 5px 11px"
                                :disabled="busy"
                                @click="clearAllGates(activeCase)"
                            >
                                <AppIcon name="shield" :size="13" /> Clear All Remaining Gates
                            </button>
                        </div>

                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Dept</th>
                                        <th>Clearance Checklist</th>
                                        <th class="number">Asset Ded.</th>
                                        <th>Status</th>
                                        <th class="number">Sign-Off</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="clr in activeCase.clearances || []" :key="clr.id">
                                        <td><strong>{{ clr.department_code }}</strong></td>
                                        <td>
                                            <strong>{{ clr.title }}</strong>
                                            <small>{{ clr.remarks || clr.checklist_hint }}</small>
                                        </td>
                                        <td class="number">{{ clr.asset_deduction_minor > 0 ? fmtMoney(clr.asset_deduction_minor) : '—' }}</td>
                                        <td>
                                            <span class="status" :class="clrBadge(clr.status)">{{ clr.status }}</span>
                                            <small v-if="clr.clearer">by {{ clr.clearer.name }}</small>
                                        </td>
                                        <td class="number">
                                            <button
                                                v-if="activeCase.status === 'INITIATED' && canManageExit"
                                                type="button"
                                                class="hrd-btn-ghost"
                                                style="padding: 4px 10px"
                                                @click="startClearanceSignOff(clr)"
                                            >
                                                {{ clr.status === 'PENDING' ? 'Sign Off' : 'Update' }}
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Inline Clearance Gate Sign-Off Editor -->
                        <form
                            v-if="clearanceEdit.id && activeCase.status === 'INITIATED'"
                            style="padding: 12px 15px; border-top: 1px solid var(--hr-border); background: var(--hr-surface-alt)"
                            @submit.prevent="saveClearanceSignOff"
                        >
                            <div class="form-grid" style="grid-template-columns: 1fr 1fr 2fr auto; align-items: end">
                                <div class="field">
                                    <label>{{ clearanceEdit.department_code }} Decision</label>
                                    <select v-model="clearanceEdit.status">
                                        <option value="CLEARED">CLEARED</option>
                                        <option value="WAIVED">WAIVED</option>
                                        <option value="PENDING">PENDING</option>
                                    </select>
                                </div>
                                <div class="field">
                                    <label>Unreturned Asset Penalty (PKR)</label>
                                    <input v-model="clearanceEdit.asset_deduction" type="number" min="0" step="0.01" placeholder="0.00" />
                                </div>
                                <div class="field">
                                    <label>Clearance Remarks</label>
                                    <input v-model="clearanceEdit.remarks" placeholder="Handover verified / laptop returned..." />
                                </div>
                                <div style="display: flex; gap: 6px">
                                    <button type="button" class="hrd-btn-ghost" @click="clearanceEdit.id = null">Cancel</button>
                                    <button type="submit" class="hrd-btn-primary" :disabled="busy">Save Gate</button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- GL Audit References -->
                    <div v-if="activeCase.gl_transaction || activeCase.payment_gl_transaction" class="hr-detail-grid">
                        <div v-if="activeCase.gl_transaction" class="hr-info-item">
                            <span>Accrual GL Journal</span>
                            <strong>{{ activeCase.gl_transaction.journal_number }} ({{ fmtMoney(activeCase.gl_transaction.total_debit_minor) }})</strong>
                        </div>
                        <div v-if="activeCase.payment_gl_transaction" class="hr-info-item">
                            <span>Disbursement GL Journal</span>
                            <strong>
                                {{ activeCase.payment_gl_transaction.journal_number }} · Bank {{ fmtMoney(activeCase.paid_bank_minor) }} / Cash {{ fmtMoney(activeCase.paid_cash_minor) }}
                            </strong>
                        </div>
                    </div>

                    <!-- Case Action Bar -->
                    <div class="form-actions" style="justify-content: space-between; flex-wrap: wrap">
                        <div style="display: flex; gap: 8px; flex-wrap: wrap">
                            <button type="button" class="hrd-btn-ghost" @click="openPdf(activeCase, 'statement')">
                                <AppIcon name="print" :size="14" /> Settlement Statement PDF
                            </button>
                            <button
                                v-if="activeCase.status === 'APPROVED' || activeCase.status === 'PAID'"
                                type="button"
                                class="hrd-btn-ghost"
                                @click="openPdf(activeCase, 'experience')"
                            >
                                <AppIcon name="award" :size="14" /> Experience Certificate PDF
                            </button>
                        </div>

                        <div style="display: flex; gap: 8px; flex-wrap: wrap">
                            <template v-if="activeCase.status === 'INITIATED'">
                                <button v-if="canManageExit" type="button" class="hrd-btn-ghost" @click="cancelSettlement(activeCase)">
                                    Cancel Case
                                </button>
                                <button
                                    v-if="canManageExit"
                                    type="button"
                                    class="hrd-btn-ghost"
                                    @click="
                                        openEditModal(activeCase);
                                        activeCase = null;
                                    "
                                >
                                    <AppIcon name="edit" :size="14" /> Edit Figures
                                </button>
                                <button
                                    v-if="canFinancePost"
                                    type="button"
                                    class="hrd-btn-primary"
                                    :disabled="busy || !activeCase.all_cleared"
                                    :title="activeCase.all_cleared ? 'Approve & Post GL Accrual' : 'Complete all 4 clearance gates first'"
                                    @click="approveSettlement(activeCase)"
                                >
                                    <AppIcon name="ledger" :size="14" /> Finance Approve &amp; Post GL
                                </button>
                            </template>
                            <button
                                v-else-if="activeCase.status === 'APPROVED' && canFinancePost"
                                type="button"
                                class="hrd-btn-primary"
                                @click="openDisburseModal(activeCase)"
                            >
                                <AppIcon name="payment" :size="14" /> Disburse Split Bank / Cash Payout
                            </button>
                            <button type="button" class="hrd-btn-ghost" @click="activeCase = null">Close</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal 3: Split Bank / Cash Disbursement -->
        <div v-if="disburseTarget" class="modal-backdrop" @click.self="disburseTarget = null">
            <div class="detail-modal" style="max-width: 540px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ disburseTarget.settlement_number }} · GL Payout</span>
                        <strong>Disburse Final Settlement ({{ fmtMoney(disburseTarget.net_payable_minor) }})</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="disburseTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>

                <form class="hr-modal-body" @submit.prevent="submitDisbursement">
                    <div style="display: flex; gap: 8px; margin-bottom: 12px; flex-wrap: wrap">
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="setDisbursePreset('BANK')">100% Bank Transfer</button>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="setDisbursePreset('CASH')">100% Cash Payout</button>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="setDisbursePreset('SPLIT')">50 / 50 Split</button>
                    </div>

                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Bank Transfer Amount (PKR) *</label>
                            <input v-model.number="disburseForm.paid_bank" type="number" min="0" step="0.01" required />
                        </div>
                        <div class="field">
                            <label>Cash Payout Amount (PKR) *</label>
                            <input v-model.number="disburseForm.paid_cash" type="number" min="0" step="0.01" required />
                        </div>
                        <div class="field">
                            <label>Payment Date *</label>
                            <input v-model="disburseForm.payment_date" type="date" required />
                        </div>
                        <div class="field">
                            <label>Cheque / Bank Reference</label>
                            <input v-model="disburseForm.payment_reference" maxlength="100" placeholder="CHQ-88412 / IBFT Ref" />
                        </div>
                    </div>

                    <div
                        style="margin-top: 12px; padding: 10px 13px; border-radius: 9px; font-size: 13px; font-weight: 600"
                        :style="{
                            background: disburseSplitDiffMinor === 0 ? 'rgba(22, 163, 74, 0.1)' : 'rgba(220, 38, 38, 0.1)',
                            color: disburseSplitDiffMinor === 0 ? '#16a34a' : '#dc2626',
                        }"
                    >
                        <span v-if="disburseSplitDiffMinor === 0">
                            Balanced: Bank + Cash matches exact Net Payable ({{ fmtMoney(disburseTarget.net_payable_minor) }}).
                        </span>
                        <span v-else>
                            Allocation difference: {{ fmtMoney(Math.abs(disburseSplitDiffMinor)) }} — Bank + Cash must equal {{ fmtMoney(disburseTarget.net_payable_minor) }}.
                        </span>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="disburseTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy || disburseSplitDiffMinor !== 0">
                            {{ busy ? 'Posting GL Payout...' : 'Confirm & Post GL Disbursement' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
