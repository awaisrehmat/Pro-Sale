<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';

const route = useRoute();
const router = useRouter();
const validTabs = ['departments', 'designations', 'locations', 'shifts', 'leaves', 'holidays', 'warnings', 'tax', 'biometric', 'policies'];
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');
const activeTab = ref(validTabs.includes(String(route.query.tab || '')) ? String(route.query.tab) : 'departments');

watch(
    () => route.query.tab,
    (tab) => {
        activeTab.value = validTabs.includes(String(tab || '')) ? String(tab) : 'departments';
    }
);

function setTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/hr/settings', query: tab === 'departments' ? {} : { tab } });
}

const data = reactive({
    departments: [],
    designations: [],
    locations: [],
    shifts: [],
    holidays: [],
    leave_types: [],
    warning_reasons: [],
    tax_slabs: [],
    biometric_devices: [],
    employees_min: [],
    hr_configuration: null,
});

const policyForm = reactive({
    gratuity_start_days: 365,
    max_loan_salary_multiplier: 3,
    max_loan_installments: 12,
    minutes_per_deduction: 180,
    late_days_per_deduction: 3,
    default_annual_leaves: 14,
    default_sick_leaves: 8,
    default_casual_leaves: 10,
    default_deduction_method: 'ALL',
});

const deptForm = reactive({ id: null, code: '', name: '', hod_employee_id: '', cost_center: '' });
const desigForm = reactive({ id: null, title: '', grade: '', department_id: '' });
const locForm = reactive({ id: null, code: '', name: '', city: '', address: '' });
const shiftForm = reactive({
    id: null,
    code: '',
    name: '',
    start_time: '09:00',
    end_time: '18:00',
    working_minutes: 540,
    grace_in_minutes: 15,
    grace_out_minutes: 10,
    lates_per_deduction_day: 3,
    ot_weekday_multiplier: 1.5,
    ot_holiday_multiplier: 2.0,
    weekly_off_days: [0],
    is_night_shift: false,
});
const holidayForm = reactive({ holiday_date: '', name: '', type: 'PUBLIC', is_paid: true });
const leaveForm = reactive({
    id: null,
    code: '',
    name: '',
    annual_quota: 10,
    is_paid: true,
    gender_restriction: '',
    allow_carry_forward: false,
    max_carry_forward: 0,
    encashable: false,
    requires_document: false,
});
const warningForm = reactive({ name: '', severity: 'MODERATE' });
const taxForm = reactive({ fiscal_year_label: '2026-2027', annual_from: 0, annual_to: '', fixed_tax: 0, rate_percent: 0 });
const bioForm = reactive({ id: null, name: '', protocol: 'ZKTECO_BIOTIME', base_url: 'http://192.168.1.201:8080', username: '', password: '', location_id: '' });

const weekDays = [
    [0, 'Sun'],
    [1, 'Mon'],
    [2, 'Tue'],
    [3, 'Wed'],
    [4, 'Thu'],
    [5, 'Fri'],
    [6, 'Sat'],
];

const fmtMoney = (minor) =>
    minor === null || minor === undefined
        ? 'Above'
        : 'PKR ' + Number(minor / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/hr/settings/overview');
        Object.assign(data, res.data.data);
        if (res.data.data?.hr_configuration) {
            Object.assign(policyForm, res.data.data.hr_configuration);
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load HR setup.';
    } finally {
        loading.value = false;
    }
}

async function runAction(fn, okMsg) {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        await fn();
        success.value = okMsg;
        await load();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Action failed.';
    } finally {
        busy.value = false;
    }
}

function toggleOffDay(dayNum) {
    const idx = shiftForm.weekly_off_days.indexOf(dayNum);
    if (idx >= 0) shiftForm.weekly_off_days.splice(idx, 1);
    else shiftForm.weekly_off_days.push(dayNum);
}

// Department CRUD
function editDept(d) {
    Object.assign(deptForm, { id: d.id, code: d.code, name: d.name, hod_employee_id: d.hod_employee_id || '', cost_center: d.cost_center || '' });
}
function resetDept() {
    Object.assign(deptForm, { id: null, code: '', name: '', hod_employee_id: '', cost_center: '' });
}
const saveDept = () =>
    runAction(async () => {
        const payload = { ...deptForm, hod_employee_id: deptForm.hod_employee_id || null };
        if (deptForm.id) await api.put(`/hr/settings/departments/${deptForm.id}`, payload);
        else await api.post('/hr/settings/departments', payload);
        resetDept();
    }, deptForm.id ? 'Department updated.' : 'Department created.');

