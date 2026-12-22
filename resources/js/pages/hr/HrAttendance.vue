<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import { localDateString, localMonthStartString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const route = useRoute();
const router = useRouter();
const activeTab = ref('register'); // register | adjustments | overtime | grace
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    designations: [],
    locations: [],
    biometric_devices: [],
    employees_min: [],
});

// Tab 1: Attendance Register
const attFilters = reactive({
    from_date: localMonthStartString(),
    to_date: localDateString(),
    employee_id: '',
    department_id: '',
    designation_id: '',
    status: 'ALL',
    search: '',
    page: 1,
});
const register = ref({
    data: [],
    current_page: 1,
    last_page: 1,
    total: 0,
    summary: { total: 0, present: 0, late: 0, absent: 0, leave: 0, holiday: 0, weekly_off: 0, exempted: 0, half_day: 0 },
});

// Modals
const showMarkModal = ref(false);
const markDeptId = ref('');
const markForm = reactive({ employee_id: '', attendance_date: localDateString(), check_in: '09:00', check_out: '18:00', status: '', remarks: '' });

const showGenerateModal = ref(false);
const genForm = reactive({ from_date: localDateString(), to_date: localDateString(), department_id: '' });

const showCsvModal = ref(false);
const csvFile = ref(null);
const csvText = ref('');

const showBioModal = ref(false);
const bioForm = reactive({ device_id: '', from_date: localDateString(), to_date: localDateString() });

// Tab 2: Time Adjustments
const adjustments = ref({ data: [], current_page: 1, last_page: 1, total: 0 });
const adjFilter = reactive({ search: '', hr_status: '' });
const showAdjModal = ref(false);
const adjDeptId = ref('');
const adjForm = reactive({ employee_id: '', attendance_date: localDateString(), adjustment_type: 'BOTH', requested_check_in: '09:00', requested_check_out: '18:00', reason: '' });

// Tab 3: Overtime
const now = new Date();
const otFilter = reactive({ year: now.getFullYear(), month: now.getMonth() + 1, department_id: '', overtime_status: '' });
const overtimeData = ref({ summary: { records_count: 0, pending_count: 0, total_logged_minutes: 0, total_approved_minutes: 0 }, records: [] });
const overtimePager = useClientPagination(() => overtimeData.value.records || [], 15);

// Tab 4: Grace Periods
const gpFilter = reactive({ year: now.getFullYear(), month: now.getMonth() + 1, department_id: '', location_id: '', designation_id: '', search: '' });
const graceRows = ref([]);
const gracePager = useClientPagination(graceRows, 15);
const showBulkGpModal = ref(false);
const bulkGpForm = reactive({ year: now.getFullYear(), month: now.getMonth() + 1, total_minutes: 60, department_id: '', location_id: '', designation_id: '' });
const editingGp = ref(null);
const gpEditMins = ref(60);

// Cascading Dropdowns: Department -> Designations -> Employees (SAG-ERP pattern)
const selectedAttDept = computed(() =>
    lookups.value.departments.find((d) => String(d.id) === String(attFilters.department_id)) || null
);
const regDesignations = computed(() => {
    if (!attFilters.department_id) return lookups.value.designations;
    return lookups.value.designations.filter(
        (d) => !d.department_id || String(d.department_id) === String(attFilters.department_id)
    );
});
const regEmployees = computed(() =>
    lookups.value.employees_min.filter((e) => {
        if (attFilters.department_id && String(e.department_id) !== String(attFilters.department_id)) return false;
        if (attFilters.designation_id && String(e.designation_id) !== String(attFilters.designation_id)) return false;
        return true;
    })
);
const markEmployees = computed(() =>
    markDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(markDeptId.value))
        : lookups.value.employees_min
);
const adjEmployees = computed(() =>
    adjDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(adjDeptId.value))
        : lookups.value.employees_min
);
const gpDesignations = computed(() =>
    gpFilter.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(gpFilter.department_id))
        : lookups.value.designations
);
const bulkGpDesignations = computed(() =>
    bulkGpForm.department_id
        ? lookups.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(bulkGpForm.department_id))
        : lookups.value.designations
);

function onAttDepartmentChange() {
    if (attFilters.designation_id && !regDesignations.value.some((d) => String(d.id) === String(attFilters.designation_id))) {
        attFilters.designation_id = '';
    }
    if (attFilters.employee_id && !regEmployees.value.some((e) => String(e.id) === String(attFilters.employee_id))) {
        attFilters.employee_id = '';
    }
    loadRegister(1);
}
function onAttDesignationChange() {
    if (attFilters.employee_id && !regEmployees.value.some((e) => String(e.id) === String(attFilters.employee_id))) {
        attFilters.employee_id = '';
    }
    loadRegister(1);
}
function onGpDepartmentChange() {
    if (gpFilter.designation_id && !gpDesignations.value.some((d) => String(d.id) === String(gpFilter.designation_id))) {
        gpFilter.designation_id = '';
    }
    loadGracePeriods();
}
function onBulkGpDepartmentChange() {
    if (bulkGpForm.designation_id && !bulkGpDesignations.value.some((d) => String(d.id) === String(bulkGpForm.designation_id))) {
        bulkGpForm.designation_id = '';
    }
}
function onMarkDeptChange() {
    if (markForm.employee_id && !markEmployees.value.some((e) => String(e.id) === String(markForm.employee_id))) {
        markForm.employee_id = '';
    }
}
function onAdjDeptChange() {
    if (adjForm.employee_id && !adjEmployees.value.some((e) => String(e.id) === String(adjForm.employee_id))) {
        adjForm.employee_id = '';
    }
}

