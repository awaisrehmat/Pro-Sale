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

const activeTab = ref(['bills', 'rates'].includes(route.query.tab) ? route.query.tab : 'allowances');
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    designations: [],
    employees_min: [],
});

const currentRate = ref({
    petrol_rate_minor: 26200,
    diesel_rate_minor: 27000,
    hobc_rate_minor: 30500,
    effective_date: localDateString(),
});
const rateHistory = ref([]);
const ratesPager = useClientPagination(rateHistory, 15);
const activeSession = ref(null);
const summary = ref({
    entitled_staff_count: 0,
    total_allowed_liters: 0,
    monthly_liability_minor: 0,
    total_bills_count: 0,
    total_billed_liters: 0,
    total_billed_minor: 0,
    pending_claims_count: 0,
    pending_claims_minor: 0,
});
const allowances = ref([]);
const bills = ref([]);
const allowancesPager = useClientPagination(allowances, 15);
const billsPager = useClientPagination(bills, 15);

const filters = reactive({
    department_id: '',
    designation_id: '',
    employee_id: '',
    fuel_type: '',
    status: '',
    bill_status: '',
    search: '',
});

// Modal 1: Update Market Fuel Rates
const showRateModal = ref(false);
const rateForm = reactive({
    petrol_rate: 262,
    diesel_rate: 270,
    hobc_rate: 305,
    effective_date: localDateString(),
    remarks: '',
});

// Modal 2: Assign / Edit Employee Fuel Allowance (Single or Bulk)
const showAllowanceModal = ref(false);
const allowBulkMode = ref(false);
const allowDeptId = ref('');
const allowanceForm = reactive({
    employee_id: '',
    employee_ids: [],
    fuel_type: 'PETROL',
    monthly_liters: 100,
    settlement_mode: 'HYBRID',
    vehicle_number: '',
    vehicle_model: '',
    fuel_card_number: '',
    effective_date: localDateString(),
    status: 'APPROVED',
    notes: '',
});

// Modal 3: Submit Multi-Line Fuel Bill
const showBillModal = ref(false);
const billDeptId = ref('');
const billQuota = ref(null);
const billForm = reactive({
    employee_id: '',
    bill_date: localDateString(),
    fuel_type: 'PETROL',
    rate_per_liter: 262,
    narration: '',
    auto_approve: false,
    items: [{ receipt_no: '', station: '', odometer_km: '', liters: 25, amount: '', description: '' }],
});

// Modal 4: Settle Fuel Bill (Payroll / Bank / Cash)
const settleTarget = ref(null);
const settleForm = reactive({
    payout_channel: 'PAYROLL',
    payment_date: localDateString(),
    reference: '',
});

// Modal 5: Reject Fuel Bill
const rejectTarget = ref(null);
const rejectReason = ref('');

const canManageFuel = computed(() => can('hr.manage') || can('payroll.manage'));
const canPayrollSettle = computed(() => can('payroll.manage'));

watch(
    () => route.query.tab,
    (t) => {
        activeTab.value = ['bills', 'rates'].includes(t) ? t : 'allowances';
    }
);

function switchTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/hr/fuel', query: tab === 'allowances' ? {} : { tab } });
}

// Cascading Filters (Department -> Designation -> Employee)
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

const allowEmployees = computed(() =>
    allowDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(allowDeptId.value))
        : lookups.value.employees_min
);

const billEmployees = computed(() =>
    billDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(billDeptId.value))
        : lookups.value.employees_min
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

watch(
    () => billForm.employee_id,
    async (empId) => {
        if (!empId) {
            billQuota.value = null;
            return;
        }
        try {
            const res = await api.get(`/hr/fuel/employees/${empId}/quota`);
            billQuota.value = res.data.data;
            billForm.fuel_type = billQuota.value.fuel_type || 'PETROL';
            billForm.rate_per_liter = Number(((billQuota.value.rate_per_liter_minor || 26200) / 100).toFixed(2));
        } catch {
            billQuota.value = null;
        }
    }
);

const rateForType = (type) => {
    const t = String(type || 'PETROL').toUpperCase();
    if (t === 'DIESEL') return (currentRate.value.diesel_rate_minor || 0) / 100;
    if (t === 'HOBC') return (currentRate.value.hobc_rate_minor || 0) / 100;
    return (currentRate.value.petrol_rate_minor || 0) / 100;
};

watch(
    () => billForm.fuel_type,
    (ft) => {
        billForm.rate_per_liter = Number(rateForType(ft).toFixed(2));
    }
);

const allowanceLiveMonthlyValue = computed(() =>
    Math.round(Number(allowanceForm.monthly_liters || 0) * rateForType(allowanceForm.fuel_type) * 100)
);

