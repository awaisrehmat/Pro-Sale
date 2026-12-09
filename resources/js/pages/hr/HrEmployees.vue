<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';

const route = useRoute();
const router = useRouter();

const loading = ref(true);
const saving = ref(false);
const error = ref('');
const success = ref('');
const employees = ref({ data: [], current_page: 1, last_page: 1, total: 0 });

const lookups = ref({
    departments: [],
    designations: [],
    locations: [],
    shifts: [],
    employees_min: [],
});

const filters = reactive({
    search: '',
    department_id: '',
    location_id: '',
    status: '',
    employment_type: '',
    page: 1,
});

const showModal = ref(false);
const editingId = ref(null);

const defaultForm = () => ({
    employee_code: '',
    name: '',
    father_or_spouse_name: '',
    cnic: '',
    cnic_expiry_date: '',
    date_of_birth: '',
    gender: 'MALE',
    marital_status: 'SINGLE',
    blood_group: '',
    email: '',
    personal_email: '',
    phone: '',
    emergency_contact_name: '',
    emergency_contact_phone: '',
    address: '',
    department_id: '',
    designation_id: '',
    location_id: '',
    shift_id: '',
    reporting_manager_id: '',
    biometric_code: '',
    employment_type: 'PERMANENT',
    joining_date: localDateString(),
    probation_end_date: '',
    contract_end_date: '',
    status: 'ACTIVE',
    base_salary: 0,
    stipend: 0,
    payment_mode: 'BANK',
    bank_name: '',
    bank_account_title: '',
    bank_account_number: '',
    iban: '',
    tax_exempt: false,
    eobi_enabled: true,
    pf_enabled: false,
    pf_employee_percent: 0,
    pf_employer_percent: 0,
    create_portal_account: false,
    portal_password: '',
});

const form = reactive(defaultForm());

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 0 });