const statusMeta = {
    P: { label: 'Present', badge: 'success', color: '#16a34a' },
    L: { label: 'Late', badge: 'warning', color: '#d97706' },
    LE: { label: 'Leave', badge: 'neutral', color: '#475569' },
    A: { label: 'Absent', badge: 'danger', color: '#dc2626' },
    H: { label: 'Holiday', badge: 'info', color: '#0284c7' },
    WO: { label: 'Weekly Off', badge: 'neutral', color: '#7c3aed' },
    E: { label: 'Exempted', badge: 'info', color: '#0d9488' },
    HD: { label: 'Half Day', badge: 'warning', color: '#ea580c' },
};

const summaryTiles = computed(() => {
    const s = register.value.summary || {};
    return [
        { code: 'P', label: 'Present', val: s.present || 0, cls: 'att-tile--p', color: '#16a34a' },
        { code: 'L', label: 'Late', val: s.late || 0, cls: 'att-tile--l', color: '#d97706' },
        { code: 'LE', label: 'Leave', val: s.leave || 0, cls: 'att-tile--le', color: '#475569' },
        { code: 'A', label: 'Absent', val: s.absent || 0, cls: 'att-tile--a', color: '#dc2626' },
        { code: 'H', label: 'Holiday', val: s.holiday || 0, cls: 'att-tile--h', color: '#0284c7' },
        { code: 'WO', label: 'Weekly Off', val: s.weekly_off || 0, cls: 'att-tile--wo', color: '#7c3aed' },
        { code: 'E', label: 'Exempted', val: s.exempted || 0, cls: 'att-tile--e', color: '#0d9488' },
        { code: 'HD', label: 'Half Day', val: s.half_day || 0, cls: 'att-tile--hd', color: '#ea580c' },
    ];
});

const fmtTime = (dt) => {
    if (!dt) return '--:--';
    const m = String(dt).match(/(\d{2}:\d{2})/);
    return m ? m[1] : String(dt).slice(11, 16);
};
const fmtMins = (mins) => {
    if (!mins) return '—';
    const h = Math.floor(mins / 60);
    const m = mins % 60;
    return h > 0 ? `${h}h ${m}m` : `${m}m`;
};
const initials = (name) => (name || 'EM').split(/\s+/).map((p) => p[0]).join('').slice(0, 2).toUpperCase();

async function loadLookups() {
    const res = await api.get('/hr/settings/overview');
    lookups.value = res.data.data;
    if (lookups.value.biometric_devices?.length && !bioForm.device_id) {
        bioForm.device_id = lookups.value.biometric_devices[0].id;
    }
}

async function loadRegister(page = 1) {
    loading.value = true;
    error.value = '';
    attFilters.page = page;
    try {
        const params = { ...attFilters, page };
        Object.keys(params).forEach((k) => {
            if (params[k] === '' || params[k] === null) delete params[k];
        });
        const res = await api.get('/hr/attendance', { params });
        register.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load attendance register.';
    } finally {
        loading.value = false;
    }
}

async function loadAdjustments(page = 1) {
    loading.value = true;
    try {
        const res = await api.get('/hr/time-adjustments', { params: { ...adjFilter, page } });
        adjustments.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load time adjustments.';
    } finally {
        loading.value = false;
    }
}

async function loadOvertime() {
    loading.value = true;
    try {
        const params = { ...otFilter };
        if (!params.department_id) delete params.department_id;
        if (!params.overtime_status) delete params.overtime_status;
        const res = await api.get('/hr/overtime', { params });
        overtimeData.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load overtime queue.';
    } finally {
        loading.value = false;
    }
}

async function loadGracePeriods() {
    loading.value = true;
    try {
        const params = { ...gpFilter };
        Object.keys(params).forEach((k) => {
            if (!params[k]) delete params[k];
        });
        const res = await api.get('/hr/grace-periods', { params });
        graceRows.value = res.data.data.rows || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load grace periods.';
    } finally {
        loading.value = false;
    }
}

function switchTab(tab, syncUrl = true) {
    activeTab.value = tab;
    error.value = '';
    if (syncUrl) {
        router.replace({ path: '/hr/attendance', query: tab === 'register' ? {} : { tab } });
    }
    if (tab === 'register') loadRegister(1);
    else if (tab === 'adjustments') loadAdjustments();
    else if (tab === 'overtime') loadOvertime();
    else if (tab === 'grace') loadGracePeriods();
}

function toggleStatusTile(code) {
    attFilters.status = attFilters.status === code ? 'ALL' : code;
    loadRegister(1);
}

function openQuickEdit(row) {
    Object.assign(markForm, {
        employee_id: row.employee_id,
        attendance_date: String(row.attendance_date).slice(0, 10),
        check_in: row.check_in ? fmtTime(row.check_in) : '',
        check_out: row.check_out ? fmtTime(row.check_out) : '',
        status: '',
        remarks: row.remarks || '',
    });
    showMarkModal.value = true;
}