const billTotals = computed(() => {
    let liters = 0;
    let amount = 0;
    const rate = Number(billForm.rate_per_liter || 0);
    for (const row of billForm.items) {
        const l = Number(row.liters || 0);
        const a = Number(row.amount || 0);
        if (a > 0) {
            amount += a;
            liters += l > 0 ? l : rate > 0 ? a / rate : 0;
        } else if (l > 0) {
            liters += l;
            amount += l * rate;
        }
    }
    const remaining = billQuota.value?.allowed_liters > 0 ? Number(billQuota.value.remaining_liters || 0) : null;
    const overQuota = remaining !== null && liters > remaining + 0.01;
    return {
        liters: Math.round(liters * 100) / 100,
        amountMinor: Math.round(amount * 100),
        overQuota,
    };
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const fuelTone = (ft) => (ft === 'HOBC' ? 'info' : ft === 'DIESEL' ? 'warning' : 'success');
const statusTone = (st) => {
    if (st === 'APPROVED' || st === 'PAID') return 'success';
    if (st === 'PENDING') return 'warning';
    return 'danger';
};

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

async function loadOverview() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/hr/fuel/overview', { params });
        const d = res.data.data || {};
        currentRate.value = d.current_rate || currentRate.value;
        rateHistory.value = d.rate_history || [];
        activeSession.value = d.active_session || null;
        summary.value = d.summary || summary.value;
        allowances.value = d.allowances || [];
        bills.value = d.bills || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load fuel management workspace.';
    } finally {
        loading.value = false;
    }
}

function resetFilters() {
    Object.assign(filters, {
        department_id: '',
        designation_id: '',
        employee_id: '',
        fuel_type: '',
        status: '',
        bill_status: '',
        search: '',
    });
    loadOverview();
}

function openRateModal() {
    rateForm.petrol_rate = Number(((currentRate.value.petrol_rate_minor || 26200) / 100).toFixed(2));
    rateForm.diesel_rate = Number(((currentRate.value.diesel_rate_minor || 27000) / 100).toFixed(2));
    rateForm.hobc_rate = Number(((currentRate.value.hobc_rate_minor || 30500) / 100).toFixed(2));
    rateForm.effective_date = localDateString();
    rateForm.remarks = '';
    showRateModal.value = true;
}

async function submitRates() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/hr/fuel/rates', rateForm);
        success.value = res.data.message || 'Fuel rates updated.';
        showRateModal.value = false;
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to update fuel rates.';
    } finally {
        busy.value = false;
    }
}

function openAllowanceModal(existing = null) {
    allowBulkMode.value = false;
    allowDeptId.value = existing?.employee?.department_id || '';
    Object.assign(allowanceForm, {
        employee_id: existing?.employee_id || '',
        employee_ids: [],
        fuel_type: existing?.fuel_type || 'PETROL',
        monthly_liters: existing ? Number(existing.monthly_liters) : 100,
        settlement_mode: existing?.settlement_mode || 'HYBRID',
        vehicle_number: existing?.vehicle_number || '',
        vehicle_model: existing?.vehicle_model || '',
        fuel_card_number: existing?.fuel_card_number || '',
        effective_date: existing ? fmtDate(existing.effective_date) : localDateString(),
        status: existing?.status || 'APPROVED',
        notes: existing?.notes || '',
    });
    showAllowanceModal.value = true;
}

function toggleBulkEmp(id) {
    const idx = allowanceForm.employee_ids.indexOf(id);
    if (idx === -1) allowanceForm.employee_ids.push(id);
    else allowanceForm.employee_ids.splice(idx, 1);
}

async function submitAllowance() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            fuel_type: allowanceForm.fuel_type,
            monthly_liters: Number(allowanceForm.monthly_liters || 0),
            settlement_mode: allowanceForm.settlement_mode,
            vehicle_number: allowanceForm.vehicle_number || null,
            vehicle_model: allowanceForm.vehicle_model || null,
            fuel_card_number: allowanceForm.fuel_card_number || null,
            effective_date: allowanceForm.effective_date,
            status: allowanceForm.status,
            notes: allowanceForm.notes || null,
        };
        if (allowBulkMode.value) {
            payload.employee_ids = allowanceForm.employee_ids;
        } else {
            payload.employee_id = Number(allowanceForm.employee_id);
        }
        const res = await api.post('/hr/fuel/allowances', payload);
        success.value = res.data.message;
        showAllowanceModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save fuel entitlement.';
    } finally {
        busy.value = false;
    }
}