const initials = (name) =>
    (name || 'EM')
        .split(/\s+/)
        .map((p) => p[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

const statusBadge = (status) => {
    if (status === 'ACTIVE') return 'success';
    if (status === 'PROBATION') return 'info';
    if (status === 'SUSPENDED') return 'warning';
    return 'danger';
};

async function loadLookups() {
    try {
        const res = await api.get('/hr/settings/overview');
        lookups.value = res.data.data;
    } catch {}
}

async function loadEmployees(page = 1) {
    loading.value = true;
    error.value = '';
    filters.page = page;
    try {
        const params = { page };
        if (filters.search) params.search = filters.search;
        if (filters.department_id) params.department_id = filters.department_id;
        if (filters.location_id) params.location_id = filters.location_id;
        if (filters.status) params.status = filters.status;
        if (filters.employment_type) params.employment_type = filters.employment_type;
        const res = await api.get('/hr/employees', { params });
        employees.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to load employees.';
    } finally {
        loading.value = false;
    }
}

function openCreate() {
    editingId.value = null;
    Object.assign(form, defaultForm());
    const nextNum = (employees.value.total || 0) + 1;
    form.employee_code = 'EMP-' + String(nextNum).padStart(3, '0');
    if (lookups.value.locations.length) form.location_id = lookups.value.locations[0].id;
    if (lookups.value.shifts.length) form.shift_id = lookups.value.shifts[0].id;
    showModal.value = true;
}

function openEdit(emp) {
    editingId.value = emp.id;
    Object.assign(form, defaultForm(), {
        employee_code: emp.employee_code || '',
        name: emp.name || '',
        father_or_spouse_name: emp.father_or_spouse_name || '',
        cnic: emp.cnic || '',
        cnic_expiry_date: emp.cnic_expiry_date ? emp.cnic_expiry_date.slice(0, 10) : '',
        date_of_birth: emp.date_of_birth ? emp.date_of_birth.slice(0, 10) : '',
        gender: emp.gender || 'MALE',
        marital_status: emp.marital_status || 'SINGLE',
        blood_group: emp.blood_group || '',
        email: emp.email || '',
        personal_email: emp.personal_email || '',
        phone: emp.phone || '',
        emergency_contact_name: emp.emergency_contact_name || '',
        emergency_contact_phone: emp.emergency_contact_phone || '',
        address: emp.address || '',
        department_id: emp.department_id || '',
        designation_id: emp.designation_id || '',
        location_id: emp.location_id || '',
        shift_id: emp.shift_id || '',
        reporting_manager_id: emp.reporting_manager_id || '',
        biometric_code: emp.biometric_code || '',
        employment_type: emp.employment_type || 'PERMANENT',
        joining_date: emp.joining_date ? emp.joining_date.slice(0, 10) : '',
        probation_end_date: emp.probation_end_date ? emp.probation_end_date.slice(0, 10) : '',
        contract_end_date: emp.contract_end_date ? emp.contract_end_date.slice(0, 10) : '',
        status: emp.status || 'ACTIVE',
        base_salary: Number((emp.base_salary_minor || 0) / 100),
        stipend: Number((emp.stipend_minor || 0) / 100),
        payment_mode: emp.payment_mode || 'BANK',
        bank_name: emp.bank_name || '',
        bank_account_title: emp.bank_account_title || '',
        bank_account_number: emp.bank_account_number || '',
        iban: emp.iban || '',
        tax_exempt: Boolean(emp.tax_exempt),
        eobi_enabled: Boolean(emp.eobi_enabled),
        pf_enabled: Boolean(emp.pf_enabled),
        pf_employee_percent: emp.pf_employee_percent || 0,
        pf_employer_percent: emp.pf_employer_percent || 0,
        create_portal_account: false,
        portal_password: '',
    });
    showModal.value = true;
}

async function saveEmployee() {
    saving.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...form };
        for (const key of ['department_id', 'designation_id', 'location_id', 'shift_id', 'reporting_manager_id', 'cnic_expiry_date', 'date_of_birth', 'probation_end_date', 'contract_end_date', 'portal_password']) {
            if (payload[key] === '') payload[key] = null;
        }
        if (editingId.value) {
            await api.put(`/hr/employees/${editingId.value}`, payload);
            success.value = 'Employee profile updated successfully.';
        } else {
            const res = await api.post('/hr/employees', payload);
            success.value = `Employee ${res.data.data.employee_code} onboarded successfully.`;
        }
        showModal.value = false;
        await Promise.all([loadEmployees(filters.page), loadLookups()]);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save employee.';
    } finally {
        saving.value = false;
    }
}

function resetFilters() {
    filters.search = '';
    filters.department_id = '';
    filters.location_id = '';
    filters.status = '';
    filters.employment_type = '';
    loadEmployees(1);
}

let searchTimer = null;
watch(
    () => filters.search,
    () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => loadEmployees(1), 280);
    }
);

onMounted(async () => {
    await Promise.all([loadLookups(), loadEmployees(1)]);
    if (route.query.new === '1' && can('hr.manage')) {
        openCreate();
        router.replace('/hr/employees');
    }
});
</script>