async function submitMark() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...markForm };
        if (!payload.check_in) payload.check_in = null;
        if (!payload.check_out) payload.check_out = null;
        if (!payload.status) payload.status = null;
        await api.post('/hr/attendance/mark', payload);
        showMarkModal.value = false;
        success.value = 'Attendance record updated and recalculated.';
        await loadRegister(attFilters.page);
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to save attendance.';
    } finally {
        busy.value = false;
    }
}

async function submitGenerate() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...genForm, department_id: genForm.department_id || null };
        const res = await api.post('/hr/attendance/generate', payload);
        showGenerateModal.value = false;
        success.value = res.data.message;
        await loadRegister(1);
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to generate daily sheet.';
    } finally {
        busy.value = false;
    }
}

function downloadSampleCsv() {
    const today = localDateString();
    const sample = `biometric_code,punch_time,direction\n1001,${today} 08:55:00,IN\n1001,${today} 18:05:00,OUT\n1002,${today} 09:08:00,IN\n1002,${today} 18:00:00,OUT\n`;
    const blob = new Blob([sample], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `attendance-punches-sample-${today}.csv`;
    a.click();
    URL.revokeObjectURL(url);
}

async function submitCsvImport() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const fd = new FormData();
        if (csvFile.value) fd.append('file', csvFile.value);
        if (csvText.value.trim()) fd.append('csv_text', csvText.value.trim());
        const res = await api.post('/hr/attendance/import-csv', fd, { headers: { 'Content-Type': 'multipart/form-data' } });
        showCsvModal.value = false;
        csvFile.value = null;
        csvText.value = '';
        success.value = res.data.message;
        await loadRegister(1);
    } catch (e) {
        error.value = e.response?.data?.message || 'CSV punch import failed.';
    } finally {
        busy.value = false;
    }
}

async function submitBioSync() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/hr/attendance/sync-biotime', bioForm);
        showBioModal.value = false;
        success.value = res.data.message;
        await loadRegister(1);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'BioTime sync failed.';
    } finally {
        busy.value = false;
    }
}

async function submitTimeAdjustment() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...adjForm };
        if (payload.adjustment_type === 'CHECK_IN') payload.requested_check_out = null;
        if (payload.adjustment_type === 'CHECK_OUT') payload.requested_check_in = null;
        await api.post('/hr/time-adjustments', payload);
        showAdjModal.value = false;
        adjForm.reason = '';
        success.value = 'Time adjustment request submitted for Manager & HR review.';
        await loadAdjustments();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to submit time adjustment.';
    } finally {
        busy.value = false;
    }
}

async function decideAdjustment(adj, stage, decision) {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post(`/hr/time-adjustments/${adj.id}/decide`, { stage, decision });
        success.value = res.data.message;
        await loadAdjustments();
    } catch (e) {
        error.value = e.response?.data?.message || 'Decision failed.';
    } finally {
        busy.value = false;
    }
}

async function decideOvertime(rec, decision) {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post(`/hr/overtime/${rec.id}/decide`, {
            decision,
            approved_minutes: decision === 'APPROVED' ? rec.overtime_minutes : 0,
        });
        success.value = res.data.message;
        await loadOvertime();
    } catch (e) {
        error.value = e.response?.data?.message || 'Overtime update failed.';
    } finally {
        busy.value = false;
    }
}

async function saveSingleGp(row) {
    busy.value = true;
    error.value = '';
    try {
        await api.put(`/hr/grace-periods/${row.id}`, { total_minutes: gpEditMins.value });
        editingGp.value = null;
        success.value = `Grace period updated for ${row.name}.`;
        await loadGracePeriods();
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to update grace period.';
    } finally {
        busy.value = false;
    }
}

async function submitBulkGp() {
    busy.value = true;
    error.value = '';
    try {
        const payload = {
            ...bulkGpForm,
            department_id: bulkGpForm.department_id || null,
            location_id: bulkGpForm.location_id || null,
            designation_id: bulkGpForm.designation_id || null,
        };
        const res = await api.post('/hr/grace-periods/bulk', payload);
        showBulkGpModal.value = false;
        success.value = res.data.message;
        await loadGracePeriods();
    } catch (e) {
        error.value = e.response?.data?.message || 'Bulk grace period update failed.';
    } finally {
        busy.value = false;
    }
}

watch(
    () => route.query.tab,
    (newTab) => {
        const target = ['adjustments', 'overtime', 'grace'].includes(String(newTab || '')) ? String(newTab) : 'register';
        if (target !== activeTab.value) {
            switchTab(target, false);
        }
    }
);