async function changeAllowanceStatus(al, status) {
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/fuel/allowances/${al.id}/status`, { status });
        success.value = res.data.message;
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to update status.';
    } finally {
        busy.value = false;
    }
}

async function syncToPayrollSession() {
    if (!confirm('Sync all APPROVED monthly fuel entitlements (calculated at today’s Petrol/Diesel/HOBC market rates) into the active Payroll Session?')) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/hr/fuel/sync-payroll', {
            payroll_session_id: activeSession.value?.id || null,
        });
        success.value = res.data.message;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to sync fuel allowances to payroll.';
    } finally {
        busy.value = false;
    }
}

function openBillModal() {
    billDeptId.value = '';
    billQuota.value = null;
    Object.assign(billForm, {
        employee_id: '',
        bill_date: localDateString(),
        fuel_type: 'PETROL',
        rate_per_liter: Number(rateForType('PETROL').toFixed(2)),
        narration: '',
        auto_approve: false,
        items: [{ receipt_no: '', station: 'PSO Station', odometer_km: '', liters: 20, amount: '', description: '' }],
    });
    showBillModal.value = true;
}

function addBillRow() {
    billForm.items.push({ receipt_no: '', station: '', odometer_km: '', liters: '', amount: '', description: '' });
}

function syncLineAmountFromLiters(row) {
    const l = Number(row.liters || 0);
    const r = Number(billForm.rate_per_liter || 0);
    if (l > 0 && r > 0) {
        row.amount = Number((l * r).toFixed(2));
    }
}

async function submitBill() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            employee_id: Number(billForm.employee_id),
            bill_date: billForm.bill_date,
            fuel_type: billForm.fuel_type,
            rate_per_liter: Number(billForm.rate_per_liter || 0),
            narration: billForm.narration || null,
            auto_approve: Boolean(billForm.auto_approve),
            items: billForm.items.map((i) => ({
                receipt_no: i.receipt_no || null,
                station: i.station || null,
                odometer_km: i.odometer_km ? Number(i.odometer_km) : null,
                liters: i.liters !== '' ? Number(i.liters) : null,
                amount: i.amount !== '' ? Number(i.amount) : null,
                description: i.description || null,
            })),
        };
        const res = await api.post('/hr/fuel/bills', payload);
        success.value = res.data.message;
        showBillModal.value = false;
        switchTab('bills');
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to submit fuel bill.';
    } finally {
        busy.value = false;
    }
}

async function approveBill(bill) {
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/fuel/bills/${bill.id}/approve`);
        success.value = res.data.message;
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to approve fuel bill.';
    } finally {
        busy.value = false;
    }
}

function openSettleModal(bill) {
    settleTarget.value = bill;
    settleForm.payout_channel = 'PAYROLL';
    settleForm.payment_date = localDateString();
    settleForm.reference = `FUEL-${bill.bill_number}`;
}

async function submitSettleBill() {
    if (!settleTarget.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/fuel/bills/${settleTarget.value.id}/settle`, settleForm);
        success.value = res.data.message;
        settleTarget.value = null;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to settle fuel bill.';
    } finally {
        busy.value = false;
    }
}

async function submitRejectBill() {
    if (!rejectTarget.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/fuel/bills/${rejectTarget.value.id}/reject`, { reason: rejectReason.value });
        success.value = res.data.message;
        rejectTarget.value = null;
        rejectReason.value = '';
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to reject fuel bill.';
    } finally {
        busy.value = false;
    }
}