// Designation CRUD
function editDesig(d) {
    Object.assign(desigForm, { id: d.id, title: d.title, grade: d.grade || '', department_id: d.department_id || '' });
}
function resetDesig() {
    Object.assign(desigForm, { id: null, title: '', grade: '', department_id: '' });
}
const saveDesig = () =>
    runAction(async () => {
        const payload = { ...desigForm, department_id: desigForm.department_id || null };
        if (desigForm.id) await api.put(`/hr/settings/designations/${desigForm.id}`, payload);
        else await api.post('/hr/settings/designations', payload);
        resetDesig();
    }, desigForm.id ? 'Designation updated.' : 'Designation created.');

// Location CRUD
function editLoc(l) {
    Object.assign(locForm, { id: l.id, code: l.code, name: l.name, city: l.city || '', address: l.address || '' });
}
function resetLoc() {
    Object.assign(locForm, { id: null, code: '', name: '', city: '', address: '' });
}
const saveLoc = () =>
    runAction(async () => {
        if (locForm.id) await api.put(`/hr/settings/locations/${locForm.id}`, locForm);
        else await api.post('/hr/settings/locations', locForm);
        resetLoc();
    }, locForm.id ? 'Location updated.' : 'Location created.');

// Shift CRUD
function editShift(s) {
    Object.assign(shiftForm, {
        id: s.id,
        code: s.code,
        name: s.name,
        start_time: s.start_time,
        end_time: s.end_time,
        working_minutes: s.working_minutes,
        grace_in_minutes: s.grace_in_minutes,
        grace_out_minutes: s.grace_out_minutes,
        lates_per_deduction_day: s.lates_per_deduction_day,
        ot_weekday_multiplier: Number(s.ot_weekday_multiplier),
        ot_holiday_multiplier: Number(s.ot_holiday_multiplier),
        weekly_off_days: Array.isArray(s.weekly_off_days) ? [...s.weekly_off_days] : [0],
        is_night_shift: Boolean(s.is_night_shift),
    });
}
function resetShift() {
    Object.assign(shiftForm, {
        id: null,
        code: '',
        name: '',
        start_time: '09:00',
        end_time: '18:00',
        working_minutes: 540,
        grace_in_minutes: 15,
        grace_out_minutes: 10,
        lates_per_deduction_day: 3,
        ot_weekday_multiplier: 1.5,
        ot_holiday_multiplier: 2.0,
        weekly_off_days: [0],
        is_night_shift: false,
    });
}
const saveShift = () =>
    runAction(async () => {
        if (shiftForm.id) await api.put(`/hr/settings/shifts/${shiftForm.id}`, shiftForm);
        else await api.post('/hr/settings/shifts', shiftForm);
        resetShift();
    }, shiftForm.id ? 'Shift policy updated.' : 'Shift created.');

// Holiday
const saveHoliday = () =>
    runAction(async () => {
        await api.post('/hr/settings/holidays', holidayForm);
        Object.assign(holidayForm, { holiday_date: '', name: '', type: 'PUBLIC', is_paid: true });
    }, 'Holiday added.');

// Leave Type
function editLeave(lt) {
    Object.assign(leaveForm, {
        id: lt.id,
        code: lt.code,
        name: lt.name,
        annual_quota: Number(lt.annual_quota),
        is_paid: Boolean(lt.is_paid),
        gender_restriction: lt.gender_restriction || '',
        allow_carry_forward: Boolean(lt.allow_carry_forward),
        max_carry_forward: Number(lt.max_carry_forward || 0),
        encashable: Boolean(lt.encashable),
        requires_document: Boolean(lt.requires_document),
    });
}
function resetLeave() {
    Object.assign(leaveForm, {
        id: null,
        code: '',
        name: '',
        annual_quota: 10,
        is_paid: true,
        gender_restriction: '',
        allow_carry_forward: false,
        max_carry_forward: 0,
        encashable: false,
        requires_document: false,
    });
}
const saveLeave = () =>
    runAction(async () => {
        const payload = { ...leaveForm, gender_restriction: leaveForm.gender_restriction || null };
        if (leaveForm.id) await api.put(`/hr/settings/leave-types/${leaveForm.id}`, payload);
        else await api.post('/hr/settings/leave-types', payload);
        resetLeave();
    }, leaveForm.id ? 'Leave policy updated.' : 'Leave type created.');

