<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const route = useRoute();
const router = useRouter();
const now = new Date();

const activeTab = ref('applications'); // applications | balances
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    designations: [],
    locations: [],
    leave_types: [],
    employees_min: [],
});

// Applications Tab
const filters = reactive({
    from_date: '',
    to_date: '',
    leave_type_id: '',
    department_id: '',
    designation_id: '',
    location_id: '',
    status: 'ALL',
    search: '',
    page: 1,
});
const leaves = ref({
    data: [],
    current_page: 1,
    last_page: 1,
    total: 0,
    counts: { total: 0, pending: 0, hod_approved: 0, approved: 0, closed: 0 },
});

// Apply Leave Modal (with live balance preview!)
const showApplyModal = ref(false);
const applyDeptId = ref('');
const applyEmpBalances = ref([]);
const applyForm = reactive({
    employee_id: '',
    leave_type_id: '',
    from_date: localDateString(),
    to_date: localDateString(),
    is_half_day: false,
    reason: '',
    attachment: null,
});

// Balances Matrix Tab
const balFilter = reactive({
    year: now.getFullYear(),
    department_id: '',
    designation_id: '',
    location_id: '',
    search: '',
});
const matrix = ref({ year: now.getFullYear(), leave_types: [], rows: [] });
const matrixPager = useClientPagination(() => matrix.value.rows || [], 15);

// Allocate Annual Balances Modal
const showAllocateModal = ref(false);
const allocForm = reactive({ year: now.getFullYear(), department_id: '', carry_forward: true });

// Assign Individual Balance Modal
const showAssignModal = ref(false);
const assignDeptId = ref('');
const assignForm = reactive({
    employee_id: '',
    leave_type_id: '',
    year: now.getFullYear(),
    allocated_days: 14,
    carry_forward_days: 0,
});

// Cascading Dropdowns
const filterDesignations = computed(() =>
    filters.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(filters.department_id))
        : lookups.value.designations
);
const balDesignations = computed(() =>
    balFilter.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(balFilter.department_id))
        : lookups.value.designations
);
const applyEmployees = computed(() =>
    applyDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(applyDeptId.value))
        : lookups.value.employees_min
);
const assignEmployees = computed(() =>
    assignDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(assignDeptId.value))
        : lookups.value.employees_min
);

const selectedEmpBalanceForType = computed(() => {
    if (!applyForm.leave_type_id) return null;
    return applyEmpBalances.value.find((b) => String(b.leave_type_id) === String(applyForm.leave_type_id)) || null;
});

const statusBadge = (status) => {
    if (status === 'APPROVED') return 'success';
    if (status === 'HOD_APPROVED') return 'info';
    if (status === 'PENDING') return 'warning';
    return 'danger';
};

const initials = (name) => (name || 'EM').split(/\s+/).map((p) => p[0]).join('').slice(0, 2).toUpperCase();

async function loadLookups() {
    const res = await api.get('/hr/settings/overview');
    lookups.value = res.data.data;
}

async function loadApplications(page = 1) {
    loading.value = true;
    error.value = '';
    filters.page = page;
    try {
        const params = { ...filters, page };
        Object.keys(params).forEach((k) => {
            if (params[k] === '' || params[k] === null) delete params[k];
        });
        const res = await api.get('/hr/leaves', { params });
        leaves.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load leave applications.';
    } finally {
        loading.value = false;
    }
}

async function loadBalances() {
    loading.value = true;
    error.value = '';
    try {
        const params = { ...balFilter };
        Object.keys(params).forEach((k) => {
            if (!params[k]) delete params[k];
        });
        const res = await api.get('/hr/leave-balances', { params });
        matrix.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load leave balances.';
    } finally {
        loading.value = false;
    }
}

async function onApplyEmployeeChange() {
    applyEmpBalances.value = [];
    if (!applyForm.employee_id) return;
    try {
        const year = applyForm.from_date ? Number(applyForm.from_date.slice(0, 4)) : now.getFullYear();
        const res = await api.get(`/hr/employees/${applyForm.employee_id}/leave-balances`, { params: { year } });
        applyEmpBalances.value = res.data.data.balances || [];
    } catch {}
}