async function openBillPdf(bill) {
    try {
        const res = await api.get(`/hr/fuel/bills/${bill.id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open Fuel Bill Voucher PDF.';
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadOverview()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="fuel" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Fuel Management &amp; Vehicle Allowances</h1>
                    <p class="hrd-toolbar__sub">
                        Live Petrol / Diesel / HOBC market rates, employee monthly liter quotas, multi-line pump bill claims &amp; Payroll / GL reimbursement
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button v-if="canManageFuel" type="button" class="hrd-btn-ghost" @click="openRateModal">
                    <AppIcon name="fuel" :size="14" /> Update Fuel Rates
                </button>
                <button v-if="canPayrollSettle" type="button" class="hrd-btn-ghost" :disabled="busy" @click="syncToPayrollSession">
                    <AppIcon name="payment" :size="14" /> Sync to Payroll Session
                </button>
                <button v-if="canManageFuel" type="button" class="hrd-btn-ghost" @click="openAllowanceModal(null)">
                    <AppIcon name="plus" :size="14" /> Assign Quota
                </button>
                <button v-if="canManageFuel" type="button" class="hrd-btn-primary" @click="openBillModal">
                    <AppIcon name="plus" :size="14" /> New Fuel Bill
                </button>
            </div>
        </div>

        <!-- Live Market Fuel Rate Strip (SAG-ERP signature, elevated) -->
        <div
            style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 12px 16px; border-radius: 13px; background: var(--hr-surface); border: 1px solid var(--hr-border); margin-bottom: 16px"
        >
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap">
                <span class="hrd-chip hrd-chip--success" style="padding: 6px 12px; font-size: 13px">
                    Petrol: <strong>{{ fmtMoney(currentRate.petrol_rate_minor) }} / L</strong>
                </span>
                <span class="hrd-chip" style="padding: 6px 12px; font-size: 13px; background: rgba(217, 119, 6, 0.13); color: #d97706">
                    Diesel: <strong>{{ fmtMoney(currentRate.diesel_rate_minor) }} / L</strong>
                </span>
                <span class="hrd-chip hrd-chip--primary" style="padding: 6px 12px; font-size: 13px">
                    HOBC: <strong>{{ fmtMoney(currentRate.hobc_rate_minor) }} / L</strong>
                </span>
                <span style="font-size: 12.5px; color: var(--hr-muted)">
                    Effective {{ fmtDate(currentRate.effective_date) }}
                </span>
            </div>
            <div style="font-size: 13px; color: var(--hr-muted)">
                Active Payroll Session:
                <strong style="color: var(--hr-text)">{{ activeSession ? `${activeSession.name} (${activeSession.code})` : 'None Open' }}</strong>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 4 Executive KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))">
            <div class="hrd-kpi hrd-kpi--primary" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="customer" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.entitled_staff_count }}</span>
                    <span class="hrd-kpi__label">Entitled Staff</span>
                    <span class="hrd-kpi__hint">{{ summary.total_allowed_liters }} L / month quota</span>
                </div>
            </div>

            <div class="hrd-kpi hrd-kpi--indigo" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="fuel" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtMoney(summary.monthly_liability_minor) }}</span>
                    <span class="hrd-kpi__label">Monthly Fuel Budget</span>
                    <span class="hrd-kpi__hint">At live market rates</span>
                </div>
            </div>

            <div class="hrd-kpi hrd-kpi--success" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="file" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.total_billed_liters }} L</span>
                    <span class="hrd-kpi__label">Total Fuel Billed ({{ summary.total_bills_count }})</span>
                    <span class="hrd-kpi__hint">{{ fmtMoney(summary.total_billed_minor) }} claimed</span>
                </div>
            </div>

            <div class="hrd-kpi hrd-kpi--warning" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtMoney(summary.pending_claims_minor) }}</span>
                    <span class="hrd-kpi__label">Unsettled Fuel Claims ({{ summary.pending_claims_count }})</span>
                    <span class="hrd-kpi__hint">Awaiting approval or payout</span>
                </div>
            </div>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: activeTab === 'allowances' }" @click="switchTab('allowances')">
                <AppIcon name="fuel" :size="14" /> Fuel Allowances &amp; Quotas ({{ allowances.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'bills' }" @click="switchTab('bills')">
                <AppIcon name="receipt" :size="14" /> Fuel Bills &amp; Claims ({{ bills.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'rates' }" @click="switchTab('rates')">
                <AppIcon name="calendar" :size="14" /> Market Rate History ({{ rateHistory.length }})
            </button>
        </div>

        <!-- Shared Cascading Filter Card (Tabs 1 & 2) -->
        <section v-if="activeTab !== 'rates'" class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Fuel Records</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadOverview">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr))">
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadOverview">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Designation</label>
                    <select v-model="filters.designation_id" @change="loadOverview">
                        <option value="">All Designations</option>
                        <option v-for="dg in filterDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Employee</label>
                    <select v-model="filters.employee_id" @change="loadOverview">
                        <option value="">All Employees</option>
                        <option v-for="e in filterEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Fuel Type</label>
                    <select v-model="filters.fuel_type" @change="loadOverview">
                        <option value="">All Fuel Types</option>
                        <option value="PETROL">Petrol</option>
                        <option value="DIESEL">Diesel</option>
                        <option value="HOBC">HOBC</option>
                    </select>
                </div>
                <div v-if="activeTab === 'allowances'" class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadOverview">
                        <option value="">All Statuses</option>
                        <option value="APPROVED">Approved</option>
                        <option value="PENDING">Pending</option>
                        <option value="SUSPENDED">Suspended</option>
                    </select>
                </div>
                <div v-else class="field">
                    <label>Claim Status</label>
                    <select v-model="filters.bill_status" @change="loadOverview">
                        <option value="">All Statuses</option>
                        <option value="PENDING">Pending Approval</option>
                        <option value="APPROVED">Approved (Unpaid)</option>
                        <option value="PAID">Paid / Synced</option>
                        <option value="REJECTED">Rejected</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="Name, code, vehicle #, bill #..." @keyup.enter="loadOverview" />
                </div>
            </div>
        </section>

        <!-- TAB 1: Employee Fuel Allowances & Quotas -->
        <section v-if="activeTab === 'allowances'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Employee Fuel Allowances &amp; Monthly Quotas ({{ allowances.length }})</h2>
                    <p class="hrd-card__sub">Assigned fuel limits, vehicle/card numbers, live monthly PKR valuation, and current session bill usage</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading fuel allowances...</span></div>
                <div v-else-if="!allowances.length" class="empty-state">
                    <strong>No employee fuel entitlements assigned yet.</strong>
                    <span>Click "Assign Quota" above to set monthly Petrol, Diesel, or HOBC allowances.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Vehicle / Card</th>
                                <th>Fuel Type</th>
                                <th class="number">Monthly Quota</th>
                                <th>Session Usage</th>
                                <th class="number">Live Monthly Value</th>
                                <th>Mode &amp; Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="al in allowancesPager.pagedItems.value" :key="al.id">
                                <td>
                                    <RouterLink
                                        v-if="al.employee"
                                        :to="`/hr/employees/${al.employee.id}`"
                                        style="font-weight: 700; color: var(--hr-primary); text-decoration: none"
                                    >
                                        {{ al.employee.name }}
                                    </RouterLink>
                                    <small>{{ al.employee?.employee_code }} · {{ al.employee?.department?.name || 'General' }}</small>
                                </td>
                                <td>
                                    <strong>{{ al.vehicle_number || '—' }}</strong>
                                    <small>{{ al.vehicle_model || '' }} {{ al.fuel_card_number ? `· Card: ${al.fuel_card_number}` : '' }}</small>
                                </td>
                                <td>
                                    <span class="status" :class="fuelTone(al.fuel_type)">{{ al.fuel_type }}</span>
                                    <small>@ {{ fmtMoney(al.current_rate_minor) }}/L</small>
                                </td>
                                <td class="number">
                                    <strong>{{ Number(al.monthly_liters).toFixed(1) }} L</strong>
                                    <small>Eff. {{ fmtDate(al.effective_date) }}</small>
                                </td>
                                <td>
                                    <div style="min-width: 130px">
                                        <span style="font-size: 12.5px; font-weight: 700">
                                            {{ al.used_liters }} / {{ al.monthly_liters }} L
                                        </span>
                                        <div class="hr-comp-track" style="margin-top: 4px">
                                            <div
                                                class="hr-comp-fill"
                                                :class="al.used_liters > al.monthly_liters ? 'low' : al.used_liters > al.monthly_liters * 0.8 ? 'mid' : 'high'"
                                                :style="{ width: Math.min(100, al.monthly_liters > 0 ? (al.used_liters / al.monthly_liters) * 100 : 0) + '%' }"
                                            ></div>
                                        </div>
                                        <small>Rem: {{ al.remaining_liters }} L</small>
                                    </div>
                                </td>
                                <td class="number"><strong>{{ fmtMoney(al.monthly_value_minor) }}</strong></td>
                                <td>
                                    <span class="status" :class="statusTone(al.status)">{{ al.status }}</span>
                                    <small>{{ String(al.settlement_mode || '').replaceAll('_', ' ') }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="canManageFuel" type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openAllowanceModal(al)">
                                            <AppIcon name="edit" :size="13" /> Edit
                                        </button>
                                        <button
                                            v-if="canManageFuel && al.status !== 'APPROVED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #16a34a"
                                            @click="changeAllowanceStatus(al, 'APPROVED')"
                                        >
                                            Approve
                                        </button>
                                        <button
                                            v-if="canManageFuel && al.status === 'APPROVED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #dc2626"
                                            @click="changeAllowanceStatus(al, 'SUSPENDED')"
                                        >
                                            Suspend
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="allowancesPager.page.value" :last-page="allowancesPager.lastPage.value" :total="allowancesPager.total.value" :per-page="allowancesPager.perPage.value" :loading="loading" @page-change="allowancesPager.setPage" @per-page-change="allowancesPager.setPerPage" />
            </div>
        </section>

        <!-- TAB 2: Fuel Bills & Claims -->
        <section v-else-if="activeTab === 'bills'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Fuel Bills &amp; Reimbursement Ledger ({{ bills.length }})</h2>
                    <p class="hrd-card__sub">Multi-slip pump bills with quota checks, FPDF vouchers, and Payroll or direct Bank/Cash GL settlement</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading fuel bills...</span></div>
                <div v-else-if="!bills.length" class="empty-state">
                    <strong>No fuel bills recorded yet.</strong>
                    <span>Click "New Fuel Bill" above to log pump receipts against an employee's monthly fuel quota.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Bill #</th>
                                <th>Employee</th>
                                <th>Fuel &amp; Rate</th>
                                <th class="number">Liters</th>
                                <th class="number">Bill Amount</th>
                                <th>Status &amp; Settlement</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in billsPager.pagedItems.value" :key="b.id">
                                <td>
                                    <strong>{{ b.bill_number }}</strong>
                                    <small>{{ fmtDate(b.bill_date) }} {{ b.payroll_session ? `· ${b.payroll_session.code}` : '' }}</small>
                                </td>
                                <td>
                                    <strong>{{ b.employee?.name }}</strong>
                                    <small>{{ b.employee?.employee_code }} · {{ b.employee?.department?.name || 'General' }}</small>
                                </td>
                                <td>
                                    <span class="status" :class="fuelTone(b.fuel_type)">{{ b.fuel_type }}</span>
                                    <small>@ {{ fmtMoney(b.rate_per_liter_minor) }}/L · {{ (b.items_json || []).length }} slip(s)</small>
                                </td>
                                <td class="number">
                                    <strong>{{ Number(b.total_liters).toFixed(2) }} L</strong>
                                    <small v-if="b.exceeds_quota" style="color: #dc2626; font-weight: 700">OVER QUOTA</small>
                                </td>
                                <td class="number"><strong>{{ fmtMoney(b.total_amount_minor) }}</strong></td>
                                <td>
                                    <span class="status" :class="statusTone(b.status)">{{ b.status }}</span>
                                    <small v-if="b.payout_channel">
                                        Via {{ b.payout_channel }} {{ b.gl_transaction ? `(${b.gl_transaction.journal_number})` : '' }}
                                    </small>
                                    <small v-else-if="b.rejection_reason" style="color: #dc2626">{{ b.rejection_reason }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openBillPdf(b)">
                                            <AppIcon name="print" :size="13" /> Voucher
                                        </button>
                                        <button
                                            v-if="canManageFuel && b.status === 'PENDING'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #16a34a"
                                            @click="approveBill(b)"
                                        >
                                            Approve
                                        </button>
                                        <button
                                            v-if="canPayrollSettle && (b.status === 'APPROVED' || b.status === 'PENDING')"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 11px"
                                            @click="openSettleModal(b)"
                                        >
                                            Pay / Sync
                                        </button>
                                        <button
                                            v-if="canManageFuel && (b.status === 'PENDING' || b.status === 'APPROVED')"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #dc2626"
                                            @click="rejectTarget = b"
                                        >
                                            Reject
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="billsPager.page.value" :last-page="billsPager.lastPage.value" :total="billsPager.total.value" :per-page="billsPager.perPage.value" :loading="loading" @page-change="billsPager.setPage" @per-page-change="billsPager.setPerPage" />
            </div>
        </section>

        <!-- TAB 3: Market Rate History -->
        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Petrol, Diesel &amp; HOBC Market Rate Audit Log</h2>
                    <p class="hrd-card__sub">Historical per-liter fuel rates used for monthly allowance valuation and bill calculations</p>
                </div>
                <button v-if="canManageFuel" type="button" class="hrd-btn-primary" @click="openRateModal">
                    <AppIcon name="plus" :size="14" /> Record New Fuel Rates
                </button>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Effective Date</th>
                                <th class="number">Petrol / L</th>
                                <th class="number">Diesel / L</th>
                                <th class="number">HOBC / L</th>
                                <th>Remarks</th>
                                <th>Updated By</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in ratesPager.pagedItems.value" :key="r.id">
                                <td><strong>{{ fmtDate(r.effective_date) }}</strong></td>
                                <td class="number"><strong>{{ fmtMoney(r.petrol_rate_minor) }}</strong></td>
                                <td class="number"><strong>{{ fmtMoney(r.diesel_rate_minor) }}</strong></td>
                                <td class="number"><strong>{{ fmtMoney(r.hobc_rate_minor) }}</strong></td>
                                <td>{{ r.remarks || '—' }}</td>
                                <td>{{ r.updater?.name || 'System' }}</td>
                                <td><span class="status" :class="r.is_current ? 'success' : 'neutral'">{{ r.is_current ? 'CURRENT' : 'HISTORICAL' }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="ratesPager.page.value" :last-page="ratesPager.lastPage.value" :total="ratesPager.total.value" :per-page="ratesPager.perPage.value" @page-change="ratesPager.setPage" @per-page-change="ratesPager.setPerPage" />
            </div>
        </section>

        <!-- Modal 1: Update Fuel Rates -->
        <div v-if="showRateModal" class="modal-backdrop" @click.self="showRateModal = false">
            <div class="detail-modal" style="max-width: 520px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Fuel Rate Configuration</span><strong>Update Petrol, Diesel &amp; HOBC Rates</strong></div>
                    <button type="button" class="icon-only secondary" @click="showRateModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitRates">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr">
                        <div class="field"><label>Petrol (PKR/L) *</label><input v-model.number="rateForm.petrol_rate" type="number" step="0.01" min="1" required /></div>
                        <div class="field"><label>Diesel (PKR/L) *</label><input v-model.number="rateForm.diesel_rate" type="number" step="0.01" min="1" required /></div>
                        <div class="field"><label>HOBC (PKR/L) *</label><input v-model.number="rateForm.hobc_rate" type="number" step="0.01" min="1" required /></div>
                    </div>
                    <div class="form-grid" style="grid-template-columns: 1fr 2fr; margin-top: 10px">
                        <div class="field"><label>Effective Date *</label><input v-model="rateForm.effective_date" type="date" required /></div>
                        <div class="field"><label>Notification / Remarks</label><input v-model="rateForm.remarks" placeholder="e.g. OGRA fortnightly revision" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showRateModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Updating...' : 'Save Live Fuel Rates' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 2: Assign / Edit Employee Fuel Quota -->
        <div v-if="showAllowanceModal" class="modal-backdrop" @click.self="showAllowanceModal = false">
            <div class="detail-modal" style="max-width: 660px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Fuel Entitlement</span><strong>Assign Employee Fuel Quota</strong></div>
                    <button type="button" class="icon-only secondary" @click="showAllowanceModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitAllowance">
                    <div style="margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap">
                        <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; cursor: pointer">
                            <input v-model="allowBulkMode" type="checkbox" style="width: auto" />
                            Bulk Assign to Multiple Employees
                        </label>
                        <span class="hrd-chip hrd-chip--primary">
                            Est. Monthly Value: <strong>{{ fmtMoney(allowanceLiveMonthlyValue) }}</strong>
                        </span>
                    </div>

                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Filter by Department</label>
                            <select v-model="allowDeptId">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div v-if="!allowBulkMode" class="field">
                            <label>Employee *</label>
                            <select v-model="allowanceForm.employee_id" required>
                                <option value="">Select Employee</option>
                                <option v-for="e in allowEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                            </select>
                        </div>
                        <div v-else class="field" style="grid-column: 1 / -1">
                            <label>Select Employees ({{ allowanceForm.employee_ids.length }} selected) *</label>
                            <div style="max-height: 150px; overflow-y: auto; border: 1px solid var(--hr-border); border-radius: 9px; padding: 8px; display: grid; grid-template-columns: 1fr 1fr; gap: 6px">
                                <label
                                    v-for="e in allowEmployees"
                                    :key="e.id"
                                    style="display: flex; align-items: center; gap: 7px; font-size: 13px; cursor: pointer"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="allowanceForm.employee_ids.includes(e.id)"
                                        style="width: auto"
                                        @change="toggleBulkEmp(e.id)"
                                    />
                                    {{ e.employee_code }} — {{ e.name }}
                                </label>
                            </div>
                        </div>

                        <div class="field">
                            <label>Fuel Type *</label>
                            <select v-model="allowanceForm.fuel_type" required>
                                <option value="PETROL">Petrol ({{ fmtMoney(currentRate.petrol_rate_minor) }}/L)</option>
                                <option value="DIESEL">Diesel ({{ fmtMoney(currentRate.diesel_rate_minor) }}/L)</option>
                                <option value="HOBC">HOBC ({{ fmtMoney(currentRate.hobc_rate_minor) }}/L)</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Allowed Monthly Liters *</label>
                            <input v-model.number="allowanceForm.monthly_liters" type="number" min="0" max="2000" step="0.5" required />
                        </div>
                        <div class="field">
                            <label>Settlement Mode</label>
                            <select v-model="allowanceForm.settlement_mode">
                                <option value="HYBRID">Hybrid (Payroll Sync + Bill Claims)</option>
                                <option value="PAYROLL_ALLOWANCE">Monthly Payroll Allowance Only</option>
                                <option value="BILL_REIMBURSEMENT">Actual Fuel Bill Reimbursement Only</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Status</label>
                            <select v-model="allowanceForm.status">
                                <option value="APPROVED">Approved (Active)</option>
                                <option value="PENDING">Pending Approval</option>
                                <option value="SUSPENDED">Suspended</option>
                            </select>
                        </div>
                        <div class="field"><label>Vehicle Reg #</label><input v-model="allowanceForm.vehicle_number" placeholder="LEA-4421" /></div>
                        <div class="field"><label>Vehicle Model</label><input v-model="allowanceForm.vehicle_model" placeholder="Toyota Corolla 1.6" /></div>
                        <div class="field"><label>Fuel Card #</label><input v-model="allowanceForm.fuel_card_number" placeholder="PSO-774012" /></div>
                        <div class="field"><label>Effective Date *</label><input v-model="allowanceForm.effective_date" type="date" required /></div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showAllowanceModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Saving...' : 'Save Fuel Entitlement' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 3: Submit Multi-Line Fuel Bill -->
        <div v-if="showBillModal" class="modal-backdrop" @click.self="showBillModal = false">
            <div class="detail-modal" style="max-width: 860px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Fuel Consumption &amp; Reimbursement</span><strong>Submit New Fuel Bill (Multi-Slip)</strong></div>
                    <button type="button" class="icon-only secondary" @click="showBillModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitBill">
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Filter Department</label>
                            <select v-model="billDeptId">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="billForm.employee_id" required>
                                <option value="">Select Employee</option>
                                <option v-for="e in billEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Bill Date *</label><input v-model="billForm.bill_date" type="date" required /></div>

                        <div class="field">
                            <label>Fuel Type *</label>
                            <select v-model="billForm.fuel_type" required>
                                <option value="PETROL">Petrol</option>
                                <option value="DIESEL">Diesel</option>
                                <option value="HOBC">HOBC</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Per-Liter Rate (PKR) *</label>
                            <input v-model.number="billForm.rate_per_liter" type="number" step="0.01" min="1" required />
                        </div>
                        <div class="field" style="display: flex; align-items: flex-end">
                            <label style="display: inline-flex; align-items: center; gap: 7px; font-weight: 600; cursor: pointer">
                                <input v-model="billForm.auto_approve" type="checkbox" style="width: auto" />
                                Auto-Approve Immediately
                            </label>
                        </div>
                    </div>

                    <!-- Live Employee Quota Check Banner -->
                    <div
                        v-if="billQuota"
                        style="margin: 12px 0; padding: 11px 14px; border-radius: 10px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px"
                    >
                        <div style="font-size: 13px">
                            <strong>{{ billQuota.employee_name }}</strong> ({{ billQuota.department_name }}) ·
                            Quota: <strong>{{ billQuota.allowed_liters }} L {{ billQuota.fuel_type }}</strong> ·
                            Used: <strong>{{ billQuota.used_liters }} L</strong> ·
                            Remaining: <strong>{{ billQuota.remaining_liters }} L</strong>
                        </div>
                        <span v-if="billTotals.overQuota" class="status danger">EXCEEDS MONTHLY QUOTA</span>
                        <span v-else class="status success">WITHIN QUOTA</span>
                    </div>

                    <!-- Multi-Line Pump Receipts Repeater -->
                    <div style="display: flex; justify-content: space-between; align-items: center; margin: 12px 0 8px">
                        <strong style="font-size: 13.5px">
                            Fuel Pump Slips · Total: {{ billTotals.liters }} L ({{ fmtMoney(billTotals.amountMinor) }})
                        </strong>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="addBillRow">
                            <AppIcon name="plus" :size="13" /> Add Slip Row
                        </button>
                    </div>

                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin-bottom: 12px">
                        <table>
                            <thead>
                                <tr>
                                    <th>Receipt #</th>
                                    <th>Station</th>
                                    <th>Odometer</th>
                                    <th>Liters</th>
                                    <th>Amount (PKR)</th>
                                    <th>Notes</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(row, idx) in billForm.items" :key="idx">
                                    <td><input v-model="row.receipt_no" placeholder="RCP-101" /></td>
                                    <td><input v-model="row.station" placeholder="PSO / Shell" /></td>
                                    <td><input v-model="row.odometer_km" type="number" min="0" placeholder="45210" /></td>
                                    <td>
                                        <input
                                            v-model="row.liters"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="25"
                                            @input="syncLineAmountFromLiters(row)"
                                        />
                                    </td>
                                    <td><input v-model="row.amount" type="number" step="0.01" min="0" placeholder="Auto" /></td>
                                    <td><input v-model="row.description" placeholder="Site visit" /></td>
                                    <td>
                                        <button
                                            v-if="billForm.items.length > 1"
                                            type="button"
                                            class="secondary icon-only danger-button"
                                            @click="billForm.items.splice(idx, 1)"
                                        >
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="field">
                        <label>Narration / Purpose</label>
                        <textarea v-model="billForm.narration" rows="2" placeholder="Official field visits, client meetings, or monthly vehicle refueling..."></textarea>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showBillModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Submitting...' : 'Submit Fuel Bill' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 4: Settle Fuel Bill (Payroll / Bank / Cash GL) -->
        <div v-if="settleTarget" class="modal-backdrop" @click.self="settleTarget = null">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ settleTarget.bill_number }}</span>
                        <strong>Settle Fuel Claim ({{ fmtMoney(settleTarget.total_amount_minor) }})</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="settleTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitSettleBill">
                    <div class="field" style="margin-bottom: 12px">
                        <label>Settlement / Payout Channel *</label>
                        <select v-model="settleForm.payout_channel" required>
                            <option value="PAYROLL">Include in Active Payroll Session (FUEL Pay Component)</option>
                            <option value="BANK">Direct Bank Transfer (Posts Immediate GL Journal)</option>
                            <option value="CASH">Direct Cash Reimbursement (Posts Immediate GL Journal)</option>
                        </select>
                    </div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Payment / Sync Date *</label><input v-model="settleForm.payment_date" type="date" required /></div>
                        <div class="field"><label>Reference #</label><input v-model="settleForm.reference" placeholder="Voucher / IBFT Ref" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="settleTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Settling...' : 'Confirm Settlement' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 5: Reject Fuel Bill -->
        <div v-if="rejectTarget" class="modal-backdrop" @click.self="rejectTarget = null">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">{{ rejectTarget.bill_number }}</span><strong>Reject Fuel Bill</strong></div>
                    <button type="button" class="icon-only secondary" @click="rejectTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitRejectBill">
                    <div class="field">
                        <label>Rejection Reason *</label>
                        <textarea v-model="rejectReason" rows="3" required placeholder="e.g. Missing original pump receipt or duplicate claim"></textarea>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 12px">
                        <button type="button" class="hrd-btn-ghost" @click="rejectTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Rejecting...' : 'Confirm Rejection' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