onMounted(async () => {
    if (route.query.status) attFilters.status = String(route.query.status);
    if (route.query.department_id) attFilters.department_id = String(route.query.department_id);
    if (route.query.from_date) attFilters.from_date = String(route.query.from_date);
    if (route.query.to_date) attFilters.to_date = String(route.query.to_date);
    await loadLookups();
    const initialTab = ['adjustments', 'overtime', 'grace'].includes(String(route.query.tab || ''))
        ? String(route.query.tab)
        : 'register';
    switchTab(initialTab, false);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="calendar" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Attendance &amp; Time Management</h1>
                    <p class="hrd-toolbar__sub">Live biometric sync, CSV punch import, monthly grace banks, 2-stage time adjustments &amp; overtime approvals</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/hr/rosters" class="hrd-btn-ghost"><AppIcon name="briefcase" :size="14" /> Shift Rosters</RouterLink>
                <button type="button" class="hrd-btn-ghost" @click="showCsvModal = true"><AppIcon name="upload" :size="14" /> Import CSV Punches</button>
                <button type="button" class="hrd-btn-ghost" @click="showBioModal = true"><AppIcon name="shield" :size="14" /> Sync BioTime</button>
                <button type="button" class="hrd-btn-primary" @click="showMarkModal = true"><AppIcon name="plus" :size="14" /> Mark Attendance</button>
            </div>
        </section>

        <!-- SAG-ERP Top Pill Switcher -->
        <div class="ep-pills">
            <button :class="{ active: activeTab === 'register' }" @click="switchTab('register')">
                <AppIcon name="calendar" :size="14" /> Live Attendance Register
            </button>
            <button :class="{ active: activeTab === 'adjustments' }" @click="switchTab('adjustments')">
                <AppIcon name="edit" :size="14" /> Time Adjustments
            </button>
            <button :class="{ active: activeTab === 'overtime' }" @click="switchTab('overtime')">
                <AppIcon name="award" :size="14" /> Overtime Approvals
            </button>
            <button :class="{ active: activeTab === 'grace' }" @click="switchTab('grace')">
                <AppIcon name="shield" :size="14" /> Grace Periods
            </button>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- ==================== TAB 1: ATTENDANCE REGISTER ==================== -->
        <template v-if="activeTab === 'register'">
            <section class="hr-filter-card">
                <div class="hr-filter-grid-adv" style="grid-template-columns: repeat(7, minmax(0, 1fr))">
                    <div class="field"><label>From Date</label><input v-model="attFilters.from_date" type="date" /></div>
                    <div class="field"><label>To Date</label><input v-model="attFilters.to_date" type="date" /></div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="attFilters.department_id" @change="onAttDepartmentChange">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="attFilters.designation_id" @change="onAttDesignationChange">
                            <option value="">{{ selectedAttDept ? `All in ${selectedAttDept.name}` : 'All Designations' }}</option>
                            <option v-for="d in regDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Employee</label>
                        <select v-model="attFilters.employee_id" @change="loadRegister(1)">
                            <option value="">{{ selectedAttDept ? `Employees of ${selectedAttDept.name}` : 'All Employees' }}</option>
                            <option v-for="e in regEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <select v-model="attFilters.status" @change="loadRegister(1)">
                            <option value="ALL">All Statuses</option>
                            <option value="P">Present (P)</option>
                            <option value="L">Late (L)</option>
                            <option value="A">Absent (A)</option>
                            <option value="LE">Leave (LE)</option>
                            <option value="H">Holiday (H)</option>
                            <option value="WO">Weekly Off (WO)</option>
                            <option value="E">Exempted (E)</option>
                            <option value="HD">Half Day (HD)</option>
                        </select>
                    </div>
                    <div class="field" style="display: flex; align-items: flex-end; gap: 6px">
                        <button type="button" class="hrd-btn-primary" style="flex: 1; justify-content: center" @click="loadRegister(1)">Search</button>
                        <button type="button" class="hrd-btn-ghost" title="Pre-generate daily attendance sheet" @click="showGenerateModal = true">Sheet</button>
                    </div>
                </div>
            </section>

            <!-- 8 Clickable Summary Tiles + Stacked Progress Bar (SAG-ERP signature) -->
            <section v-if="register.summary.total > 0">
                <div class="att-tiles-grid">
                    <button
                        v-for="t in summaryTiles"
                        :key="t.code"
                        type="button"
                        class="att-tile"
                        :class="[t.cls, { active: attFilters.status === t.code }]"
                        @click="toggleStatusTile(t.code)"
                    >
                        <span class="att-tile__val">{{ t.val }}</span>
                        <span class="att-tile__lbl">{{ t.label }}</span>
                    </button>
                </div>
                <div class="att-stack-bar" title="Attendance Status Mix">
                    <div
                        v-for="t in summaryTiles"
                        :key="'bar-' + t.code"
                        class="att-stack-seg"
                        :title="`${t.label}: ${t.val}`"
                        :style="{ width: ((t.val / register.summary.total) * 100) + '%', background: t.color }"
                    ></div>
                </div>
            </section>

            <section class="hrd-card list-panel">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Attendance Records</h2>
                        <p class="hrd-card__sub">{{ register.total }} record(s) from {{ register.from_date }} to {{ register.to_date }}</p>
                    </div>
                    <button v-if="attFilters.status !== 'ALL'" type="button" class="hrd-btn-ghost" @click="attFilters.status = 'ALL'; loadRegister(1)">
                        Clear Status Filter
                    </button>
                </div>
                <div v-if="loading" class="table-loading">Loading attendance records...</div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Date</th>
                                <th>Schedule / Roster</th>
                                <th>Check In / Out</th>
                                <th>Worked / Late / OT</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!loading && !register.data.length">
                                <td colspan="7" class="empty-state">
                                    <strong>No attendance records in this date range</strong>
                                    <span>Click "Sheet" to generate daily rows, "Import CSV Punches", or "Mark Attendance".</span>
                                </td>
                            </tr>
                            <tr v-for="row in register.data" :key="row.id">
                                <td>
                                    <div class="hr-emp-cell">
                                        <div class="hr-avatar">
                                            <img v-if="row.employee?.photo_url" :src="row.employee.photo_url" :alt="row.employee?.name" />
                                            <template v-else>{{ initials(row.employee?.name) }}</template>
                                        </div>
                                        <div>
                                            <strong>{{ row.employee?.name }}</strong>
                                            <small>{{ row.employee?.employee_code }} · {{ row.employee?.department?.name || '—' }}</small>
                                        </div>
                                    </div>
                                </td>
                                <td><strong>{{ String(row.attendance_date).slice(0, 10) }}</strong></td>
                                <td>
                                    <strong>{{ row.scheduled_in ? `${row.scheduled_in} – ${row.scheduled_out}` : 'Off / Holiday' }}</strong>
                                    <small>{{ row.roster?.name || row.shift?.name || 'Default' }}</small>
                                </td>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 6px">
                                        <span class="att-time-pill" :class="row.check_in ? 'in' : 'empty'">IN {{ fmtTime(row.check_in) }}</span>
                                        <span class="att-time-pill" :class="row.check_out ? 'out' : 'empty'">OUT {{ fmtTime(row.check_out) }}</span>
                                    </div>
                                    <small v-if="row.check_in_source">{{ row.check_in_source }} {{ row.grace_used_minutes ? `· ${row.grace_used_minutes}m GP used` : '' }}</small>
                                </td>
                                <td>
                                    <strong>{{ fmtMins(row.worked_minutes) }}</strong>
                                    <small>
                                        <span v-if="row.late_minutes" style="color: #d97706">Late {{ row.late_minutes }}m </span>
                                        <span v-if="row.overtime_minutes" style="color: #5b52e5">OT {{ fmtMins(row.overtime_minutes) }} ({{ row.overtime_status }})</span>
                                        <span v-if="!row.late_minutes && !row.overtime_minutes">{{ row.remarks || 'On time' }}</span>
                                    </small>
                                </td>
                                <td>
                                    <span class="status" :class="statusMeta[row.status]?.badge || 'neutral'">
                                        {{ statusMeta[row.status]?.label || row.status }}
                                    </span>
                                </td>
                                <td class="number">
                                    <button type="button" class="hrd-btn-ghost" style="padding: 4px 9px; font-size: 12px" @click="openQuickEdit(row)">
                                        <AppIcon name="edit" :size="12" /> Edit
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="pagination">
                    <span>Showing {{ register.data.length }} of {{ register.total }}</span>
                    <div>
                        <button class="secondary" :disabled="register.current_page <= 1" @click="loadRegister(register.current_page - 1)">Prev</button>
                        <span>Page {{ register.current_page }} of {{ register.last_page }}</span>
                        <button class="secondary" :disabled="register.current_page >= register.last_page" @click="loadRegister(register.current_page + 1)">Next</button>
                    </div>
                </div>
            </section>
        </template>

        <!-- ==================== TAB 2: TIME ADJUSTMENTS ==================== -->
        <section v-if="activeTab === 'adjustments'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Employee Time Adjustments (Manager → HR Workflow)</h2>
                    <p class="hrd-card__sub">Approving at HR stage automatically updates the attendance ledger and recalculates late/OT minutes</p>
                </div>
                <div style="display: flex; gap: 8px">
                    <input v-model="adjFilter.search" placeholder="Search employee..." style="width: 210px" @keyup.enter="() => loadAdjustments(1)" />
                    <button type="button" class="hrd-btn-primary" @click="showAdjModal = true">
                        <AppIcon name="plus" :size="14" /> Apply Time Adjustment
                    </button>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Date</th>
                                <th>Requested Timing</th>
                                <th>Reason</th>
                                <th>Manager Status</th>
                                <th>HR Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!adjustments.data.length">
                                <td colspan="7" class="empty-state">No time adjustment requests found.</td>
                            </tr>
                            <tr v-for="adj in adjustments.data" :key="adj.id">
                                <td><strong>{{ adj.employee?.name }}</strong><small>{{ adj.employee?.employee_code }} · {{ adj.employee?.department?.name }}</small></td>
                                <td><strong>{{ String(adj.attendance_date).slice(0, 10) }}</strong></td>
                                <td>
                                    <span class="status info">{{ adj.adjustment_type }}</span>
                                    <small>IN: {{ adj.requested_check_in || '—' }} / OUT: {{ adj.requested_check_out || '—' }}</small>
                                </td>
                                <td style="white-space: normal; max-width: 240px">{{ adj.reason }}</td>
                                <td><span class="status" :class="adj.manager_status === 'APPROVED' ? 'success' : adj.manager_status === 'REJECTED' ? 'danger' : 'warning'">{{ adj.manager_status }}</span></td>
                                <td><span class="status" :class="adj.hr_status === 'APPROVED' ? 'success' : adj.hr_status === 'REJECTED' ? 'danger' : 'warning'">{{ adj.hr_status }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="adj.manager_status === 'PENDING'" type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="decideAdjustment(adj, 'MANAGER', 'APPROVED')">Mgr Approve</button>
                                        <button v-if="adj.hr_status === 'PENDING' && adj.manager_status !== 'REJECTED'" type="button" class="hrd-btn-primary" style="padding: 5px 9px; font-size: 12px" :disabled="busy" @click="decideAdjustment(adj, 'HR', 'APPROVED')">HR Approve</button>
                                        <button v-if="adj.hr_status === 'PENDING'" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="decideAdjustment(adj, 'HR', 'REJECTED')">Reject</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="adjustments.current_page || 1"
                    :last-page="adjustments.last_page || 1"
                    :total="adjustments.total || adjustments.data.length"
                    :per-page="adjustments.per_page || 25"
                    :show-per-page="false"
                    :loading="loading"
                    @page-change="(p) => loadAdjustments(p)"
                />
            </div>
        </section>

        <!-- ==================== TAB 3: OVERTIME APPROVALS ==================== -->
        <template v-if="activeTab === 'overtime'">
            <section class="hr-filter-card">
                <div class="hr-filter-grid-5">
                    <div class="field"><label>Year</label><input v-model.number="otFilter.year" type="number" min="2020" max="2100" /></div>
                    <div class="field"><label>Month</label><input v-model.number="otFilter.month" type="number" min="1" max="12" /></div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="otFilter.department_id">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Approval Status</label>
                        <select v-model="otFilter.overtime_status">
                            <option value="">All</option>
                            <option value="PENDING">Pending</option>
                            <option value="APPROVED">Approved</option>
                            <option value="REJECTED">Rejected</option>
                        </select>
                    </div>
                    <div class="field" style="display: flex; align-items: flex-end">
                        <button type="button" class="hrd-btn-primary" style="width: 100%; justify-content: center" @click="loadOvertime">Load Overtime</button>
                    </div>
                </div>
            </section>

            <div class="ep-salary-tiles">
                <div class="ep-sal-tile"><span>OT Entries</span><strong>{{ overtimeData.summary.records_count }}</strong></div>
                <div class="ep-sal-tile"><span>Pending Approval</span><strong>{{ overtimeData.summary.pending_count }}</strong></div>
                <div class="ep-sal-tile indigo"><span>Total Logged OT</span><strong>{{ fmtMins(overtimeData.summary.total_logged_minutes) }}</strong></div>
                <div class="ep-sal-tile green"><span>Approved OT (Payroll Ready)</span><strong>{{ fmtMins(overtimeData.summary.total_approved_minutes) }}</strong></div>
            </div>

            <section class="hrd-card">
                <div class="hrd-card__body hrd-card__body--flush">
                    <table>
                        <thead><tr><th>Employee</th><th>Date</th><th>Shift vs Actual</th><th>Logged OT</th><th>Approved OT</th><th>Status</th><th class="number">Decision</th></tr></thead>
                        <tbody>
                            <tr v-if="!overtimeData.records.length"><td colspan="7" class="empty-state">No overtime records for this month.</td></tr>
                            <tr v-for="r in overtimePager.pagedItems.value" :key="r.id">
                                <td><strong>{{ r.employee?.name }}</strong><small>{{ r.employee?.employee_code }} · {{ r.employee?.department?.name }}</small></td>
                                <td>{{ String(r.attendance_date).slice(0, 10) }}</td>
                                <td>{{ r.scheduled_in }}–{{ r.scheduled_out }} <small>Actual: {{ fmtTime(r.check_in) }}–{{ fmtTime(r.check_out) }}</small></td>
                                <td><strong>{{ fmtMins(r.overtime_minutes) }}</strong></td>
                                <td><strong>{{ fmtMins(r.overtime_approved_minutes) }}</strong></td>
                                <td><span class="status" :class="r.overtime_status === 'APPROVED' ? 'success' : r.overtime_status === 'REJECTED' ? 'danger' : 'warning'">{{ r.overtime_status }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="r.overtime_status !== 'APPROVED'" type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" :disabled="busy" @click="decideOvertime(r, 'APPROVED')">Approve</button>
                                        <button v-if="r.overtime_status !== 'REJECTED'" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="decideOvertime(r, 'REJECTED')">Reject</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <DataPagination :page="overtimePager.page.value" :last-page="overtimePager.lastPage.value" :total="overtimePager.total.value" :per-page="overtimePager.perPage.value" :loading="loading" @page-change="overtimePager.setPage" @per-page-change="overtimePager.setPerPage" />
                </div>
            </section>
        </template>

        <!-- ==================== TAB 4: GRACE PERIODS ==================== -->
        <template v-if="activeTab === 'grace'">
            <section class="hr-filter-card">
                <div class="hr-filter-head">
                    <div class="hr-filter-head__title"><AppIcon name="shield" :size="15" /> Monthly Grace Period Bank ({{ gpFilter.year }}-{{ String(gpFilter.month).padStart(2, '0') }})</div>
                    <button type="button" class="hrd-btn-primary" @click="showBulkGpModal = true">
                        <AppIcon name="edit" :size="13" /> Update Overall GP
                    </button>
                </div>
                <div class="hr-filter-grid-adv">
                    <div class="field"><label>Year</label><input v-model.number="gpFilter.year" type="number" /></div>
                    <div class="field"><label>Month</label><input v-model.number="gpFilter.month" type="number" min="1" max="12" /></div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="gpFilter.department_id" @change="onGpDepartmentChange">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Designation</label>
                        <select v-model="gpFilter.designation_id" @change="loadGracePeriods">
                            <option value="">All Designations</option>
                            <option v-for="d in gpDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Location</label>
                        <select v-model="gpFilter.location_id" @change="loadGracePeriods">
                            <option value="">All Locations</option>
                            <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                        </select>
                    </div>
                    <div class="field" style="display: flex; align-items: flex-end">
                        <button type="button" class="hrd-btn-primary" style="width: 100%; justify-content: center" @click="loadGracePeriods">Filter</button>
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__body hrd-card__body--flush">
                    <table>
                        <thead><tr><th>Employee</th><th>Department</th><th>Location</th><th class="number">Total GP (mins)</th><th class="number">Used GP</th><th class="number">Remaining GP</th><th class="number">Action</th></tr></thead>
                        <tbody>
                            <tr v-for="row in gracePager.pagedItems.value" :key="row.id">
                                <td><strong>{{ row.name }}</strong><small>{{ row.employee_code }} · {{ row.designation }}</small></td>
                                <td>{{ row.department }}</td>
                                <td>{{ row.location }}</td>
                                <td class="number">
                                    <input v-if="editingGp === row.id" v-model.number="gpEditMins" type="number" min="0" style="width: 85px; text-align: right" />
                                    <strong v-else>{{ row.total_minutes }}m</strong>
                                </td>
                                <td class="number" style="color: #d97706">{{ row.used_minutes }}m</td>
                                <td class="number"><strong :style="{ color: row.remaining_minutes === 0 ? '#dc2626' : '#16a34a' }">{{ row.remaining_minutes }}m</strong></td>
                                <td class="number">
                                    <template v-if="editingGp === row.id">
                                        <button type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" @click="saveSingleGp(row)">Save</button>
                                        <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px; margin-left: 4px" @click="editingGp = null">Cancel</button>
                                    </template>
                                    <button v-else type="button" class="hrd-btn-ghost" style="padding: 4px 9px; font-size: 12px" @click="editingGp = row.id; gpEditMins = row.total_minutes">Edit GP</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <DataPagination :page="gracePager.page.value" :last-page="gracePager.lastPage.value" :total="gracePager.total.value" :per-page="gracePager.perPage.value" :loading="loading" @page-change="gracePager.setPage" @per-page-change="gracePager.setPerPage" />
                </div>
            </section>
        </template>

        <!-- ==================== MODALS ==================== -->
        <!-- Mark / Edit Attendance Modal -->
        <div v-if="showMarkModal" class="modal-backdrop" @click.self="showMarkModal = false">
            <div class="detail-modal" style="max-width: 520px">
                <div class="modal-toolbar"><div><span class="eyebrow">Manual Attendance</span><strong>Mark / Edit Daily Record</strong></div><button class="secondary icon-only" @click="showMarkModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitMark">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Department (filter)</label>
                            <select v-model="markDeptId" @change="onMarkDeptChange">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="markForm.employee_id" required>
                                <option value="">Select employee</option>
                                <option v-for="e in markEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Date *</label><input v-model="markForm.attendance_date" type="date" required /></div>
                        <div class="field">
                            <label>Override Status (optional)</label>
                            <select v-model="markForm.status">
                                <option value="">Auto-calculate from times</option>
                                <option value="P">Present (P)</option>
                                <option value="L">Late (L)</option>
                                <option value="A">Absent (A)</option>
                                <option value="LE">Leave (LE)</option>
                                <option value="H">Holiday (H)</option>
                                <option value="WO">Weekly Off (WO)</option>
                                <option value="E">Exempted (E)</option>
                                <option value="HD">Half Day (HD)</option>
                            </select>
                        </div>
                        <div class="field"><label>Check In</label><input v-model="markForm.check_in" type="time" /></div>
                        <div class="field"><label>Check Out</label><input v-model="markForm.check_out" type="time" /></div>
                        <div class="field" style="grid-column: span 2"><label>Remarks</label><input v-model="markForm.remarks" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showMarkModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Save Attendance</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Generate Daily Sheet Modal -->
        <div v-if="showGenerateModal" class="modal-backdrop" @click.self="showGenerateModal = false">
            <div class="detail-modal" style="max-width: 460px">
                <div class="modal-toolbar"><div><span class="eyebrow">Daily Roster Engine</span><strong>Generate Daily Attendance Sheet</strong></div><button class="secondary icon-only" @click="showGenerateModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitGenerate">
                    <p style="font-size: 13px; color: #6c7589; margin: 0 0 12px">Pre-populates attendance rows for active staff (auto-marking holidays, weekly offs, and exempted staff without touching existing punches).</p>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>From Date *</label><input v-model="genForm.from_date" type="date" required /></div>
                        <div class="field"><label>To Date *</label><input v-model="genForm.to_date" type="date" required /></div>
                        <div class="field" style="grid-column: span 2">
                            <label>Department (optional)</label>
                            <select v-model="genForm.department_id">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showGenerateModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Generate Sheet</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- CSV Punch Import Modal -->
        <div v-if="showCsvModal" class="modal-backdrop" @click.self="showCsvModal = false">
            <div class="detail-modal" style="max-width: 560px">
                <div class="modal-toolbar"><div><span class="eyebrow">Biometric Fallback</span><strong>Import Attendance Punches (CSV)</strong></div><button class="secondary icon-only" @click="showCsvModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitCsvImport">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px">
                        <span style="font-size: 12.5px; color: #6c7589">Columns: <code>biometric_code, punch_time [, direction]</code></span>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px; font-size: 12px" @click="downloadSampleCsv"><AppIcon name="download" :size="12" /> Sample CSV</button>
                    </div>
                    <div class="field" style="margin-bottom: 12px"><label>Upload CSV File</label><input type="file" accept=".csv,.txt" @change="(e) => (csvFile = e.target.files?.[0] || null)" /></div>
                    <div class="field" style="margin-bottom: 12px"><label>Or Paste CSV Rows Directly</label><textarea v-model="csvText" rows="5" placeholder="1001,2026-12-15 08:55:00,IN&#10;1001,2026-12-15 18:05:00,OUT"></textarea></div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showCsvModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary"><AppIcon name="upload" :size="14" /> Import &amp; Recalculate</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ZKTeco BioTime Sync Modal -->
        <div v-if="showBioModal" class="modal-backdrop" @click.self="showBioModal = false">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar"><div><span class="eyebrow">ZKTeco BioTime HTTP API</span><strong>Fetch Live Biometric Punches</strong></div><button class="secondary icon-only" @click="showBioModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitBioSync">
                    <div v-if="!lookups.biometric_devices?.length" class="inline-warning">
                        No biometric servers registered yet. Add a ZKTeco BioTime server under <strong>HR Configuration → BioTime Devices</strong> first.
                    </div>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Biometric Server *</label>
                        <select v-model="bioForm.device_id" required>
                            <option value="">Select server</option>
                            <option v-for="b in lookups.biometric_devices" :key="b.id" :value="b.id">{{ b.name }} ({{ b.base_url }})</option>
                        </select>
                    </div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>From Date *</label><input v-model="bioForm.from_date" type="date" required /></div>
                        <div class="field"><label>To Date *</label><input v-model="bioForm.to_date" type="date" required /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showBioModal = false">Cancel</button>
                        <button type="submit" :disabled="busy || !bioForm.device_id" class="hrd-btn-primary">Fetch &amp; Sync</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Apply Time Adjustment Modal -->
        <div v-if="showAdjModal" class="modal-backdrop" @click.self="showAdjModal = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar"><div><span class="eyebrow">Attendance Correction</span><strong>Apply Time Adjustment</strong></div><button class="secondary icon-only" @click="showAdjModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitTimeAdjustment">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Department (filter)</label>
                            <select v-model="adjDeptId" @change="onAdjDeptChange">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="adjForm.employee_id" required>
                                <option value="">Select employee</option>
                                <option v-for="e in adjEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Date *</label><input v-model="adjForm.attendance_date" type="date" required /></div>
                        <div class="field">
                            <label>Adjustment In *</label>
                            <select v-model="adjForm.adjustment_type">
                                <option value="BOTH">Both Check-In &amp; Check-Out</option>
                                <option value="CHECK_IN">Check-In Only</option>
                                <option value="CHECK_OUT">Check-Out Only</option>
                            </select>
                        </div>
                        <div v-if="adjForm.adjustment_type !== 'CHECK_OUT'" class="field"><label>Requested Check-In</label><input v-model="adjForm.requested_check_in" type="time" /></div>
                        <div v-if="adjForm.adjustment_type !== 'CHECK_IN'" class="field"><label>Requested Check-Out</label><input v-model="adjForm.requested_check_out" type="time" /></div>
                        <div class="field" style="grid-column: span 2"><label>Reason *</label><textarea v-model="adjForm.reason" rows="3" required placeholder="Missed biometric punch / external client meeting..."></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showAdjModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Submit Request</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Bulk Update Overall Grace Period Modal -->
        <div v-if="showBulkGpModal" class="modal-backdrop" @click.self="showBulkGpModal = false">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar"><div><span class="eyebrow">Grace Policy</span><strong>Update Overall Grace Period</strong></div><button class="secondary icon-only" @click="showBulkGpModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitBulkGp">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Year *</label><input v-model.number="bulkGpForm.year" type="number" required /></div>
                        <div class="field"><label>Month *</label><input v-model.number="bulkGpForm.month" type="number" min="1" max="12" required /></div>
                        <div class="field" style="grid-column: span 2"><label>Monthly Grace Allowance (Minutes) *</label><input v-model.number="bulkGpForm.total_minutes" type="number" min="0" max="1440" required /></div>
                        <div class="field">
                            <label>Department (optional)</label>
                            <select v-model="bulkGpForm.department_id" @change="onBulkGpDepartmentChange">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Designation (optional)</label>
                            <select v-model="bulkGpForm.designation_id">
                                <option value="">All Designations</option>
                                <option v-for="d in bulkGpDesignations" :key="d.id" :value="d.id">{{ d.title }}</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: span 2">
                            <label>Location (optional)</label>
                            <select v-model="bulkGpForm.location_id">
                                <option value="">All Locations</option>
                                <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showBulkGpModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Apply Overall GP</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