<template>
    <div>
        <div class="page-head">
            <div>
                <span class="eyebrow">Human Resources</span>
                <h1>Employee Directory</h1>
                <p class="page-subtitle">Centralized staff master, department placement, biometric IDs, banking details, and 360° dossiers.</p>
            </div>
            <div class="page-actions">
                <RouterLink to="/hr" class="btn secondary with-icon">
                    <AppIcon name="dashboard" :size="14" /> HR Dashboard
                </RouterLink>
                <button v-if="can('hr.manage')" class="btn with-icon" @click="openCreate">
                    <AppIcon name="plus" :size="15" /> Onboard Employee
                </button>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error && !showModal" class="error">{{ error }}</div>

        <!-- Filters -->
        <section class="panel filter-panel">
            <div class="filter-grid">
                <div class="field" style="grid-column: span 2">
                    <label>Search Employee</label>
                    <div class="search-box" style="width: 100%">
                        <AppIcon name="search" :size="14" />
                        <input v-model="filters.search" placeholder="Name, code, CNIC, email, phone, biometric ID..." />
                    </div>
                </div>
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadEmployees(1)">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Location</label>
                    <select v-model="filters.location_id" @change="loadEmployees(1)">
                        <option value="">All Locations</option>
                        <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadEmployees(1)">
                        <option value="">All Statuses</option>
                        <option value="ACTIVE">Active</option>
                        <option value="PROBATION">Probation</option>
                        <option value="SUSPENDED">Suspended</option>
                        <option value="RESIGNED">Resigned</option>
                        <option value="TERMINATED">Terminated</option>
                    </select>
                </div>
                <div class="filter-actions">
                    <button class="btn secondary" @click="resetFilters">Reset</button>
                </div>
            </div>
        </section>

        <!-- Directory Table -->
        <section class="panel list-panel">
            <div v-if="loading" class="table-loading">Loading employee records...</div>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Department / Role</th>
                            <th>Location & Shift</th>
                            <th>CNIC / Contact</th>
                            <th>Biometric</th>
                            <th>Type</th>
                            <th class="number">Monthly Salary</th>
                            <th>Status</th>
                            <th class="number">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!loading && !employees.data.length">
                            <td colspan="9" class="empty-state">
                                <strong>No matching employees found</strong>
                                <span>Adjust your filters or onboard a new employee.</span>
                            </td>
                        </tr>
                        <tr v-for="emp in employees.data" :key="emp.id">
                            <td>
                                <div class="hr-emp-cell">
                                    <div class="hr-avatar">
                                        <img v-if="emp.photo_url" :src="emp.photo_url" :alt="emp.name" />
                                        <template v-else>{{ initials(emp.name) }}</template>
                                    </div>
                                    <div>
                                        <strong>
                                            <RouterLink :to="`/hr/employees/${emp.id}`" style="color: #101828; text-decoration: none">
                                                {{ emp.name }}
                                            </RouterLink>
                                        </strong>
                                        <small>{{ emp.employee_code }} <span v-if="emp.user_id">· ESS Portal</span></small>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <strong>{{ emp.designation_ref?.title || emp.designation || '—' }}</strong>
                                <small>{{ emp.department?.name || 'Unassigned' }}</small>
                            </td>
                            <td>
                                <strong>{{ emp.location?.name || '—' }}</strong>
                                <small>{{ emp.shift ? `${emp.shift.name} (${emp.shift.start_time}-${emp.shift.end_time})` : 'No shift' }}</small>
                            </td>
                            <td>
                                <strong>{{ emp.cnic || '—' }}</strong>
                                <small>{{ emp.phone || emp.email || '—' }}</small>
                            </td>
                            <td>{{ emp.biometric_code || '—' }}</td>
                            <td>{{ emp.employment_type }}</td>
                            <td class="number">
                                <strong>{{ fmtMoney(emp.base_salary_minor) }}</strong>
                                <small>{{ emp.payment_mode }}</small>
                            </td>
                            <td><span class="status" :class="statusBadge(emp.status)">{{ emp.status }}</span></td>
                            <td class="number">
                                <div class="row-actions" style="justify-content: flex-end">
                                    <RouterLink :to="`/hr/employees/${emp.id}`" class="btn secondary with-icon" style="padding: 5px 8px; font-size: 10px">
                                        <AppIcon name="eye" :size="13" /> Profile
                                    </RouterLink>
                                    <button v-if="can('hr.manage')" class="btn secondary icon-only" title="Quick edit" @click="openEdit(emp)">
                                        <AppIcon name="edit" :size="13" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="pagination">
                <span>Showing {{ employees.data.length }} of {{ employees.total }} employees</span>
                <div>
                    <button class="secondary" :disabled="employees.current_page <= 1" @click="loadEmployees(employees.current_page - 1)">Prev</button>
                    <span>Page {{ employees.current_page }} of {{ employees.last_page }}</span>
                    <button class="secondary" :disabled="employees.current_page >= employees.last_page" @click="loadEmployees(employees.current_page + 1)">Next</button>
                </div>
            </div>
        </section>

        <!-- Onboarding / Edit Modal -->
        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <div class="detail-modal">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Employee Master</span>
                        <strong>{{ editingId ? 'Edit Employee Profile' : 'Onboard New Employee' }}</strong>
                    </div>
                    <button class="secondary icon-only" @click="showModal = false"><AppIcon name="close" :size="15" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="saveEmployee">
                    <div v-if="error" class="error">{{ error }}</div>

                    <div class="hr-form-section">
                        <h3>1. Personal & Identity</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label>Employee Code *</label>
                                <input v-model="form.employee_code" required placeholder="EMP-007" />
                            </div>
                            <div class="field">
                                <label>Full Name *</label>
                                <input v-model="form.name" required placeholder="Full legal name" />
                            </div>
                            <div class="field">
                                <label>Father / Spouse Name</label>
                                <input v-model="form.father_or_spouse_name" />
                            </div>
                            <div class="field">
                                <label>CNIC / National ID</label>
                                <input v-model="form.cnic" placeholder="35202-1234567-1" />
                            </div>
                            <div class="field">
                                <label>CNIC Expiry Date</label>
                                <input v-model="form.cnic_expiry_date" type="date" />
                            </div>
                            <div class="field">
                                <label>Date of Birth</label>
                                <input v-model="form.date_of_birth" type="date" />
                            </div>
                            <div class="field">
                                <label>Gender</label>
                                <select v-model="form.gender">
                                    <option value="MALE">Male</option>
                                    <option value="FEMALE">Female</option>
                                    <option value="OTHER">Other</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Marital Status</label>
                                <select v-model="form.marital_status">
                                    <option value="SINGLE">Single</option>
                                    <option value="MARRIED">Married</option>
                                    <option value="DIVORCED">Divorced</option>
                                    <option value="WIDOWED">Widowed</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Blood Group</label>
                                <input v-model="form.blood_group" placeholder="O+, A+, B-..." />
                            </div>
                            <div class="field">
                                <label>Work Email</label>
                                <input v-model="form.email" type="email" />
                            </div>
                            <div class="field">
                                <label>Phone</label>
                                <input v-model="form.phone" placeholder="0300-1234567" />
                            </div>
                            <div class="field">
                                <label>Emergency Contact</label>
                                <input v-model="form.emergency_contact_name" placeholder="Contact person" />
                            </div>
                            <div class="field">
                                <label>Emergency Phone</label>
                                <input v-model="form.emergency_contact_phone" placeholder="0300-0000000" />
                            </div>
                            <div class="field" style="grid-column: span 2">
                                <label>Residential Address</label>
                                <input v-model="form.address" />
                            </div>
                        </div>
                    </div>

                    <div class="hr-form-section">
                        <h3>2. Job Placement & Shift</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label>Department</label>
                                <select v-model="form.department_id">
                                    <option value="">Select department</option>
                                    <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Designation</label>
                                <select v-model="form.designation_id">
                                    <option value="">Select designation</option>
                                    <option v-for="d in lookups.designations" :key="d.id" :value="d.id">{{ d.title }} {{ d.grade ? `(${d.grade})` : '' }}</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Work Location</label>
                                <select v-model="form.location_id">
                                    <option value="">Select location</option>
                                    <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Assigned Shift</label>
                                <select v-model="form.shift_id">
                                    <option value="">Select shift</option>
                                    <option v-for="s in lookups.shifts" :key="s.id" :value="s.id">{{ s.name }} ({{ s.start_time }}-{{ s.end_time }})</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Reporting Manager</label>
                                <select v-model="form.reporting_manager_id">
                                    <option value="">None / Top Level</option>
                                    <option v-for="m in lookups.employees_min" :key="m.id" :value="m.id">{{ m.name }} ({{ m.employee_code }})</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Biometric Device Code</label>
                                <input v-model="form.biometric_code" placeholder="BioTime ID e.g. 1007" />
                            </div>
                            <div class="field">
                                <label>Employment Type</label>
                                <select v-model="form.employment_type">
                                    <option value="PERMANENT">Permanent</option>
                                    <option value="PROBATION">Probation</option>
                                    <option value="CONTRACT">Contract</option>
                                    <option value="INTERN">Intern</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Joining Date</label>
                                <input v-model="form.joining_date" type="date" />
                            </div>
                            <div class="field">
                                <label>Status</label>
                                <select v-model="form.status">
                                    <option value="ACTIVE">Active</option>
                                    <option value="PROBATION">Probation</option>
                                    <option value="SUSPENDED">Suspended</option>
                                    <option value="RESIGNED">Resigned</option>
                                    <option value="TERMINATED">Terminated</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Probation End Date</label>
                                <input v-model="form.probation_end_date" type="date" />
                            </div>
                            <div class="field">
                                <label>Contract End Date</label>
                                <input v-model="form.contract_end_date" type="date" />
                            </div>
                        </div>
                    </div>

                    <div class="hr-form-section">
                        <h3>3. Compensation, Banking & Statutory Deductions</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label>Monthly Base Salary (PKR)</label>
                                <input v-model.number="form.base_salary" type="number" min="0" step="0.01" />
                            </div>
                            <div class="field">
                                <label>Monthly Stipend (PKR)</label>
                                <input v-model.number="form.stipend" type="number" min="0" step="0.01" />
                            </div>
                            <div class="field">
                                <label>Disbursement Mode</label>
                                <select v-model="form.payment_mode">
                                    <option value="BANK">Bank Transfer</option>
                                    <option value="CASH">Cash</option>
                                </select>
                            </div>
                            <div class="field">
                                <label>Bank Name</label>
                                <input v-model="form.bank_name" placeholder="Meezan Bank, HBL, UBL..." />
                            </div>
                            <div class="field">
                                <label>Account Title</label>
                                <input v-model="form.bank_account_title" />
                            </div>
                            <div class="field">
                                <label>Account Number</label>
                                <input v-model="form.bank_account_number" />
                            </div>
                            <div class="field" style="grid-column: span 2">
                                <label>IBAN</label>
                                <input v-model="form.iban" placeholder="PK00XXXX0000000000000000" />
                            </div>
                            <div class="field">
                                <label>PF Employee / Employer %</label>
                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 6px">
                                    <input v-model.number="form.pf_employee_percent" type="number" min="0" max="50" step="0.5" placeholder="Emp %" />
                                    <input v-model.number="form.pf_employer_percent" type="number" min="0" max="50" step="0.5" placeholder="Co %" />
                                </div>
                            </div>
                        </div>
                        <div style="display: flex; flex-wrap: wrap; gap: 18px; margin-top: 12px; font-size: 11px; color: #344054">
                            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer">
                                <input v-model="form.eobi_enabled" type="checkbox" style="width: auto" /> EOBI Applicable
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer">
                                <input v-model="form.pf_enabled" type="checkbox" style="width: auto" /> Provident Fund Enabled
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer">
                                <input v-model="form.tax_exempt" type="checkbox" style="width: auto" /> Income Tax Exempt
                            </label>
                        </div>
                    </div>

                    <div v-if="!editingId" class="hr-form-section">
                        <h3>4. Employee Self-Service (ESS) Portal Account</h3>
                        <label style="display: flex; align-items: center; gap: 8px; font-size: 12px; cursor: pointer">
                            <input v-model="form.create_portal_account" type="checkbox" style="width: auto" />
                            <span>Create Self-Service login account using Work Email (assigns <strong>Employee</strong> role)</span>
                        </label>
                        <div v-if="form.create_portal_account" class="form-grid" style="margin-top: 10px">
                            <div class="field">
                                <label>Temporary Portal Password (min 8 chars)</label>
                                <input v-model="form.portal_password" type="password" minlength="8" placeholder="Set initial password" />
                            </div>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="secondary" @click="showModal = false">Cancel</button>
                        <button type="submit" :disabled="saving" class="with-icon">
                            <AppIcon name="save" :size="14" /> {{ saving ? 'Saving...' : editingId ? 'Save Changes' : 'Onboard Employee' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
