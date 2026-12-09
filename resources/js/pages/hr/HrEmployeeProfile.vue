<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';

const route = useRoute();
const employeeId = computed(() => route.params.id);

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');
const emp = ref(null);
const activeTab = ref('overview');

const showStatusModal = ref(false);
const statusForm = reactive({
    status: 'ACTIVE',
    effective_date: localDateString(),
    reason: '',
});

const qualForm = reactive({ degree: '', institution: '', major: '', passing_year: '', grade_or_cgpa: '' });
const expForm = reactive({ organization: '', job_title: '', from_date: '', to_date: '', reason_for_leaving: '' });
const docForm = reactive({ document_type: 'CNIC', title: '', issued_date: '', expiry_date: '', file: null });
const docFileInput = ref(null);
const photoInput = ref(null);

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');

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

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get(`/hr/employees/${employeeId.value}`);
        emp.value = res.data.data;
        statusForm.status = emp.value.status;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load employee profile.';
    } finally {
        loading.value = false;
    }
}

async function onPhotoSelected(event) {
    const file = event.target.files?.[0];
    if (!file) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const fd = new FormData();
        fd.append('photo', file);
        const res = await api.post(`/hr/employees/${emp.value.id}/photo`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        emp.value.photo_url = res.data.data.photo_url;
        success.value = 'Profile photograph updated.';
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to upload photo.';
    } finally {
        busy.value = false;
        if (photoInput.value) photoInput.value.value = '';
    }
}

async function submitStatusChange() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        await api.post(`/hr/employees/${emp.value.id}/status`, statusForm);
        showStatusModal.value = false;
        statusForm.reason = '';
        success.value = 'Employee status updated and logged to audit trail.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to update status.';
    } finally {
        busy.value = false;
    }
}

async function addQualification() {
    busy.value = true;
    error.value = '';
    try {
        await api.post(`/hr/employees/${emp.value.id}/qualifications`, {
            ...qualForm,
            passing_year: qualForm.passing_year || null,
        });
        Object.assign(qualForm, { degree: '', institution: '', major: '', passing_year: '', grade_or_cgpa: '' });
        success.value = 'Academic qualification added.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to add qualification.';
    } finally {
        busy.value = false;
    }
}

async function deleteQualification(id) {
    if (!confirm('Remove this qualification record?')) return;
    await api.delete(`/hr/employees/${emp.value.id}/qualifications/${id}`);
    await load();
}

async function addExperience() {
    busy.value = true;
    error.value = '';
    try {
        await api.post(`/hr/employees/${emp.value.id}/experiences`, {
            ...expForm,
            to_date: expForm.to_date || null,
        });
        Object.assign(expForm, { organization: '', job_title: '', from_date: '', to_date: '', reason_for_leaving: '' });
        success.value = 'Work experience added.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to add work experience.';
    } finally {
        busy.value = false;
    }
}

async function deleteExperience(id) {
    if (!confirm('Remove this work experience record?')) return;
    await api.delete(`/hr/employees/${emp.value.id}/experiences/${id}`);
    await load();
}

function onDocFileChange(event) {
    docForm.file = event.target.files?.[0] || null;
}