// Warning Reason
const saveWarningReason = () =>
    runAction(async () => {
        await api.post('/hr/settings/warning-reasons', warningForm);
        Object.assign(warningForm, { name: '', severity: 'MODERATE' });
    }, 'Warning reason saved.');

// Tax Slab
const saveTaxSlab = () =>
    runAction(async () => {
        await api.post('/hr/settings/tax-slabs', {
            ...taxForm,
            annual_to: taxForm.annual_to === '' ? null : Number(taxForm.annual_to),
        });
        Object.assign(taxForm, { fiscal_year_label: '2026-2027', annual_from: 0, annual_to: '', fixed_tax: 0, rate_percent: 0 });
    }, 'Income tax slab added.');

// Biometric Device
function editBio(b) {
    Object.assign(bioForm, { id: b.id, name: b.name, protocol: b.protocol, base_url: b.base_url, username: b.username || '', password: '', location_id: b.location_id || '' });
}
function resetBio() {
    Object.assign(bioForm, { id: null, name: '', protocol: 'ZKTECO_BIOTIME', base_url: 'http://192.168.1.201:8080', username: '', password: '', location_id: '' });
}
const saveBio = () =>
    runAction(async () => {
        const payload = { ...bioForm, location_id: bioForm.location_id || null };
        if (bioForm.id) await api.put(`/hr/settings/biometric-devices/${bioForm.id}`, payload);
        else await api.post('/hr/settings/biometric-devices', payload);
        resetBio();
    }, bioForm.id ? 'Biometric device updated.' : 'Biometric device registered.');

const savePolicies = () =>
    runAction(
        () => api.put('/hr/settings/configuration', policyForm),
        'Organization HR policies & deduction rules saved.'
    );

const removeItem = (url, label) => {
    if (!confirm(`Delete this ${label}?`)) return;
    runAction(() => api.delete(url), `${label} removed.`);
};

const deptHodPrimary = computed(() =>
    deptForm.id ? data.employees_min.filter((e) => String(e.department_id) === String(deptForm.id)) : []
);
const deptHodOther = computed(() =>
    deptForm.id ? data.employees_min.filter((e) => String(e.department_id) !== String(deptForm.id)) : data.employees_min
);

onMounted(load);
</script>