function switchTab(tab, syncUrl = true) {
    activeTab.value = tab;
    error.value = '';
    if (syncUrl) {
        router.replace({ path: '/hr/leaves', query: tab === 'applications' ? {} : { tab } });
    }
    if (tab === 'balances') loadBalances();
    else loadApplications(1);
}

function onFilterDeptChange() {
    if (filters.designation_id && !filterDesignations.value.some((d) => String(d.id) === String(filters.designation_id))) {
        filters.designation_id = '';
    }
    loadApplications(1);
}
function onBalDeptChange() {
    if (balFilter.designation_id && !balDesignations.value.some((d) => String(d.id) === String(balFilter.designation_id))) {
        balFilter.designation_id = '';
    }
    loadBalances();
}

function resetFilters() {
    Object.assign(filters, {
        from_date: '',
        to_date: '',
        leave_type_id: '',
        department_id: '',
        designation_id: '',
        location_id: '',
        status: 'ALL',
        search: '',
        page: 1,
    });
    loadApplications(1);
}

async function submitApplyLeave() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const fd = new FormData();
        fd.append('employee_id', applyForm.employee_id);
        fd.append('leave_type_id', applyForm.leave_type_id);
        fd.append('from_date', applyForm.from_date);
        fd.append('to_date', applyForm.is_half_day ? applyForm.from_date : applyForm.to_date);
        fd.append('is_half_day', applyForm.is_half_day ? '1' : '0');
        fd.append('reason', applyForm.reason);
        if (applyForm.attachment) fd.append('attachment', applyForm.attachment);

        const res = await api.post('/hr/leaves', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        showApplyModal.value = false;
        applyForm.reason = '';
        applyForm.attachment = null;
        success.value = res.data.message;
        await loadApplications(1);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to submit leave application.';
    } finally {
        busy.value = false;
    }
}

async function decideLeave(lv, stage, decision) {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post(`/hr/leaves/${lv.id}/decide`, { stage, decision });
        success.value = res.data.message;
        await loadApplications(filters.page);
    } catch (e) {
        error.value = e.response?.data?.message || 'Decision failed.';
    } finally {
        busy.value = false;
    }
}