async function uploadDocument() {
    if (!docForm.file) {
        error.value = 'Please choose a file to upload.';
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        const fd = new FormData();
        fd.append('document_type', docForm.document_type);
        fd.append('title', docForm.title);
        if (docForm.issued_date) fd.append('issued_date', docForm.issued_date);
        if (docForm.expiry_date) fd.append('expiry_date', docForm.expiry_date);
        fd.append('file', docForm.file);
        await api.post(`/hr/employees/${emp.value.id}/documents`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        Object.assign(docForm, { document_type: 'CNIC', title: '', issued_date: '', expiry_date: '', file: null });
        if (docFileInput.value) docFileInput.value.value = '';
        success.value = 'Document uploaded to employee dossier.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Failed to upload document.';
    } finally {
        busy.value = false;
    }
}

async function deleteDocument(id) {
    if (!confirm('Permanently delete this document?')) return;
    await api.delete(`/hr/employees/${emp.value.id}/documents/${id}`);
    await load();
}

async function openCertificate(includeSalary = false) {
    try {
        const res = await api.get(`/hr/employees/${emp.value.id}/certificate/pdf`, {
            params: { include_salary: includeSalary ? 1 : 0 },
            responseType: 'blob',
        });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch (e) {
        error.value = 'Unable to generate employment certificate PDF.';
    }
}

onMounted(load);
</script>

<template>
    <div>
        <div style="margin-bottom: 12px">
            <RouterLink to="/hr/employees" class="btn secondary with-icon" style="font-size: 11px; padding: 6px 10px">
                <AppIcon name="back" :size="13" /> Back to Employee Directory
            </RouterLink>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading panel">
            <span class="spinner dark"></span>
            <span>Loading 360° employee dossier...</span>
        </div>

        <template v-else-if="emp">
            <!-- Hero Identity Banner -->
            <section class="hr-profile-banner">
                <div class="hr-profile-identity">
                    <div style="position: relative">
                        <div class="hr-avatar lg">
                            <img v-if="emp.photo_url" :src="emp.photo_url" :alt="emp.name" />
                            <template v-else>{{ initials(emp.name) }}</template>
                        </div>
                        <input ref="photoInput" type="file" accept="image/*" style="display: none" @change="onPhotoSelected" />
                        <button
                            v-if="can('hr.manage')"
                            type="button"
                            title="Upload photo"
                            class="btn secondary"
                            style="position: absolute; right: -4px; bottom: -4px; padding: 4px 6px; font-size: 9px; border-radius: 999px"
                            @click="photoInput?.click()"
                        >
                            <AppIcon name="upload" :size="11" />
                        </button>
                    </div>
                    <div>
                        <span class="eyebrow" style="color: #7dd3fc">{{ emp.employee_code }} · {{ emp.employment_type }}</span>
                        <h1>{{ emp.name }}</h1>
                        <p>
                            {{ emp.designation_ref?.title || emp.designation || 'Staff Member' }}
                            <span v-if="emp.department"> · {{ emp.department.name }}</span>
                            <span v-if="emp.location"> · {{ emp.location.name }}</span>
                        </p>
                        <div class="hr-profile-badges">
                            <span>Status: {{ emp.status }}</span>
                            <span v-if="emp.biometric_code">BioTime ID: {{ emp.biometric_code }}</span>
                            <span v-if="emp.shift">Shift: {{ emp.shift.name }} ({{ emp.shift.start_time }}–{{ emp.shift.end_time }})</span>
                            <span v-if="emp.user">ESS Linked: {{ emp.user.email }}</span>
                        </div>
                    </div>
                </div>
                <div class="hr-profile-actions">
                    <button class="btn secondary with-icon" @click="openCertificate(false)">
                        <AppIcon name="print" :size="14" /> Employment Certificate
                    </button>
                    <button class="btn secondary with-icon" @click="openCertificate(true)">
                        <AppIcon name="file" :size="14" /> Salary Certificate PDF
                    </button>
                    <button v-if="can('hr.manage')" class="btn with-icon" @click="showStatusModal = true">
                        <AppIcon name="shield" :size="14" /> Change Status
                    </button>
                </div>
            </section>

            <!-- Tabs -->
            <div class="report-tabs">
                <button :class="{ active: activeTab === 'overview' }" @click="activeTab = 'overview'">Personal & Job</button>
                <button :class="{ active: activeTab === 'compensation' }" @click="activeTab = 'compensation'">Compensation & Banking</button>
                <button :class="{ active: activeTab === 'credentials' }" @click="activeTab = 'credentials'">
                    Qualifications & Experience ({{ (emp.qualifications?.length || 0) + (emp.experiences?.length || 0) }})
                </button>
                <button :class="{ active: activeTab === 'documents' }" @click="activeTab = 'documents'">
                    Documents Vault ({{ emp.documents?.length || 0 }})
                </button>
                <button :class="{ active: activeTab === 'financials' }" @click="activeTab = 'financials'">
                    Loans & Payroll ({{ (emp.loans?.length || 0) + (emp.payroll_items?.length || 0) }})
                </button>
                <button :class="{ active: activeTab === 'audit' }" @click="activeTab = 'audit'">
                    Lifecycle Timeline ({{ emp.status_logs?.length || 0 }})
                </button>
            </div>

            <!-- Tab 1: Personal & Job -->
            <section v-if="activeTab === 'overview'" class="panel">
                <div class="panel-head">
                    <div>
                        <h2>Personal Identity & Organizational Placement</h2>
                        <p>Core HR master profile, reporting line, and emergency contact details</p>
                    </div>
                    <span class="status" :class="statusBadge(emp.status)">{{ emp.status }}</span>
                </div>
                <div class="hr-detail-grid">
                    <div class="hr-info-item"><span>Father / Spouse Name</span><strong>{{ emp.father_or_spouse_name || '—' }}</strong></div>
                    <div class="hr-info-item"><span>CNIC / National ID</span><strong>{{ emp.cnic || '—' }}</strong></div>
                    <div class="hr-info-item"><span>CNIC Expiry Date</span><strong>{{ fmtDate(emp.cnic_expiry_date) }}</strong></div>
                    <div class="hr-info-item"><span>Date of Birth</span><strong>{{ fmtDate(emp.date_of_birth) }}</strong></div>
                    <div class="hr-info-item"><span>Gender / Marital Status</span><strong>{{ emp.gender || '—' }} / {{ emp.marital_status || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Blood Group</span><strong>{{ emp.blood_group || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Work Email</span><strong>{{ emp.email || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Phone Number</span><strong>{{ emp.phone || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Emergency Contact</span><strong>{{ emp.emergency_contact_name || '—' }} {{ emp.emergency_contact_phone ? `(${emp.emergency_contact_phone})` : '' }}</strong></div>
                    <div class="hr-info-item"><span>Department & HOD</span><strong>{{ emp.department?.name || '—' }} {{ emp.department?.hod ? `(HOD: ${emp.department.hod.name})` : '' }}</strong></div>
                    <div class="hr-info-item"><span>Reporting Manager</span><strong>{{ emp.reporting_manager ? `${emp.reporting_manager.name} (${emp.reporting_manager.employee_code})` : 'Top Level' }}</strong></div>
                    <div class="hr-info-item"><span>Joining Date</span><strong>{{ fmtDate(emp.joining_date) }}</strong></div>
                    <div class="hr-info-item"><span>Probation End Date</span><strong>{{ fmtDate(emp.probation_end_date) }}</strong></div>
                    <div class="hr-info-item"><span>Confirmation Date</span><strong>{{ fmtDate(emp.confirmation_date) }}</strong></div>
                    <div class="hr-info-item"><span>Contract End / Exit Date</span><strong>{{ fmtDate(emp.contract_end_date || emp.exit_date) }}</strong></div>
                    <div class="hr-info-item" style="grid-column: 1 / -1"><span>Residential Address</span><strong>{{ emp.address || '—' }}</strong></div>
                </div>

                <div v-if="emp.direct_reports?.length" style="margin-top: 18px; padding-top: 14px; border-top: 1px solid #f0f2f5">
                    <div class="panel-head">
                        <div>
                            <h2>Direct Reports ({{ emp.direct_reports.length }})</h2>
                            <p>Team members reporting directly to {{ emp.name }}</p>
                        </div>
                    </div>
                    <div class="hr-pill-group">
                        <RouterLink
                            v-for="sub in emp.direct_reports"
                            :key="sub.id"
                            :to="`/hr/employees/${sub.id}`"
                            class="hr-pill-stat"
                            style="text-decoration: none"
                        >
                            <span>{{ sub.employee_code }} · {{ sub.status }}</span>
                            <strong style="font-size: 12px">{{ sub.name }}</strong>
                        </RouterLink>
                    </div>
                </div>
            </section>

            <!-- Tab 2: Compensation & Banking -->
            <section v-if="activeTab === 'compensation'" class="panel">
                <div class="panel-head">
                    <div>
                        <h2>Compensation, Bank Account & Statutory Compliance</h2>
                        <p>Salary disbursement routing, income tax treatment, EOBI, and Provident Fund configuration</p>
                    </div>
                </div>
                <div class="hr-detail-grid">
                    <div class="hr-info-item"><span>Monthly Base Salary</span><strong>{{ fmtMoney(emp.base_salary_minor) }}</strong></div>
                    <div class="hr-info-item"><span>Monthly Stipend</span><strong>{{ fmtMoney(emp.stipend_minor) }}</strong></div>
                    <div class="hr-info-item"><span>Payment Mode</span><strong>{{ emp.payment_mode || 'BANK' }}</strong></div>
                    <div class="hr-info-item"><span>Bank Name</span><strong>{{ emp.bank_name || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Account Title</span><strong>{{ emp.bank_account_title || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Account Number</span><strong>{{ emp.bank_account_number || '—' }}</strong></div>
                    <div class="hr-info-item" style="grid-column: span 2"><span>IBAN</span><strong>{{ emp.iban || '—' }}</strong></div>
                    <div class="hr-info-item"><span>Tax Treatment</span><strong>{{ emp.tax_exempt ? 'Tax Exempt' : 'FBR Progressive Slabs' }}</strong></div>
                    <div class="hr-info-item"><span>EOBI Status</span><strong>{{ emp.eobi_enabled ? 'Enrolled' : 'Not Enrolled' }}</strong></div>
                    <div class="hr-info-item"><span>Provident Fund</span><strong>{{ emp.pf_enabled ? `Employee ${emp.pf_employee_percent}% / Employer ${emp.pf_employer_percent}%` : 'Disabled' }}</strong></div>
                </div>
            </section>

            <!-- Tab 3: Qualifications & Experience -->
            <section v-if="activeTab === 'credentials'" class="hr-grid-2">
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Academic Qualifications</h2>
                            <p>Degrees, certifications, and institutions</p>
                        </div>
                    </div>
                    <form v-if="can('hr.manage')" class="hr-form-section" @submit.prevent="addQualification">
                        <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                            <div class="field"><label>Degree / Certificate *</label><input v-model="qualForm.degree" required placeholder="BS Computer Science" /></div>
                            <div class="field"><label>Institution *</label><input v-model="qualForm.institution" required placeholder="University / Institute" /></div>
                            <div class="field"><label>Major / Field</label><input v-model="qualForm.major" /></div>
                            <div class="field"><label>Passing Year / GPA</label>
                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 6px">
                                    <input v-model.number="qualForm.passing_year" type="number" placeholder="2020" />
                                    <input v-model="qualForm.grade_or_cgpa" placeholder="3.6 GPA" />
                                </div>
                            </div>
                        </div>
                        <div class="form-actions"><button type="submit" :disabled="busy" class="with-icon"><AppIcon name="plus" :size="13" /> Add Qualification</button></div>
                    </form>
                    <div v-if="!emp.qualifications?.length" class="empty-state">No academic records added yet.</div>
                    <table v-else>
                        <thead><tr><th>Degree</th><th>Institution</th><th>Year / Grade</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="q in emp.qualifications" :key="q.id">
                                <td><strong>{{ q.degree }}</strong><small>{{ q.major || '—' }}</small></td>
                                <td>{{ q.institution }}</td>
                                <td>{{ q.passing_year || '—' }} <small>{{ q.grade_or_cgpa || '' }}</small></td>
                                <td class="number">
                                    <button v-if="can('hr.manage')" class="secondary icon-only danger-button" @click="deleteQualification(q.id)">
                                        <AppIcon name="trash" :size="13" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Prior Work Experience</h2>
                            <p>Employment history prior to joining</p>
                        </div>
                    </div>
                    <form v-if="can('hr.manage')" class="hr-form-section" @submit.prevent="addExperience">
                        <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                            <div class="field"><label>Organization *</label><input v-model="expForm.organization" required /></div>
                            <div class="field"><label>Job Title *</label><input v-model="expForm.job_title" required /></div>
                            <div class="field"><label>From Date *</label><input v-model="expForm.from_date" type="date" required /></div>
                            <div class="field"><label>To Date</label><input v-model="expForm.to_date" type="date" /></div>
                            <div class="field" style="grid-column: span 2"><label>Reason for Leaving</label><input v-model="expForm.reason_for_leaving" /></div>
                        </div>
                        <div class="form-actions"><button type="submit" :disabled="busy" class="with-icon"><AppIcon name="plus" :size="13" /> Add Experience</button></div>
                    </form>
                    <div v-if="!emp.experiences?.length" class="empty-state">No prior experience recorded.</div>
                    <table v-else>
                        <thead><tr><th>Organization & Role</th><th>Duration</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="ex in emp.experiences" :key="ex.id">
                                <td><strong>{{ ex.organization }}</strong><small>{{ ex.job_title }} {{ ex.reason_for_leaving ? `· ${ex.reason_for_leaving}` : '' }}</small></td>
                                <td>{{ fmtDate(ex.from_date) }} → {{ fmtDate(ex.to_date) }}</td>
                                <td class="number">
                                    <button v-if="can('hr.manage')" class="secondary icon-only danger-button" @click="deleteExperience(ex.id)">
                                        <AppIcon name="trash" :size="13" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Tab 4: Documents Vault -->
            <section v-if="activeTab === 'documents'" class="panel">
                <div class="panel-head">
                    <div>
                        <h2>Employee Documents Vault</h2>
                        <p>CNIC copies, contracts, degrees, offer letters, and expiry-tracked compliance records</p>
                    </div>
                </div>
                <form v-if="can('hr.manage')" class="hr-form-section" @submit.prevent="uploadDocument">
                    <div class="form-grid">
                        <div class="field">
                            <label>Document Type *</label>
                            <select v-model="docForm.document_type">
                                <option value="CNIC">CNIC / National ID</option>
                                <option value="CONTRACT">Employment Contract</option>
                                <option value="OFFER_LETTER">Offer Letter</option>
                                <option value="DEGREE">Academic Degree</option>
                                <option value="EXPERIENCE">Experience Letter</option>
                                <option value="WARNING">Disciplinary Record</option>
                                <option value="OTHER">Other</option>
                            </select>
                        </div>
                        <div class="field"><label>Document Title *</label><input v-model="docForm.title" required placeholder="e.g. Signed Employment Contract 2026" /></div>
                        <div class="field"><label>Attach File (PDF/Image/DOC, max 5MB) *</label><input ref="docFileInput" type="file" required @change="onDocFileChange" /></div>
                        <div class="field"><label>Issued Date</label><input v-model="docForm.issued_date" type="date" /></div>
                        <div class="field"><label>Expiry Date (enables auto-alert)</label><input v-model="docForm.expiry_date" type="date" /></div>
                        <div class="field" style="display: flex; align-items: flex-end">
                            <button type="submit" :disabled="busy" class="with-icon"><AppIcon name="upload" :size="14" /> Upload Document</button>
                        </div>
                    </div>
                </form>

                <div v-if="!emp.documents?.length" class="empty-state">No documents uploaded yet.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>Title & File</th>
                                <th>Issued</th>
                                <th>Expiry Date</th>
                                <th>Uploaded By</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="doc in emp.documents" :key="doc.id">
                                <td><span class="status info">{{ doc.document_type }}</span></td>
                                <td><strong>{{ doc.title }}</strong><small>{{ doc.original_filename }}</small></td>
                                <td>{{ fmtDate(doc.issued_date) }}</td>
                                <td>{{ fmtDate(doc.expiry_date) }}</td>
                                <td>{{ doc.uploader?.name || 'System' }}</td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <a v-if="doc.file_url" :href="doc.file_url" target="_blank" class="btn secondary" style="padding: 5px 8px; font-size: 10px">View</a>
                                        <button v-if="can('hr.manage')" class="secondary icon-only danger-button" @click="deleteDocument(doc.id)">
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Tab 5: Loans & Payroll -->
            <section v-if="activeTab === 'financials'" class="hr-grid-2">
                <div class="panel table-panel">
                    <div class="panel-head">
                        <div>
                            <h2>Employee Loans & Advances</h2>
                            <p>Disbursed loans and outstanding installment recovery</p>
                        </div>
                    </div>
                    <div v-if="!emp.loans?.length" class="empty-state">No loans recorded for this employee.</div>
                    <table v-else>
                        <thead><tr><th>Loan #</th><th>Date</th><th class="number">Principal</th><th class="number">Balance</th><th>Status</th></tr></thead>
                        <tbody>
                            <tr v-for="ln in emp.loans" :key="ln.id">
                                <td><strong>{{ ln.loan_number }}</strong></td>
                                <td>{{ fmtDate(ln.disbursed_date) }}</td>
                                <td class="number">{{ fmtMoney(ln.principal_minor) }}</td>
                                <td class="number"><strong>{{ fmtMoney(ln.balance_minor) }}</strong></td>
                                <td><span class="status" :class="ln.status === 'CLOSED' ? 'success' : 'info'">{{ ln.status }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="panel table-panel">
                    <div class="panel-head">
                        <div>
                            <h2>Payroll History</h2>
                            <p>Posted salary runs and net disbursement records</p>
                        </div>
                    </div>
                    <div v-if="!emp.payroll_items?.length" class="empty-state">No payroll slips posted yet.</div>
                    <table v-else>
                        <thead><tr><th>Run #</th><th>Month</th><th class="number">Gross</th><th class="number">Deductions</th><th class="number">Net Pay</th></tr></thead>
                        <tbody>
                            <tr v-for="pi in emp.payroll_items" :key="pi.id">
                                <td><strong>{{ pi.payroll_run?.run_number || `#${pi.payroll_run_id}` }}</strong></td>
                                <td>{{ pi.payroll_run ? `${pi.payroll_run.year}-${String(pi.payroll_run.month).padStart(2, '0')}` : '—' }}</td>
                                <td class="number">{{ fmtMoney(pi.gross_salary_minor) }}</td>
                                <td class="number">{{ fmtMoney(pi.loan_deduction_minor + pi.other_deductions_minor) }}</td>
                                <td class="number"><strong>{{ fmtMoney(pi.net_salary_minor) }}</strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Tab 6: Audit Trail -->
            <section v-if="activeTab === 'audit'" class="panel">
                <div class="panel-head">
                    <div>
                        <h2>Employment Lifecycle Audit Trail</h2>
                        <p>Immutable chronological record of onboarding, probation confirmations, suspensions, and exits</p>
                    </div>
                </div>
                <div v-if="!emp.status_logs?.length" class="empty-state">No status history recorded.</div>
                <div v-else class="hr-timeline">
                    <div v-for="log in emp.status_logs" :key="log.id" class="hr-timeline-item">
                        <div style="display: flex; align-items: center; gap: 8px">
                            <span class="status" :class="statusBadge(log.to_status)">{{ log.from_status ? `${log.from_status} → ${log.to_status}` : log.to_status }}</span>
                            <strong style="font-size: 12px">{{ fmtDate(log.effective_date) }}</strong>
                            <small style="color: #98a2b3">by {{ log.actor?.name || 'System' }}</small>
                        </div>
                        <p style="margin: 5px 0 0; font-size: 11px; color: #475467">{{ log.reason || 'Status transition' }}</p>
                    </div>
                </div>
            </section>
        </template>

        <!-- Status Change Modal -->
        <div v-if="showStatusModal" class="modal-backdrop" @click.self="showStatusModal = false">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Lifecycle Action</span>
                        <strong>Update Employment Status</strong>
                    </div>
                    <button class="secondary icon-only" @click="showStatusModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitStatusChange">
                    <div class="field" style="margin-bottom: 12px">
                        <label>New Status *</label>
                        <select v-model="statusForm.status" required>
                            <option value="ACTIVE">Active (Confirmed)</option>
                            <option value="PROBATION">Probation</option>
                            <option value="SUSPENDED">Suspended</option>
                            <option value="RESIGNED">Resigned</option>
                            <option value="TERMINATED">Terminated</option>
                        </select>
                    </div>
                    <div class="field" style="margin-bottom: 12px">
                        <label>Effective Date *</label>
                        <input v-model="statusForm.effective_date" type="date" required />
                    </div>
                    <div class="field" style="margin-bottom: 14px">
                        <label>Reason / HR Remarks *</label>
                        <textarea v-model="statusForm.reason" rows="3" required placeholder="e.g. Successfully completed 90-day probation period"></textarea>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="secondary" @click="showStatusModal = false">Cancel</button>
                        <button type="submit" :disabled="busy">{{ busy ? 'Updating...' : 'Confirm Status Change' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