<template>
    <div>
        <div class="page-head">
            <div>
                <span class="eyebrow">Human Resources</span>
                <h1>HR Configuration Center</h1>
                <p class="page-subtitle">Manage departments, HODs, designations, work shifts, leave policies, progressive income tax slabs, and biometric terminals.</p>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <div class="report-tabs">
            <button :class="{ active: activeTab === 'departments' }" @click="setTab('departments')">Departments ({{ data.departments.length }})</button>
            <button :class="{ active: activeTab === 'designations' }" @click="setTab('designations')">Designations ({{ data.designations.length }})</button>
            <button :class="{ active: activeTab === 'locations' }" @click="setTab('locations')">Locations ({{ data.locations.length }})</button>
            <button :class="{ active: activeTab === 'shifts' }" @click="setTab('shifts')">Shifts &amp; Grace ({{ data.shifts.length }})</button>
            <button :class="{ active: activeTab === 'leaves' }" @click="setTab('leaves')">Leave Types ({{ data.leave_types.length }})</button>
            <button :class="{ active: activeTab === 'holidays' }" @click="setTab('holidays')">Holidays ({{ data.holidays.length }})</button>
            <button :class="{ active: activeTab === 'warnings' }" @click="setTab('warnings')">Warning Reasons ({{ data.warning_reasons.length }})</button>
            <button :class="{ active: activeTab === 'tax' }" @click="setTab('tax')">Tax Slabs ({{ data.tax_slabs.length }})</button>
            <button :class="{ active: activeTab === 'biometric' }" @click="setTab('biometric')">BioTime Devices ({{ data.biometric_devices.length }})</button>
            <button :class="{ active: activeTab === 'policies' }" @click="setTab('policies')">HR Policies &amp; Rules</button>
        </div>

        <div v-if="loading" class="dashboard-loading panel">
            <span class="spinner dark"></span>
            <span>Loading HR configuration...</span>
        </div>

        <template v-else>
            <!-- Organization HR Policies & Rules -->
            <section v-if="activeTab === 'policies'" class="panel">
                <div class="panel-head">
                    <div>
                        <h2>Organization-Wide HR &amp; Payroll Policies</h2>
                        <p>Configure gratuity eligibility, loan ceilings, attendance penalty thresholds, default annual leave entitlements, and default session deduction method.</p>
                    </div>
                    <RouterLink to="/payroll/sessions" class="hrd-btn-ghost">Manage Payroll Sessions →</RouterLink>
                </div>
                <form @submit.prevent="savePolicies">
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Gratuity Start From (Days) *</label>
                            <input v-model.number="policyForm.gratuity_start_days" type="number" min="0" max="3650" required />
                        </div>
                        <div class="field">
                            <label>Max Loan Allowed (× Monthly Salary) *</label>
                            <input v-model.number="policyForm.max_loan_salary_multiplier" type="number" min="0" max="36" step="0.5" required />
                        </div>
                        <div class="field">
                            <label>Maximum Loan Installments (Months) *</label>
                            <input v-model.number="policyForm.max_loan_installments" type="number" min="0" max="120" required />
                        </div>
                        <div class="field">
                            <label>Minutes Per Deduction *</label>
                            <input v-model.number="policyForm.minutes_per_deduction" type="number" min="1" max="1440" required />
                        </div>
                        <div class="field">
                            <label>Late Days Per 1-Day Deduction *</label>
                            <input v-model.number="policyForm.late_days_per_deduction" type="number" min="1" max="31" required />
                        </div>
                        <div class="field">
                            <label>Default Session Deduction Method *</label>
                            <select v-model="policyForm.default_deduction_method">
                                <option value="ALL">All Employees</option>
                                <option value="NO">No Deduction</option>
                                <option value="ONLY">Only Following Employees</option>
                                <option value="EXCEPT">Except Following Employees</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Annual Leaves (After Probation) *</label>
                            <input v-model.number="policyForm.default_annual_leaves" type="number" min="0" max="90" required />
                        </div>
                        <div class="field">
                            <label>Sick Leaves (Per Fiscal Year) *</label>
                            <input v-model.number="policyForm.default_sick_leaves" type="number" min="0" max="90" required />
                        </div>
                        <div class="field">
                            <label>Casual Leaves (Per Fiscal Year) *</label>
                            <input v-model.number="policyForm.default_casual_leaves" type="number" min="0" max="90" required />
                        </div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 18px">
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Saving…' : 'Update HR Policies' }}</button>
                    </div>
                </form>
            </section>

            <!-- Departments -->
            <section v-if="activeTab === 'departments'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveDept">
                    <div class="panel-head">
                        <div>
                            <h2>{{ deptForm.id ? 'Edit Department' : 'New Department' }}</h2>
                            <p>Define cost center and Head of Department (HOD)</p>
                        </div>
                    </div>
                    <div class="field" style="margin-bottom: 10px"><label>Code *</label><input v-model="deptForm.code" required placeholder="HR, FIN, SALES" /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Department Name *</label><input v-model="deptForm.name" required /></div>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Head of Department (HOD)</label>
                        <select v-model="deptForm.hod_employee_id">
                            <option value="">Unassigned</option>
                            <optgroup v-if="deptHodPrimary.length" label="Employees in this Department">
                                <option v-for="e in deptHodPrimary" :key="'p-' + e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </optgroup>
                            <optgroup v-if="deptHodOther.length" :label="deptHodPrimary.length ? 'Other Departments' : 'All Active Staff'">
                                <option v-for="e in deptHodOther" :key="'o-' + e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </optgroup>
                        </select>
                    </div>
                    <div class="field" style="margin-bottom: 14px"><label>Cost Center</label><input v-model="deptForm.cost_center" placeholder="CC-OPS" /></div>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy">{{ deptForm.id ? 'Update' : 'Add Department' }}</button>
                        <button v-if="deptForm.id" type="button" class="secondary" @click="resetDept">Cancel</button>
                    </div>
                </form>

                <div class="panel table-panel">
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Code</th><th>Department</th><th>Head of Department</th><th>Cost Center</th><th class="number">Staff</th><th class="number">Actions</th></tr></thead>
                            <tbody>
                                <tr v-for="d in data.departments" :key="d.id">
                                    <td><strong>{{ d.code }}</strong></td>
                                    <td><strong>{{ d.name }}</strong></td>
                                    <td>{{ d.hod ? `${d.hod.name} (${d.hod.employee_code})` : '—' }}</td>
                                    <td>{{ d.cost_center || '—' }}</td>
                                    <td class="number">{{ d.employees_count || 0 }}</td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button class="secondary icon-only" @click="editDept(d)"><AppIcon name="edit" :size="13" /></button>
                                            <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/departments/${d.id}`, 'department')"><AppIcon name="trash" :size="13" /></button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Designations -->
            <section v-if="activeTab === 'designations'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveDesig">
                    <div class="panel-head"><div><h2>{{ desigForm.id ? 'Edit Designation' : 'New Designation' }}</h2><p>Job titles and pay grades</p></div></div>
                    <div class="field" style="margin-bottom: 10px"><label>Job Title *</label><input v-model="desigForm.title" required placeholder="Senior Software Engineer" /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Grade / Band</label><input v-model="desigForm.grade" placeholder="G-07" /></div>
                    <div class="field" style="margin-bottom: 14px">
                        <label>Default Department</label>
                        <select v-model="desigForm.department_id">
                            <option value="">Any Department</option>
                            <option v-for="d in data.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy">{{ desigForm.id ? 'Update' : 'Add Designation' }}</button>
                        <button v-if="desigForm.id" type="button" class="secondary" @click="resetDesig">Cancel</button>
                    </div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Title</th><th>Grade</th><th>Department</th><th class="number">Staff</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="d in data.designations" :key="d.id">
                                <td><strong>{{ d.title }}</strong></td>
                                <td>{{ d.grade || '—' }}</td>
                                <td>{{ d.department?.name || 'General' }}</td>
                                <td class="number">{{ d.employees_count || 0 }}</td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button class="secondary icon-only" @click="editDesig(d)"><AppIcon name="edit" :size="13" /></button>
                                        <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/designations/${d.id}`, 'designation')"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Locations -->
            <section v-if="activeTab === 'locations'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveLoc">
                    <div class="panel-head"><div><h2>{{ locForm.id ? 'Edit Location' : 'New Branch / Location' }}</h2><p>Offices, warehouses, and plant sites</p></div></div>
                    <div class="field" style="margin-bottom: 10px"><label>Code *</label><input v-model="locForm.code" required placeholder="HQ, KHI, WH" /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Location Name *</label><input v-model="locForm.name" required /></div>
                    <div class="field" style="margin-bottom: 10px"><label>City</label><input v-model="locForm.city" /></div>
                    <div class="field" style="margin-bottom: 14px"><label>Address</label><input v-model="locForm.address" /></div>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy">{{ locForm.id ? 'Update' : 'Add Location' }}</button>
                        <button v-if="locForm.id" type="button" class="secondary" @click="resetLoc">Cancel</button>
                    </div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Code</th><th>Location</th><th>City</th><th class="number">Staff</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="l in data.locations" :key="l.id">
                                <td><strong>{{ l.code }}</strong></td>
                                <td><strong>{{ l.name }}</strong><small>{{ l.address || '' }}</small></td>
                                <td>{{ l.city || '—' }}</td>
                                <td class="number">{{ l.employees_count || 0 }}</td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button class="secondary icon-only" @click="editLoc(l)"><AppIcon name="edit" :size="13" /></button>
                                        <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/locations/${l.id}`, 'location')"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Shifts -->
            <section v-if="activeTab === 'shifts'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveShift">
                    <div class="panel-head"><div><h2>{{ shiftForm.id ? 'Edit Shift Policy' : 'New Work Shift' }}</h2><p>Timing, grace minutes, late deduction rule, and overtime multipliers</p></div></div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Code *</label><input v-model="shiftForm.code" required placeholder="GEN" /></div>
                        <div class="field"><label>Shift Name *</label><input v-model="shiftForm.name" required /></div>
                        <div class="field"><label>Start Time *</label><input v-model="shiftForm.start_time" type="time" required /></div>
                        <div class="field"><label>End Time *</label><input v-model="shiftForm.end_time" type="time" required /></div>
                        <div class="field"><label>Working Mins</label><input v-model.number="shiftForm.working_minutes" type="number" min="60" /></div>
                        <div class="field"><label>Grace In (mins)</label><input v-model.number="shiftForm.grace_in_minutes" type="number" min="0" /></div>
                        <div class="field"><label>Grace Out (mins)</label><input v-model.number="shiftForm.grace_out_minutes" type="number" min="0" /></div>
                        <div class="field"><label>Lates = 1 Day Ded.</label><input v-model.number="shiftForm.lates_per_deduction_day" type="number" min="1" /></div>
                        <div class="field"><label>Weekday OT ×</label><input v-model.number="shiftForm.ot_weekday_multiplier" type="number" step="0.1" min="1" /></div>
                        <div class="field"><label>Holiday OT ×</label><input v-model.number="shiftForm.ot_holiday_multiplier" type="number" step="0.1" min="1" /></div>
                    </div>
                    <div class="field" style="margin-top: 10px">
                        <label>Weekly Off Days</label>
                        <div style="display: flex; flex-wrap: wrap; gap: 6px">
                            <button
                                v-for="[num, lbl] in weekDays"
                                :key="num"
                                type="button"
                                :class="shiftForm.weekly_off_days.includes(num) ? 'btn' : 'btn secondary'"
                                style="padding: 4px 8px; font-size: 12px"
                                @click="toggleOffDay(num)"
                            >
                                {{ lbl }}
                            </button>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy">{{ shiftForm.id ? 'Update Shift' : 'Add Shift' }}</button>
                        <button v-if="shiftForm.id" type="button" class="secondary" @click="resetShift">Cancel</button>
                    </div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Shift</th><th>Timing</th><th>Grace / Late Rule</th><th>OT Rates</th><th class="number">Staff</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="s in data.shifts" :key="s.id">
                                <td><strong>{{ s.name }}</strong><small>{{ s.code }}</small></td>
                                <td>{{ s.start_time }} – {{ s.end_time }}</td>
                                <td>{{ s.grace_in_minutes }}m grace · {{ s.lates_per_deduction_day }} lates = 1d</td>
                                <td>{{ s.ot_weekday_multiplier }}× / {{ s.ot_holiday_multiplier }}×</td>
                                <td class="number">{{ s.employees_count || 0 }}</td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button class="secondary icon-only" @click="editShift(s)"><AppIcon name="edit" :size="13" /></button>
                                        <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/shifts/${s.id}`, 'shift')"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Leave Types -->
            <section v-if="activeTab === 'leaves'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveLeave">
                    <div class="panel-head"><div><h2>{{ leaveForm.id ? 'Edit Leave Policy' : 'New Leave Type' }}</h2><p>Annual quotas, gender restrictions, carry-forward, and encashment</p></div></div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Code *</label><input v-model="leaveForm.code" required placeholder="AL, SL, ML" /></div>
                        <div class="field"><label>Name *</label><input v-model="leaveForm.name" required /></div>
                        <div class="field"><label>Annual Quota (days)</label><input v-model.number="leaveForm.annual_quota" type="number" step="0.5" min="0" /></div>
                        <div class="field">
                            <label>Gender Restriction</label>
                            <select v-model="leaveForm.gender_restriction">
                                <option value="">All Employees</option>
                                <option value="FEMALE">Female Only (e.g. Maternity)</option>
                                <option value="MALE">Male Only (e.g. Paternity)</option>
                            </select>
                        </div>
                        <div class="field"><label>Max Carry Forward</label><input v-model.number="leaveForm.max_carry_forward" type="number" min="0" /></div>
                    </div>
                    <div style="display: grid; gap: 6px; margin-top: 10px; font-size: 12.5px">
                        <label style="display: flex; gap: 6px; align-items: center"><input v-model="leaveForm.is_paid" type="checkbox" style="width: auto" /> Paid Leave</label>
                        <label style="display: flex; gap: 6px; align-items: center"><input v-model="leaveForm.allow_carry_forward" type="checkbox" style="width: auto" /> Allow Carry Forward</label>
                        <label style="display: flex; gap: 6px; align-items: center"><input v-model="leaveForm.encashable" type="checkbox" style="width: auto" /> Encashable on Final Settlement</label>
                        <label style="display: flex; gap: 6px; align-items: center"><input v-model="leaveForm.requires_document" type="checkbox" style="width: auto" /> Requires Medical / Supporting Document</label>
                    </div>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy">{{ leaveForm.id ? 'Update' : 'Add Leave Type' }}</button>
                        <button v-if="leaveForm.id" type="button" class="secondary" @click="resetLeave">Cancel</button>
                    </div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Code</th><th>Leave Type</th><th class="number">Annual Quota</th><th>Rules</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="lt in data.leave_types" :key="lt.id">
                                <td><strong>{{ lt.code }}</strong></td>
                                <td><strong>{{ lt.name }}</strong><small>{{ lt.is_paid ? 'Paid' : 'Unpaid (LWP)' }}</small></td>
                                <td class="number"><strong>{{ lt.annual_quota }}d</strong></td>
                                <td>
                                    <span v-if="lt.gender_restriction" class="status info" style="margin-right: 4px">{{ lt.gender_restriction }}</span>
                                    <span v-if="lt.encashable" class="status success" style="margin-right: 4px">Encashable</span>
                                    <span v-if="lt.allow_carry_forward" class="status neutral" style="margin-right: 4px">CF ≤ {{ lt.max_carry_forward }}d</span>
                                    <span v-if="lt.requires_document" class="status warning">Doc Req</span>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button class="secondary icon-only" @click="editLeave(lt)"><AppIcon name="edit" :size="13" /></button>
                                        <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/leave-types/${lt.id}`, 'leave type')"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Holidays -->
            <section v-if="activeTab === 'holidays'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveHoliday">
                    <div class="panel-head"><div><h2>Add Gazetted / Company Holiday</h2><p>Automatically honored by attendance & overtime engine</p></div></div>
                    <div class="field" style="margin-bottom: 10px"><label>Date *</label><input v-model="holidayForm.holiday_date" type="date" required /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Holiday Name *</label><input v-model="holidayForm.name" required placeholder="Eid-ul-Fitr Day 1" /></div>
                    <div class="field" style="margin-bottom: 12px">
                        <label>Type</label>
                        <select v-model="holidayForm.type">
                            <option value="PUBLIC">Public / Gazetted</option>
                            <option value="COMPANY">Company Holiday</option>
                            <option value="OPTIONAL">Optional</option>
                        </select>
                    </div>
                    <div class="form-actions"><button type="submit" :disabled="busy">Add Holiday</button></div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Date</th><th>Holiday Name</th><th>Type</th><th>Paid</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="h in data.holidays" :key="h.id">
                                <td><strong>{{ String(h.holiday_date).slice(0, 10) }}</strong></td>
                                <td>{{ h.name }}</td>
                                <td><span class="status info">{{ h.type }}</span></td>
                                <td>{{ h.is_paid ? 'Yes' : 'No' }}</td>
                                <td class="number">
                                    <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/holidays/${h.id}`, 'holiday')"><AppIcon name="trash" :size="13" /></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Warning Reasons -->
            <section v-if="activeTab === 'warnings'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveWarningReason">
                    <div class="panel-head"><div><h2>Add Disciplinary Reason</h2><p>Used in warning letters & auto-escalation workflows</p></div></div>
                    <div class="field" style="margin-bottom: 10px"><label>Reason Title *</label><input v-model="warningForm.name" required /></div>
                    <div class="field" style="margin-bottom: 12px">
                        <label>Severity</label>
                        <select v-model="warningForm.severity">
                            <option value="MINOR">Minor</option>
                            <option value="MODERATE">Moderate</option>
                            <option value="MAJOR">Major</option>
                        </select>
                    </div>
                    <div class="form-actions"><button type="submit" :disabled="busy">Add Reason</button></div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Disciplinary Reason</th><th>Severity</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-for="w in data.warning_reasons" :key="w.id">
                                <td><strong>{{ w.name }}</strong></td>
                                <td><span class="status" :class="w.severity === 'MAJOR' ? 'danger' : w.severity === 'MODERATE' ? 'warning' : 'neutral'">{{ w.severity }}</span></td>
                                <td class="number"><button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/warning-reasons/${w.id}`, 'warning reason')"><AppIcon name="trash" :size="13" /></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Tax Slabs -->
            <section v-if="activeTab === 'tax'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveTaxSlab">
                    <div class="panel-head"><div><h2>Add Progressive Tax Slab</h2><p>Annual taxable income brackets for automated monthly salary tax</p></div></div>
                    <div class="field" style="margin-bottom: 10px"><label>Fiscal Year *</label><input v-model="taxForm.fiscal_year_label" required placeholder="2026-2027" /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Annual Income From (PKR) *</label><input v-model.number="taxForm.annual_from" type="number" min="0" required /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Annual Income To (PKR, blank = unlimited)</label><input v-model="taxForm.annual_to" type="number" min="0" /></div>
                    <div class="field" style="margin-bottom: 10px"><label>Fixed Annual Tax (PKR)</label><input v-model.number="taxForm.fixed_tax" type="number" min="0" required /></div>
                    <div class="field" style="margin-bottom: 12px"><label>Marginal Rate %</label><input v-model.number="taxForm.rate_percent" type="number" step="0.5" min="0" max="100" required /></div>
                    <div class="form-actions"><button type="submit" :disabled="busy">Add Tax Slab</button></div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Fiscal Year</th><th class="number">From (Annual)</th><th class="number">To (Annual)</th><th class="number">Fixed Tax</th><th class="number">Rate %</th><th class="number"></th></tr></thead>
                        <tbody>
                            <tr v-for="t in data.tax_slabs" :key="t.id">
                                <td><strong>{{ t.fiscal_year_label }}</strong></td>
                                <td class="number">{{ fmtMoney(t.annual_from_minor) }}</td>
                                <td class="number">{{ fmtMoney(t.annual_to_minor) }}</td>
                                <td class="number">{{ fmtMoney(t.fixed_tax_minor) }}</td>
                                <td class="number"><strong>{{ t.rate_percent }}%</strong></td>
                                <td class="number"><button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/tax-slabs/${t.id}`, 'tax slab')"><AppIcon name="trash" :size="13" /></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Biometric Devices -->
            <section v-if="activeTab === 'biometric'" class="hr-settings-grid">
                <form class="panel" @submit.prevent="saveBio">
                    <div class="panel-head"><div><h2>{{ bioForm.id ? 'Edit BioTime Terminal' : 'Register Biometric Server' }}</h2><p>ZKTeco BioTime HTTP API credentials (stored encrypted)</p></div></div>
                    <div class="field" style="margin-bottom: 10px"><label>Device / Server Name *</label><input v-model="bioForm.name" required placeholder="HQ ZKTeco BioTime" /></div>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Protocol</label>
                        <select v-model="bioForm.protocol">
                            <option value="ZKTECO_BIOTIME">ZKTeco BioTime HTTP API</option>
                            <option value="GENERIC_REST">Generic REST Attendance API</option>
                        </select>
                    </div>
                    <div class="field" style="margin-bottom: 10px"><label>API Base URL *</label><input v-model="bioForm.base_url" type="url" required /></div>
                    <div class="field" style="margin-bottom: 10px"><label>API Username</label><input v-model="bioForm.username" /></div>
                    <div class="field" style="margin-bottom: 10px"><label>API Password {{ bioForm.id ? '(leave blank to keep)' : '' }}</label><input v-model="bioForm.password" type="password" /></div>
                    <div class="field" style="margin-bottom: 12px">
                        <label>Location</label>
                        <select v-model="bioForm.location_id">
                            <option value="">All Locations</option>
                            <option v-for="l in data.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                        </select>
                    </div>
                    <div class="form-actions">
                        <button type="submit" :disabled="busy">{{ bioForm.id ? 'Update Device' : 'Save Device' }}</button>
                        <button v-if="bioForm.id" type="button" class="secondary" @click="resetBio">Cancel</button>
                    </div>
                </form>
                <div class="panel table-panel">
                    <table>
                        <thead><tr><th>Server Name</th><th>Protocol & Endpoint</th><th>Location</th><th>Last Sync</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-if="!data.biometric_devices.length">
                                <td colspan="5" class="empty-state">No biometric servers configured yet. Add a ZKTeco BioTime endpoint or use CSV punch import in Attendance.</td>
                            </tr>
                            <tr v-for="b in data.biometric_devices" :key="b.id">
                                <td><strong>{{ b.name }}</strong><small>{{ b.username || 'No auth user' }}</small></td>
                                <td><span class="status info">{{ b.protocol }}</span><small>{{ b.base_url }}</small></td>
                                <td>{{ b.location?.name || 'All' }}</td>
                                <td>{{ b.last_synced_at ? String(b.last_synced_at).slice(0, 16) : 'Never' }}</td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button class="secondary icon-only" @click="editBio(b)"><AppIcon name="edit" :size="13" /></button>
                                        <button class="secondary icon-only danger-button" @click="removeItem(`/hr/settings/biometric-devices/${b.id}`, 'biometric device')"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>
    </div>
</template>