async function cancelLeave(lv) {
    if (!confirm(`Cancel leave ${lv.request_number} and restore employee balance?`)) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/hr/leaves/${lv.id}/cancel`, { reason: 'Cancelled by HR' });
        success.value = res.data.message;
        await loadApplications(filters.page);
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to cancel leave.';
    } finally {
        busy.value = false;
    }
}

async function submitAllocate() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...allocForm, department_id: allocForm.department_id || null };
        const res = await api.post('/hr/leave-balances/allocate', payload);
        showAllocateModal.value = false;
        success.value = res.data.message;
        await loadBalances();
    } catch (e) {
        error.value = e.response?.data?.message || 'Allocation failed.';
    } finally {
        busy.value = false;
    }
}

async function submitAssignBalance() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/hr/leave-balances/assign', assignForm);
        showAssignModal.value = false;
        success.value = res.data.message;
        await loadBalances();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to assign balance.';
    } finally {
        busy.value = false;
    }
}

watch(
    () => route.query.tab,
    (tab) => {
        const target = String(tab || '') === 'balances' ? 'balances' : 'applications';
        if (target !== activeTab.value) switchTab(target, false);
    }
);

onMounted(async () => {
    await loadLookups();
    const initTab = String(route.query.tab || '') === 'balances' ? 'balances' : 'applications';
    switchTab(initTab, false);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="calendar" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Leave Management</h1>
                    <p class="hrd-toolbar__sub">Leave applications, HOD → HR approval workflow, gender &amp; overlap guards, automatic Attendance LE sync &amp; annual balance matrix</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <template v-if="activeTab === 'balances'">
                    <button v-if="can('hr.leaves.approve')" type="button" class="hrd-btn-ghost" @click="showAllocateModal = true">
                        <AppIcon name="shield" :size="14" /> Bulk Allocate Year
                    </button>
                    <button v-if="can('hr.leaves.approve')" type="button" class="hrd-btn-primary" @click="showAssignModal = true">
                        <AppIcon name="plus" :size="14" /> Assign Leave Balance
                    </button>
                </template>
                <button v-else type="button" class="hrd-btn-primary" @click="showApplyModal = true">
                    <AppIcon name="plus" :size="15" /> Apply Leave
                </button>
            </div>
        </section>

        <!-- Pill Tabs -->
        <div class="ep-pills">
            <button :class="{ active: activeTab === 'applications' }" @click="switchTab('applications')">
                <AppIcon name="file" :size="14" /> Leave Applications
            </button>
            <button :class="{ active: activeTab === 'balances' }" @click="switchTab('balances')">
                <AppIcon name="award" :size="14" /> Leave Balances Matrix
            </button>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- ==================== TAB 1: LEAVE APPLICATIONS ==================== -->
        <template v-if="activeTab === 'applications'">
            <!-- 5 Clickable Status Stat Cards -->
            <section class="hrd-kpis" style="grid-template-columns: repeat(5, minmax(0, 1fr))">
                <button type="button" class="hrd-kpi hrd-kpi--primary" :class="{ active: filters.status === 'ALL' }" @click="filters.status = 'ALL'; loadApplications(1)">
                    <span class="hrd-kpi__icon"><AppIcon name="file" :size="18" /></span>
                    <span class="hrd-kpi__meta"><span class="hrd-kpi__value">{{ leaves.counts.total }}</span><span class="hrd-kpi__label">Total Requests</span></span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--warning" :class="{ active: filters.status === 'PENDING' }" @click="filters.status = 'PENDING'; loadApplications(1)">
                    <span class="hrd-kpi__icon"><AppIcon name="alert" :size="18" /></span>
                    <span class="hrd-kpi__meta"><span class="hrd-kpi__value">{{ leaves.counts.pending }}</span><span class="hrd-kpi__label">Pending HOD</span></span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--info" :class="{ active: filters.status === 'HOD_APPROVED' }" @click="filters.status = 'HOD_APPROVED'; loadApplications(1)">
                    <span class="hrd-kpi__icon"><AppIcon name="shield" :size="18" /></span>
                    <span class="hrd-kpi__meta"><span class="hrd-kpi__value">{{ leaves.counts.hod_approved }}</span><span class="hrd-kpi__label">Awaiting HR</span></span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--success" :class="{ active: filters.status === 'APPROVED' }" @click="filters.status = 'APPROVED'; loadApplications(1)">
                    <span class="hrd-kpi__icon"><AppIcon name="award" :size="18" /></span>
                    <span class="hrd-kpi__meta"><span class="hrd-kpi__value">{{ leaves.counts.approved }}</span><span class="hrd-kpi__label">Approved (LE)</span></span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--danger" :class="{ active: filters.status === 'REJECTED' }" @click="filters.status = 'REJECTED'; loadApplications(1)">
                    <span class="hrd-kpi__icon"><AppIcon name="close" :size="18" /></span>
                    <span class="hrd-kpi__meta"><span class="hrd-kpi__value">{{ leaves.counts.closed }}</span><span class="hrd-kpi__label">Rejected / Canc.</span></span>
                </button>
            </section>

            <!-- Cascading Filter Card -->
            <section class="hr-filter-card">
                <div class="hr-filter-grid-adv" style="grid-template-columns: repeat(7, minmax(0, 1fr))">
                    <div class="field"><label>From</label><input v-model="filters.from_date" type="date" /></div>
                    <div class="field"><label>To</label><input v-model="filters.to_date" type="date" /></div>
                    <div class="field">
                        <label>Leave Type</label>
                        <select v-model="filters.leave_type_id" @change="loadApplications(1)">
                            <option value="">All Types</option>
                            <option v-for="lt in lookups.leave_types" :key="lt.id" :value="lt.id">{{ lt.name }} ({{ lt.code }})</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="filters.department_id" @change="onFilterDeptChange">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="filters.designation_id" @change="loadApplications(1)">
                            <option value="">All Designations</option>
                            <option v-for="d in filterDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                        </select>
                    </div>
                    <div class="field"><label>Search</label><input v-model="filters.search" placeholder="Name, code, LV#..." @keyup.enter="loadApplications(1)" /></div>
                    <div class="field" style="display: flex; align-items: flex-end; gap: 6px">
                        <button type="button" class="hrd-btn-primary" style="flex: 1; justify-content: center" @click="loadApplications(1)">Apply</button>
                        <button type="button" class="hrd-btn-ghost" @click="resetFilters">Reset</button>
                    </div>
                </div>
            </section>

            <!-- Applications Table -->
            <section class="hrd-card list-panel">
                <div v-if="loading" class="table-loading">Loading leave applications...</div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Leave Type</th>
                                <th>Duration</th>
                                <th>Reason</th>
                                <th>HOD Stage</th>
                                <th>HR Stage</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!loading && !leaves.data.length">
                                <td colspan="8" class="empty-state"><strong>No leave applications found</strong><span>Click "Apply Leave" to submit a new request.</span></td>
                            </tr>
                            <tr v-for="lv in leaves.data" :key="lv.id">
                                <td>
                                    <div class="hr-emp-cell">
                                        <div class="hr-avatar">
                                            <img v-if="lv.employee?.photo_url" :src="lv.employee.photo_url" :alt="lv.employee?.name" />
                                            <template v-else>{{ initials(lv.employee?.name) }}</template>
                                        </div>
                                        <div>
                                            <strong>{{ lv.employee?.name }}</strong>
                                            <small>{{ lv.employee?.employee_code }} · {{ lv.employee?.department?.name || '—' }}</small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <strong>{{ lv.leave_type?.name }}</strong>
                                    <small>{{ lv.request_number }} · {{ lv.leave_type?.is_paid ? 'Paid' : 'Unpaid' }}</small>
                                </td>
                                <td>
                                    <strong>{{ String(lv.from_date).slice(0, 10) }} → {{ String(lv.to_date).slice(0, 10) }}</strong>
                                    <small>{{ lv.total_days }} day(s) {{ lv.is_half_day ? '(Half Day)' : '' }}</small>
                                </td>
                                <td style="white-space: normal; max-width: 220px">
                                    {{ lv.reason }}
                                    <div v-if="lv.attachment_url"><a :href="lv.attachment_url" target="_blank" class="text-link">View attachment</a></div>
                                </td>
                                <td><span class="status" :class="lv.hod_status === 'APPROVED' ? 'success' : lv.hod_status === 'REJECTED' ? 'danger' : 'warning'">{{ lv.hod_status }}</span></td>
                                <td><span class="status" :class="lv.hr_status === 'APPROVED' ? 'success' : lv.hr_status === 'REJECTED' ? 'danger' : 'warning'">{{ lv.hr_status }}</span></td>
                                <td><span class="status" :class="statusBadge(lv.status)">{{ lv.status.replace('_', ' ') }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="can('hr.leaves.approve') && lv.status === 'PENDING'" type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="decideLeave(lv, 'HOD', 'APPROVED')">HOD Approve</button>
                                        <button v-if="can('hr.leaves.approve') && ['PENDING', 'HOD_APPROVED'].includes(lv.status)" type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" :disabled="busy" @click="decideLeave(lv, 'HR', 'APPROVED')">HR Approve</button>
                                        <button v-if="can('hr.leaves.approve') && ['PENDING', 'HOD_APPROVED'].includes(lv.status)" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="decideLeave(lv, 'HR', 'REJECTED')">Reject</button>
                                        <button v-if="['PENDING', 'HOD_APPROVED', 'APPROVED'].includes(lv.status)" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="cancelLeave(lv)">Cancel</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="pagination">
                    <span>Showing {{ leaves.data.length }} of {{ leaves.total }}</span>
                    <div>
                        <button class="secondary" :disabled="leaves.current_page <= 1" @click="loadApplications(leaves.current_page - 1)">Prev</button>
                        <span>Page {{ leaves.current_page }} of {{ leaves.last_page }}</span>
                        <button class="secondary" :disabled="leaves.current_page >= leaves.last_page" @click="loadApplications(leaves.current_page + 1)">Next</button>
                    </div>
                </div>
            </section>
        </template>

        <!-- ==================== TAB 2: LEAVE BALANCES MATRIX ==================== -->
        <template v-if="activeTab === 'balances'">
            <section class="hr-filter-card">
                <div class="hr-filter-grid-adv">
                    <div class="field"><label>Year</label><input v-model.number="balFilter.year" type="number" min="2020" max="2100" @change="loadBalances" /></div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="balFilter.department_id" @change="onBalDeptChange">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="balFilter.designation_id" @change="loadBalances">
                            <option value="">All Designations</option>
                            <option v-for="d in balDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Location</label>
                        <select v-model="balFilter.location_id" @change="loadBalances">
                            <option value="">All Locations</option>
                            <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                        </select>
                    </div>
                    <div class="field"><label>Search Employee</label><input v-model="balFilter.search" placeholder="Name or code..." @keyup.enter="loadBalances" /></div>
                    <div class="field" style="display: flex; align-items: flex-end">
                        <button type="button" class="hrd-btn-primary" style="width: 100%; justify-content: center" @click="loadBalances">Search</button>
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Employee Leave Balances Matrix — {{ matrix.year }}</h2>
                        <p class="hrd-card__sub">Format: <strong>Remaining</strong> / Total (with Pending &amp; Used breakdown)</p>
                    </div>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Department</th>
                                    <th v-for="lt in matrix.leave_types" :key="lt.id" class="number">{{ lt.name }} ({{ lt.code }})</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in matrixPager.pagedItems.value" :key="row.employee_id">
                                    <td><strong>{{ row.name }}</strong><small>{{ row.employee_code }} · {{ row.designation }}</small></td>
                                    <td>{{ row.department }}</td>
                                    <td v-for="lt in matrix.leave_types" :key="`${row.employee_id}-${lt.code}`" class="number">
                                        <template v-if="row.quotas[lt.code]">
                                            <strong :style="{ color: row.quotas[lt.code].remaining > 0 ? '#16a34a' : '#6c7589' }">
                                                {{ row.quotas[lt.code].remaining }}
                                            </strong>
                                            <span style="color: #6c7589"> / {{ row.quotas[lt.code].total }}</span>
                                            <small v-if="row.quotas[lt.code].used || row.quotas[lt.code].pending">
                                                U:{{ row.quotas[lt.code].used }} · P:{{ row.quotas[lt.code].pending }}
                                            </small>
                                        </template>
                                        <span v-else style="color: #98a2b3">N/A</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="matrixPager.page.value" :last-page="matrixPager.lastPage.value" :total="matrixPager.total.value" :per-page="matrixPager.perPage.value" :loading="loading" @page-change="matrixPager.setPage" @per-page-change="matrixPager.setPerPage" />
                </div>
            </section>
        </template>

        <!-- ==================== MODALS ==================== -->
        <!-- Apply Leave Modal -->
        <div v-if="showApplyModal" class="modal-backdrop" @click.self="showApplyModal = false">
            <div class="detail-modal" style="max-width: 560px">
                <div class="modal-toolbar"><div><span class="eyebrow">Leave Request</span><strong>Apply for Employee Leave</strong></div><button class="secondary icon-only" @click="showApplyModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitApplyLeave">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Department (filter)</label>
                            <select v-model="applyDeptId" @change="applyForm.employee_id = ''; applyEmpBalances = []">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="applyForm.employee_id" required @change="onApplyEmployeeChange">
                                <option value="">Select employee</option>
                                <option v-for="e in applyEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: span 2">
                            <label>Leave Type *</label>
                            <select v-model="applyForm.leave_type_id" required>
                                <option value="">Select leave type</option>
                                <option v-for="lt in lookups.leave_types" :key="lt.id" :value="lt.id">
                                    {{ lt.name }} ({{ lt.code }}) {{ lt.gender_restriction ? `[${lt.gender_restriction} Only]` : '' }} {{ lt.is_paid ? '' : '[Unpaid]' }}
                                </option>
                            </select>
                        </div>
                        <div v-if="selectedEmpBalanceForType" class="field" style="grid-column: span 2">
                            <div class="ep-sal-tile green" style="padding: 10px 14px">
                                <span>Available Balance ({{ selectedEmpBalanceForType.leave_type?.name }})</span>
                                <strong>{{ selectedEmpBalanceForType.remaining_days }} day(s) remaining</strong>
                                <small style="color: #6c7589">Allocated: {{ selectedEmpBalanceForType.allocated_days }} · Carry Forward: {{ selectedEmpBalanceForType.carry_forward_days }} · Used: {{ selectedEmpBalanceForType.used_days }} · Pending: {{ selectedEmpBalanceForType.pending_days }}</small>
                            </div>
                        </div>
                        <div class="field"><label>From Date *</label><input v-model="applyForm.from_date" type="date" required /></div>
                        <div class="field"><label>To Date *</label><input v-model="applyForm.to_date" type="date" :disabled="applyForm.is_half_day" required /></div>
                        <div class="field" style="grid-column: span 2">
                            <label style="display: flex; align-items: center; gap: 7px; cursor: pointer">
                                <input v-model="applyForm.is_half_day" type="checkbox" style="width: auto" /> Half-Day Leave (0.5 day)
                            </label>
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Reason *</label><textarea v-model="applyForm.reason" rows="3" required placeholder="State leave reason..."></textarea></div>
                        <div class="field" style="grid-column: span 2"><label>Medical / Supporting Document (optional)</label><input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" @change="(e) => (applyForm.attachment = e.target.files?.[0] || null)" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showApplyModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Submit Leave Request</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Bulk Allocate Annual Balances Modal -->
        <div v-if="showAllocateModal" class="modal-backdrop" @click.self="showAllocateModal = false">
            <div class="detail-modal" style="max-width: 460px">
                <div class="modal-toolbar"><div><span class="eyebrow">Annual Quotas</span><strong>Bulk Allocate Leave Balances</strong></div><button class="secondary icon-only" @click="showAllocateModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitAllocate">
                    <div class="field" style="margin-bottom: 10px"><label>Target Year *</label><input v-model.number="allocForm.year" type="number" required /></div>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Department (optional)</label>
                        <select v-model="allocForm.department_id">
                            <option value="">All Active Employees</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <label style="display: flex; align-items: center; gap: 7px; font-size: 12px; margin-bottom: 14px; cursor: pointer">
                        <input v-model="allocForm.carry_forward" type="checkbox" style="width: auto" /> Carry forward eligible unused Annual Leave from {{ allocForm.year - 1 }}
                    </label>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showAllocateModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Allocate Balances</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Assign Individual Balance Modal -->
        <div v-if="showAssignModal" class="modal-backdrop" @click.self="showAssignModal = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar"><div><span class="eyebrow">Manual Quota</span><strong>Assign / Adjust Employee Leave Balance</strong></div><button class="secondary icon-only" @click="showAssignModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitAssignBalance">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Department (filter)</label>
                            <select v-model="assignDeptId" @change="assignForm.employee_id = ''">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="assignForm.employee_id" required>
                                <option value="">Select employee</option>
                                <option v-for="e in assignEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Leave Type *</label>
                            <select v-model="assignForm.leave_type_id" required>
                                <option value="">Select type</option>
                                <option v-for="lt in lookups.leave_types" :key="lt.id" :value="lt.id">{{ lt.name }} ({{ lt.code }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Year *</label><input v-model.number="assignForm.year" type="number" required /></div>
                        <div class="field"><label>Allocated Days *</label><input v-model.number="assignForm.allocated_days" type="number" step="0.5" min="0" required /></div>
                        <div class="field"><label>Carry Forward Days</label><input v-model.number="assignForm.carry_forward_days" type="number" step="0.5" min="0" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showAssignModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Save Balance</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
