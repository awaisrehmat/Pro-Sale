<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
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

const activeLoanBalanceMinor = computed(() =>
    (emp.value?.loans || []).filter((l) => l.status !== 'CLOSED' && l.status !== 'REVERSED').reduce((sum, l) => sum + (l.balance_minor || 0), 0)
);
const latestPayrollItem = computed(() => emp.value?.payroll_items?.[0] || null);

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

watch(employeeId, load);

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
    if (busy.value || !confirm('Remove this qualification record?')) return;
    busy.value = true;
    error.value = '';
    try {
        await api.delete(`/hr/employees/${emp.value.id}/qualifications/${id}`);
        success.value = 'Qualification removed.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to delete qualification.';
    } finally {
        busy.value = false;
    }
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
    if (busy.value || !confirm('Remove this work experience record?')) return;
    busy.value = true;
    error.value = '';
    try {
        await api.delete(`/hr/employees/${emp.value.id}/experiences/${id}`);
        success.value = 'Work experience removed.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to delete work experience.';
    } finally {
        busy.value = false;
    }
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
    if (busy.value || !confirm('Permanently delete this document?')) return;
    busy.value = true;
    error.value = '';
    try {
        await api.delete(`/hr/employees/${emp.value.id}/documents/${id}`);
        success.value = 'Document deleted.';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to delete document.';
    } finally {
        busy.value = false;
    }
}

async function openCertificate(includeSalary = false) {
    try {
        const res = await api.get(`/hr/employees/${emp.value.id}/certificate/pdf`, {
            params: { include_salary: includeSalary ? 1 : 0 },
            responseType: 'blob',
        });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate employment certificate PDF.';
    }
}

async function openWarningPdf(warningId) {
    try {
        const res = await api.get(`/hr/warnings/${warningId}/letter/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate warning letter PDF.';
    }
}

async function openEvaluationPdf(evalId) {
    try {
        const res = await api.get(`/hr/evaluations/${evalId}/report/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate performance scorecard PDF.';
    }
}

async function openSettlementPdf(settlementId, kind = 'statement') {
    const endpoint =
        kind === 'experience'
            ? `/hr/final-settlements/${settlementId}/experience-letter/pdf`
            : `/hr/final-settlements/${settlementId}/statement/pdf`;
    try {
        const res = await api.get(endpoint, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate final settlement PDF.';
    }
}

onMounted(load);
</script>

<template>
    <div class="hrms-page">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px">
            <RouterLink to="/hr/employees" class="hrd-btn-ghost" style="padding: 7px 12px">
                <AppIcon name="back" :size="13" /> Back to Employee Directory
            </RouterLink>
            <div v-if="emp" style="display: flex; gap: 8px">
                <button type="button" class="hrd-btn-ghost" @click="openCertificate(false)">
                    <AppIcon name="print" :size="14" /> Employment Certificate
                </button>
                <button type="button" class="hrd-btn-ghost" @click="openCertificate(true)">
                    <AppIcon name="file" :size="14" /> Salary Certificate PDF
                </button>
                <button v-if="can('hr.manage')" type="button" class="hrd-btn-primary" @click="showStatusModal = true">
                    <AppIcon name="shield" :size="14" /> Change Status
                </button>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading hrd-card">
            <span class="spinner dark"></span>
            <span>Loading 360° employee dossier...</span>
        </div>

        <!-- Sticky 2-Column 360° Profile Layout (SAG-ERP signature, improved) -->
        <div v-else-if="emp" class="ep-layout">
            <!-- LEFT STICKY SIDEBAR CARD -->
            <aside class="ep-sidebar">
                <div class="ep-avatar-box">
                    <div class="ep-avatar-ring">
                        <div class="ep-avatar-inner">
                            <img v-if="emp.photo_url" :src="emp.photo_url" :alt="emp.name" />
                            <template v-else>{{ initials(emp.name) }}</template>
                        </div>
                        <input ref="photoInput" type="file" accept="image/*" style="display: none" @change="onPhotoSelected" />
                        <button
                            v-if="can('hr.manage')"
                            type="button"
                            class="ep-avatar-upload"
                            title="Upload profile photo"
                            @click="photoInput?.click()"
                        >
                            <AppIcon name="upload" :size="13" />
                        </button>
                    </div>
                    <h2 class="ep-name">{{ emp.name }}</h2>
                    <span class="ep-role-badge">{{ emp.designation_ref?.title || emp.designation || 'Staff Member' }}</span>
                    <div style="margin-top: 8px">
                        <span class="status" :class="statusBadge(emp.status)">{{ emp.status }}</span>
                        <span style="margin-left: 6px; font-size: 12.5px; color: #6c7589; font-weight: 700">{{ emp.employee_code }}</span>
                    </div>
                </div>

                <!-- Tenure & Profile Health Tiles -->
                <div class="ep-stat-strip">
                    <div class="ep-stat-tile">
                        <span class="ep-stat-ic"><AppIcon name="calendar" :size="16" /></span>
                        <div>
                            <strong>{{ emp.tenure_label || 'N/A' }}</strong>
                            <small>Service Tenure</small>
                        </div>
                    </div>
                    <div class="ep-stat-tile">
                        <span class="ep-stat-ic"><AppIcon name="shield" :size="16" /></span>
                        <div>
                            <strong>{{ emp.profile_completion || 0 }}%</strong>
                            <small>Profile Health</small>
                        </div>
                    </div>
                </div>

                <!-- Completion Progress Bar -->
                <div class="ep-completion-bar">
                    <div class="ep-completion-head">
                        <span>Dossier Completeness</span>
                        <span>{{ emp.profile_completion || 0 }}%</span>
                    </div>
                    <div class="hr-comp-track" style="height: 9px">
                        <div
                            class="hr-comp-fill"
                            :class="emp.profile_completion >= 80 ? 'high' : emp.profile_completion >= 50 ? 'mid' : 'low'"
                            :style="{ width: (emp.profile_completion || 0) + '%' }"
                        ></div>
                    </div>
                </div>

                <h4 class="ep-kv-title">Personal &amp; Job Snapshot</h4>
                <ul class="ep-kv-list">
                    <li><span>Department</span><span>{{ emp.department?.name || '—' }}</span></li>
                    <li><span>Location</span><span>{{ emp.location?.name || '—' }}</span></li>
                    <li><span>Shift</span><span>{{ emp.shift ? `${emp.shift.name} (${emp.shift.start_time}–${emp.shift.end_time})` : '—' }}</span></li>
                    <li><span>Employment</span><span>{{ emp.employment_type }}</span></li>
                    <li><span>Joined</span><span>{{ fmtDate(emp.joining_date) }}</span></li>
                    <li><span>CNIC</span><span>{{ emp.cnic || '—' }}</span></li>
                    <li><span>BioTime ID</span><span>{{ emp.biometric_code || '—' }}</span></li>
                    <li><span>Phone</span><span>{{ emp.phone || '—' }}</span></li>
                    <li><span>Email</span><span>{{ emp.email || '—' }}</span></li>
                    <li><span>Manager</span><span>{{ emp.reporting_manager?.name || 'Top Level' }}</span></li>
                </ul>

                <div class="ep-sidebar-actions">
                    <button v-if="can('hr.manage')" type="button" class="hrd-btn-primary" style="justify-content: center" @click="showStatusModal = true">
                        <AppIcon name="shield" :size="14" /> Update Employment Status
                    </button>
                    <button type="button" class="hrd-btn-ghost" style="justify-content: center" @click="openCertificate(false)">
                        <AppIcon name="print" :size="14" /> Print Employment Certificate
                    </button>
                </div>
            </aside>

            <!-- RIGHT TABBED WORKSPACE -->
            <div style="min-width: 0">
                <div class="ep-pills">
                    <button :class="{ active: activeTab === 'overview' }" @click="activeTab = 'overview'">
                        <AppIcon name="customer" :size="14" /> Overview &amp; Job
                    </button>
                    <button :class="{ active: activeTab === 'compensation' }" @click="activeTab = 'compensation'">
                        <AppIcon name="payment" :size="14" /> Compensation &amp; Bank
                    </button>
                    <button :class="{ active: activeTab === 'credentials' }" @click="activeTab = 'credentials'">
                        <AppIcon name="award" :size="14" /> Education &amp; Experience
                    </button>
                    <button :class="{ active: activeTab === 'documents' }" @click="activeTab = 'documents'">
                        <AppIcon name="file" :size="14" /> Documents ({{ emp.documents?.length || 0 }})
                    </button>
                    <button :class="{ active: activeTab === 'financials' }" @click="activeTab = 'financials'">
                        <AppIcon name="ledger" :size="14" /> Salary &amp; Loans
                    </button>
                    <button :class="{ active: activeTab === 'attendance' }" @click="activeTab = 'attendance'">
                        <AppIcon name="calendar" :size="14" /> Attendance &amp; Roster ({{ emp.attendance_records?.length || 0 }})
                    </button>
                    <button :class="{ active: activeTab === 'leaves' }" @click="activeTab = 'leaves'">
                        <AppIcon name="file" :size="14" /> Leaves ({{ emp.leave_requests?.length || 0 }})
                    </button>
                    <button :class="{ active: activeTab === 'discipline' }" @click="activeTab = 'discipline'">
                        <AppIcon name="award" :size="14" /> Warnings &amp; Appraisals ({{ (emp.warnings?.length || 0) + (emp.performance_evaluations?.length || 0) }})
                    </button>
                    <button :class="{ active: activeTab === 'audit' }" @click="activeTab = 'audit'">
                        <AppIcon name="calendar" :size="14" /> Timeline ({{ emp.status_logs?.length || 0 }})
                    </button>
                </div>

                <!-- Tab 1: Overview & Job -->
                <section v-if="activeTab === 'overview'" class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Personal Identity &amp; Employment Details</h2>
                            <p class="hrd-card__sub">Complete personal record, statutory dates, and organizational placement</p>
                        </div>
                        <span v-if="emp.user" class="status success">ESS Portal Active ({{ emp.user.email }})</span>
                    </div>
                    <div class="hrd-card__body">
                        <div class="hr-detail-grid">
                            <div class="hr-info-item"><span>Father / Spouse Name</span><strong>{{ emp.father_or_spouse_name || '—' }}</strong></div>
                            <div class="hr-info-item"><span>CNIC / National ID</span><strong>{{ emp.cnic || '—' }}</strong></div>
                            <div class="hr-info-item"><span>CNIC Expiry Date</span><strong>{{ fmtDate(emp.cnic_expiry_date) }}</strong></div>
                            <div class="hr-info-item"><span>Date of Birth</span><strong>{{ fmtDate(emp.date_of_birth) }}</strong></div>
                            <div class="hr-info-item"><span>Gender / Marital Status</span><strong>{{ emp.gender || '—' }} / {{ emp.marital_status || '—' }}</strong></div>
                            <div class="hr-info-item"><span>Blood Group</span><strong>{{ emp.blood_group || '—' }}</strong></div>
                            <div class="hr-info-item"><span>Personal Email</span><strong>{{ emp.personal_email || '—' }}</strong></div>
                            <div class="hr-info-item"><span>Emergency Contact</span><strong>{{ emp.emergency_contact_name || '—' }} {{ emp.emergency_contact_phone ? `(${emp.emergency_contact_phone})` : '' }}</strong></div>
                            <div class="hr-info-item"><span>Department HOD</span><strong>{{ emp.department?.hod ? `${emp.department.hod.name} (${emp.department.hod.employee_code})` : '—' }}</strong></div>
                            <div class="hr-info-item"><span>Probation End Date</span><strong>{{ fmtDate(emp.probation_end_date) }}</strong></div>
                            <div class="hr-info-item"><span>Confirmation Date</span><strong>{{ fmtDate(emp.confirmation_date) }}</strong></div>
                            <div class="hr-info-item"><span>Contract End / Exit Date</span><strong>{{ fmtDate(emp.contract_end_date || emp.exit_date) }}</strong></div>
                            <div class="hr-info-item" style="grid-column: 1 / -1"><span>Residential Address</span><strong>{{ emp.address || '—' }}</strong></div>
                        </div>

                        <div v-if="emp.direct_reports?.length" style="margin-top: 20px; padding-top: 16px; border-top: 1px dashed #eaecf2">
                            <h4 class="ep-kv-title">Direct Reports ({{ emp.direct_reports.length }})</h4>
                            <div class="hr-pill-group" style="margin-top: 10px">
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
                    </div>
                </section>

                <!-- Tab 2: Compensation & Bank -->
                <section v-if="activeTab === 'compensation'" class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Compensation, Banking &amp; Statutory Settings</h2>
                            <p class="hrd-card__sub">Base package, bank transfer routing, income tax slab handling, EOBI &amp; PF</p>
                        </div>
                    </div>
                    <div class="hrd-card__body">
                        <div class="ep-salary-tiles">
                            <div class="ep-sal-tile indigo"><span>Monthly Base</span><strong>{{ fmtMoney(emp.base_salary_minor) }}</strong></div>
                            <div class="ep-sal-tile"><span>Monthly Stipend</span><strong>{{ fmtMoney(emp.stipend_minor) }}</strong></div>
                            <div class="ep-sal-tile green"><span>Disbursement</span><strong>{{ emp.payment_mode || 'BANK' }}</strong></div>
                            <div class="ep-sal-tile"><span>Tax Regime</span><strong>{{ emp.tax_exempt ? 'Exempt' : 'FBR Slabs' }}</strong></div>
                        </div>
                        <div class="hr-detail-grid">
                            <div class="hr-info-item"><span>Bank Name</span><strong>{{ emp.bank_name || '—' }}</strong></div>
                            <div class="hr-info-item"><span>Account Title</span><strong>{{ emp.bank_account_title || '—' }}</strong></div>
                            <div class="hr-info-item"><span>Account Number</span><strong>{{ emp.bank_account_number || '—' }}</strong></div>
                            <div class="hr-info-item" style="grid-column: span 2"><span>IBAN</span><strong>{{ emp.iban || '—' }}</strong></div>
                            <div class="hr-info-item"><span>EOBI Enrollment</span><strong>{{ emp.eobi_enabled ? 'Enrolled' : 'Not Enrolled' }}</strong></div>
                            <div class="hr-info-item" style="grid-column: span 2"><span>Provident Fund</span><strong>{{ emp.pf_enabled ? `Employee ${emp.pf_employee_percent}% · Employer ${emp.pf_employer_percent}%` : 'Not Enrolled' }}</strong></div>
                            <div class="hr-info-item">
                                <span>Fuel Entitlement</span>
                                <strong>
                                    {{ emp.fuel_allowance ? `${emp.fuel_allowance.monthly_liters} L ${emp.fuel_allowance.fuel_type} (${emp.fuel_allowance.status})` : 'Not Assigned' }}
                                </strong>
                            </div>
                        </div>

                        <div style="margin-top: 20px; padding-top: 16px; border-top: 1px solid var(--hr-border)">
                            <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 10px">
                                <div>
                                    <h3 style="margin: 0; font-size: 15px">Salary Revision &amp; Increment History</h3>
                                    <small style="color: var(--hr-muted)">Chronological base salary updates, promotions, and annual increments</small>
                                </div>
                                <RouterLink v-if="can('payroll.manage')" to="/payroll/salaries" class="hrd-btn-ghost">Manage Salaries &amp; Increments →</RouterLink>
                            </div>
                            <div v-if="!emp.salary_revisions?.length" class="empty-state">No salary revisions or increments recorded yet.</div>
                            <div v-else class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Ref #</th>
                                            <th>Effective Date</th>
                                            <th>Type</th>
                                            <th class="number">Previous Base</th>
                                            <th class="number">Increment</th>
                                            <th class="number">Revised Base</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="rev in emp.salary_revisions" :key="rev.id">
                                            <td><strong>{{ rev.revision_number }}</strong></td>
                                            <td>{{ fmtDate(rev.effective_date) }}</td>
                                            <td>{{ String(rev.revision_type || '').replaceAll('_', ' ') }}<small v-if="rev.remarks">{{ rev.remarks }}</small></td>
                                            <td class="number">{{ fmtMoney(rev.previous_base_minor) }}</td>
                                            <td class="number">
                                                <strong :style="{ color: rev.increment_minor >= 0 ? '#16a34a' : '#dc2626' }">
                                                    {{ rev.increment_minor >= 0 ? '+' : '-' }}{{ fmtMoney(Math.abs(rev.increment_minor)) }}
                                                </strong>
                                                <small>{{ rev.increment_percent >= 0 ? '+' : '' }}{{ Number(rev.increment_percent || 0).toFixed(2) }}%</small>
                                            </td>
                                            <td class="number"><strong>{{ fmtMoney(rev.new_base_minor) }}</strong></td>
                                            <td><span class="status" :class="rev.status === 'APPLIED' ? 'success' : rev.status === 'PENDING' ? 'warning' : 'danger'">{{ rev.status }}</span></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Tab 3: Education & Experience -->
                <div v-if="activeTab === 'credentials'" style="display: grid; gap: 16px">
                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div><h2 class="hrd-card__title">Academic Qualifications</h2><p class="hrd-card__sub">Degrees, diplomas, and professional certifications</p></div>
                        </div>
                        <div class="hrd-card__body">
                            <form v-if="can('hr.manage')" class="hr-form-section" @submit.prevent="addQualification">
                                <div class="form-grid">
                                    <div class="field"><label>Degree / Certification *</label><input v-model="qualForm.degree" required placeholder="BS Computer Science" /></div>
                                    <div class="field"><label>Institution *</label><input v-model="qualForm.institution" required /></div>
                                    <div class="field"><label>Major / Field</label><input v-model="qualForm.major" /></div>
                                    <div class="field"><label>Passing Year</label><input v-model.number="qualForm.passing_year" type="number" placeholder="2021" /></div>
                                    <div class="field"><label>Grade / CGPA</label><input v-model="qualForm.grade_or_cgpa" placeholder="3.6 GPA" /></div>
                                    <div class="field" style="display: flex; align-items: flex-end">
                                        <button type="submit" :disabled="busy" class="hrd-btn-primary"><AppIcon name="plus" :size="13" /> Add Degree</button>
                                    </div>
                                </div>
                            </form>
                            <div v-if="!emp.qualifications?.length" class="empty-state">No academic qualifications recorded yet.</div>
                            <table v-else>
                                <thead><tr><th>Degree</th><th>Institution</th><th>Year</th><th>Grade</th><th></th></tr></thead>
                                <tbody>
                                    <tr v-for="q in emp.qualifications" :key="q.id">
                                        <td><strong>{{ q.degree }}</strong><small>{{ q.major || '—' }}</small></td>
                                        <td>{{ q.institution }}</td>
                                        <td>{{ q.passing_year || '—' }}</td>
                                        <td>{{ q.grade_or_cgpa || '—' }}</td>
                                        <td class="number">
                                            <button v-if="can('hr.manage')" class="secondary icon-only danger-button" @click="deleteQualification(q.id)"><AppIcon name="trash" :size="13" /></button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div><h2 class="hrd-card__title">Work Experience Timeline</h2><p class="hrd-card__sub">Prior employment history and roles</p></div>
                        </div>
                        <div class="hrd-card__body">
                            <form v-if="can('hr.manage')" class="hr-form-section" @submit.prevent="addExperience">
                                <div class="form-grid">
                                    <div class="field"><label>Organization *</label><input v-model="expForm.organization" required /></div>
                                    <div class="field"><label>Job Title *</label><input v-model="expForm.job_title" required /></div>
                                    <div class="field"><label>From Date *</label><input v-model="expForm.from_date" type="date" required /></div>
                                    <div class="field"><label>To Date</label><input v-model="expForm.to_date" type="date" /></div>
                                    <div class="field"><label>Reason for Leaving</label><input v-model="expForm.reason_for_leaving" /></div>
                                    <div class="field" style="display: flex; align-items: flex-end">
                                        <button type="submit" :disabled="busy" class="hrd-btn-primary"><AppIcon name="plus" :size="13" /> Add Experience</button>
                                    </div>
                                </div>
                            </form>
                            <div v-if="!emp.experiences?.length" class="empty-state">No prior work experience recorded.</div>
                            <div v-else class="hr-timeline">
                                <div v-for="ex in emp.experiences" :key="ex.id" class="hr-timeline-item">
                                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; background: #faf9ff; border: 1px solid #ecebff; border-radius: 10px; padding: 11px 14px">
                                        <div>
                                            <strong style="font-size: 13px; color: #1e2433">{{ ex.job_title }} — {{ ex.organization }}</strong>
                                            <div style="font-size: 12px; color: #5b52e5; font-weight: 700; margin-top: 2px">{{ fmtDate(ex.from_date) }} → {{ fmtDate(ex.to_date) }}</div>
                                            <p v-if="ex.reason_for_leaving" style="margin: 4px 0 0; font-size: 12.5px; color: #6c7589">{{ ex.reason_for_leaving }}</p>
                                        </div>
                                        <button v-if="can('hr.manage')" class="secondary icon-only danger-button" @click="deleteExperience(ex.id)"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Tab 4: Documents Vault -->
                <section v-if="activeTab === 'documents'" class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Employee Documents Vault</h2>
                            <p class="hrd-card__sub">Upload contracts, CNIC scans, degrees, and expiry-monitored HR records</p>
                        </div>
                    </div>
                    <div class="hrd-card__body">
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
                                <div class="field"><label>Title *</label><input v-model="docForm.title" required placeholder="Signed Employment Agreement" /></div>
                                <div class="field"><label>File (PDF/Image/DOC, max 5MB) *</label><input ref="docFileInput" type="file" required @change="onDocFileChange" /></div>
                                <div class="field"><label>Issued Date</label><input v-model="docForm.issued_date" type="date" /></div>
                                <div class="field"><label>Expiry Date (triggers auto-alert)</label><input v-model="docForm.expiry_date" type="date" /></div>
                                <div class="field" style="display: flex; align-items: flex-end">
                                    <button type="submit" :disabled="busy" class="hrd-btn-primary"><AppIcon name="upload" :size="14" /> Upload</button>
                                </div>
                            </div>
                        </form>
                        <div v-if="!emp.documents?.length" class="empty-state">No documents uploaded yet.</div>
                        <table v-else>
                            <thead><tr><th>Type</th><th>Title &amp; File</th><th>Issued</th><th>Expiry</th><th>Uploaded By</th><th class="number">Actions</th></tr></thead>
                            <tbody>
                                <tr v-for="doc in emp.documents" :key="doc.id">
                                    <td><span class="status info">{{ doc.document_type }}</span></td>
                                    <td><strong>{{ doc.title }}</strong><small>{{ doc.original_filename }}</small></td>
                                    <td>{{ fmtDate(doc.issued_date) }}</td>
                                    <td>{{ fmtDate(doc.expiry_date) }}</td>
                                    <td>{{ doc.uploader?.name || 'System' }}</td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <a v-if="doc.file_url" :href="doc.file_url" target="_blank" class="hrd-btn-ghost" style="padding: 4px 9px; font-size: 12px">View</a>
                                            <button v-if="can('hr.manage')" class="secondary icon-only danger-button" @click="deleteDocument(doc.id)"><AppIcon name="trash" :size="13" /></button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Tab 5: Salary & Loans -->
                <div v-if="activeTab === 'financials'" style="display: grid; gap: 16px">
                    <div class="ep-salary-tiles" style="margin-bottom: 0">
                        <div class="ep-sal-tile indigo"><span>Current Base</span><strong>{{ fmtMoney(emp.base_salary_minor) }}</strong></div>
                        <div class="ep-sal-tile red"><span>Outstanding Loans</span><strong>{{ fmtMoney(activeLoanBalanceMinor) }}</strong></div>
                        <div class="ep-sal-tile"><span>Payroll Runs</span><strong>{{ emp.payroll_items?.length || 0 }}</strong></div>
                        <div class="ep-sal-tile green"><span>Latest Net Pay</span><strong>{{ latestPayrollItem ? fmtMoney(latestPayrollItem.net_salary_minor) : '—' }}</strong></div>
                    </div>

                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div><h2 class="hrd-card__title">Salary History</h2><p class="hrd-card__sub">Monthly gross, deductions, and net payable</p></div>
                        </div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div v-if="!emp.payroll_items?.length" class="empty-state">No payroll slips posted yet.</div>
                            <table v-else>
                                <thead><tr><th>Run #</th><th>Period</th><th class="number">Gross</th><th class="number">Loan Ded.</th><th class="number">Other Ded.</th><th class="number">Net Payable</th></tr></thead>
                                <tbody>
                                    <tr v-for="pi in emp.payroll_items" :key="pi.id">
                                        <td><strong>{{ pi.payroll_run?.run_number || `#${pi.payroll_run_id}` }}</strong></td>
                                        <td>{{ pi.payroll_run ? `${pi.payroll_run.year}-${String(pi.payroll_run.month).padStart(2, '0')}` : '—' }}</td>
                                        <td class="number">{{ fmtMoney(pi.gross_salary_minor) }}</td>
                                        <td class="number" style="color: #dc2626">{{ fmtMoney(pi.loan_deduction_minor) }}</td>
                                        <td class="number" style="color: #dc2626">{{ fmtMoney(pi.other_deductions_minor) }}</td>
                                        <td class="number"><strong>{{ fmtMoney(pi.net_salary_minor) }}</strong></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div><h2 class="hrd-card__title">Employee Loans &amp; Advances</h2><p class="hrd-card__sub">Disbursed principal and remaining recovery balance</p></div>
                        </div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div v-if="!emp.loans?.length" class="empty-state">No loans recorded for this employee.</div>
                            <table v-else>
                                <thead><tr><th>Loan #</th><th>Disbursed</th><th class="number">Principal</th><th class="number">Installment</th><th class="number">Balance</th><th>Status</th></tr></thead>
                                <tbody>
                                    <tr v-for="ln in emp.loans" :key="ln.id">
                                        <td><strong>{{ ln.loan_number }}</strong></td>
                                        <td>{{ fmtDate(ln.disbursed_date) }}</td>
                                        <td class="number">{{ fmtMoney(ln.principal_minor) }}</td>
                                        <td class="number">{{ fmtMoney(ln.monthly_installment_minor) }}</td>
                                        <td class="number"><strong>{{ fmtMoney(ln.balance_minor) }}</strong></td>
                                        <td><span class="status" :class="ln.status === 'CLOSED' ? 'success' : 'info'">{{ ln.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Tab: Attendance & Active Roster -->
                <div v-if="activeTab === 'attendance'" style="display: grid; gap: 16px">
                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div>
                                <h2 class="hrd-card__title">Active Shift Roster</h2>
                                <p class="hrd-card__sub">
                                    {{ emp.active_roster_enrollment?.roster ? `${emp.active_roster_enrollment.roster.name} (${emp.active_roster_enrollment.roster.code})` : 'Using default employee shift (not enrolled in a custom roster)' }}
                                </p>
                            </div>
                            <RouterLink to="/hr/rosters" class="hrd-btn-ghost" style="padding: 5px 10px; font-size: 12.5px">Manage Rosters →</RouterLink>
                        </div>
                        <div v-if="emp.active_roster_enrollment?.roster?.weekly_schedule" class="hrd-card__body">
                            <div style="display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 8px; text-align: center">
                                <div v-for="day in ['mon','tue','wed','thu','fri','sat','sun']" :key="day" class="hr-info-item" style="padding: 8px">
                                    <span>{{ day.toUpperCase() }}</span>
                                    <div style="margin-top: 5px">
                                        <span class="roster-day-badge" :class="emp.active_roster_enrollment.roster.weekly_schedule[day]?.off ? 'roster-day-off' : 'roster-day-on'">
                                            {{ emp.active_roster_enrollment.roster.weekly_schedule[day]?.off ? 'Off' : `${emp.active_roster_enrollment.roster.weekly_schedule[day]?.start}–${emp.active_roster_enrollment.roster.weekly_schedule[day]?.end}` }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div><h2 class="hrd-card__title">Recent Attendance Log (Last 30 Days)</h2><p class="hrd-card__sub">Check-in/out times, late minutes, grace used, and overtime</p></div>
                        </div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div v-if="!emp.attendance_records?.length" class="empty-state">No attendance records recorded yet.</div>
                            <table v-else>
                                <thead><tr><th>Date</th><th>Schedule</th><th>Check In / Out</th><th>Late / OT</th><th>Status</th></tr></thead>
                                <tbody>
                                    <tr v-for="ar in emp.attendance_records" :key="ar.id">
                                        <td><strong>{{ fmtDate(ar.attendance_date) }}</strong></td>
                                        <td>{{ ar.scheduled_in ? `${ar.scheduled_in} – ${ar.scheduled_out}` : 'Off / Holiday' }}</td>
                                        <td>
                                            <span class="att-time-pill" :class="ar.check_in ? 'in' : 'empty'">{{ ar.check_in ? String(ar.check_in).slice(11, 16) : '--:--' }}</span>
                                            <span style="margin: 0 4px">/</span>
                                            <span class="att-time-pill" :class="ar.check_out ? 'out' : 'empty'">{{ ar.check_out ? String(ar.check_out).slice(11, 16) : '--:--' }}</span>
                                        </td>
                                        <td>
                                            <span v-if="ar.late_minutes" style="color: #d97706; font-weight: 700">Late {{ ar.late_minutes }}m </span>
                                            <span v-if="ar.overtime_minutes" style="color: #5b52e5; font-weight: 700">OT {{ ar.overtime_minutes }}m ({{ ar.overtime_status }})</span>
                                            <span v-if="!ar.late_minutes && !ar.overtime_minutes" style="color: #6c7589">—</span>
                                        </td>
                                        <td><span class="status" :class="ar.status === 'P' ? 'success' : ar.status === 'A' ? 'danger' : ar.status === 'L' ? 'warning' : 'info'">{{ ar.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Tab: Leaves & Balances -->
                <div v-if="activeTab === 'leaves'" style="display: grid; gap: 16px">
                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div><h2 class="hrd-card__title">Current Year Leave Balances</h2><p class="hrd-card__sub">Allocated, carry-forward, used, pending &amp; remaining days</p></div>
                            <RouterLink to="/hr/leaves" class="hrd-btn-ghost" style="padding: 5px 10px; font-size: 12.5px">Open Leaves →</RouterLink>
                        </div>
                        <div class="hrd-card__body">
                            <div v-if="!emp.leave_balances?.length" class="empty-state">No leave balances allocated yet.</div>
                            <div v-else class="ep-salary-tiles" style="margin-bottom: 0">
                                <div v-for="lb in emp.leave_balances" :key="lb.id" class="ep-sal-tile">
                                    <span>{{ lb.leave_type?.name }} ({{ lb.leave_type?.code }})</span>
                                    <strong style="color: #16a34a">{{ lb.remaining_days }}d left</strong>
                                    <small style="color: #6c7589">Alloc {{ lb.allocated_days }} · Used {{ lb.used_days }} · Pend {{ lb.pending_days }}</small>
                                </div>
                            </div>
                        </div>
                    </section>
                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head"><div><h2 class="hrd-card__title">Leave History</h2><p class="hrd-card__sub">Recent applications and approval status</p></div></div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div v-if="!emp.leave_requests?.length" class="empty-state">No leave applications on record.</div>
                            <table v-else>
                                <thead><tr><th>Ref #</th><th>Type</th><th>Dates</th><th>Days</th><th>Status</th></tr></thead>
                                <tbody>
                                    <tr v-for="lr in emp.leave_requests" :key="lr.id">
                                        <td><strong>{{ lr.request_number }}</strong></td>
                                        <td>{{ lr.leave_type?.name }}</td>
                                        <td>{{ fmtDate(lr.from_date) }} → {{ fmtDate(lr.to_date) }}</td>
                                        <td>{{ lr.total_days }}d</td>
                                        <td><span class="status" :class="lr.status === 'APPROVED' ? 'success' : lr.status === 'PENDING' ? 'warning' : lr.status === 'HOD_APPROVED' ? 'info' : 'danger'">{{ lr.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>

                <!-- Tab: Warnings & Performance Appraisals -->
                <div v-if="activeTab === 'discipline'" style="display: grid; gap: 16px">
                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div>
                                <h2 class="hrd-card__title">Performance Appraisal Scorecards</h2>
                                <p class="hrd-card__sub">Weighted KPI evaluations, overall grades, and HR recommendations</p>
                            </div>
                            <RouterLink to="/hr/evaluations" class="hrd-btn-ghost" style="padding: 6px 12px">Manage Appraisals →</RouterLink>
                        </div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div v-if="!emp.performance_evaluations?.length" class="empty-state">No performance evaluations recorded for this employee.</div>
                            <div v-else class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Ref #</th>
                                            <th>Cycle &amp; Type</th>
                                            <th>Reviewer</th>
                                            <th>Score</th>
                                            <th>Grade</th>
                                            <th>Status</th>
                                            <th class="number">PDF</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="ev in emp.performance_evaluations" :key="ev.id">
                                            <td><strong>{{ ev.evaluation_number }}</strong><small>{{ fmtDate(ev.evaluation_date) }}</small></td>
                                            <td><strong>{{ ev.cycle_label }}</strong><small>{{ ev.review_type }}</small></td>
                                            <td>{{ ev.reviewer?.name || 'HR Committee' }}</td>
                                            <td><strong>{{ Number(ev.overall_score_percent || 0).toFixed(1) }}%</strong></td>
                                            <td>
                                                <span
                                                    class="status"
                                                    :class="ev.grade === 'OUTSTANDING' || ev.grade === 'EXCEEDS_EXPECTATIONS' ? 'success' : ev.grade === 'MEETS_EXPECTATIONS' ? 'info' : 'warning'"
                                                >
                                                    {{ String(ev.grade || '').replaceAll('_', ' ') }}
                                                </span>
                                            </td>
                                            <td><span class="status" :class="ev.status === 'ACKNOWLEDGED' ? 'success' : 'info'">{{ ev.status }}</span></td>
                                            <td class="number">
                                                <button type="button" class="hrd-btn-ghost" style="padding: 4px 10px" @click="openEvaluationPdf(ev.id)">
                                                    <AppIcon name="print" :size="13" /> Scorecard
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div>
                                <h2 class="hrd-card__title">Disciplinary Warnings</h2>
                                <p class="hrd-card__sub">Issued warning letters, progressive stage, fines, and acknowledgement status</p>
                            </div>
                            <RouterLink to="/hr/warnings" class="hrd-btn-ghost" style="padding: 6px 12px">Manage Warnings →</RouterLink>
                        </div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div v-if="!emp.warnings?.length" class="empty-state">Clean disciplinary record — no warnings issued.</div>
                            <div v-else class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Warning #</th>
                                            <th>Stage</th>
                                            <th>Subject &amp; Reason</th>
                                            <th>Issue Date</th>
                                            <th class="number">Fine</th>
                                            <th>Status</th>
                                            <th class="number">PDF</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="w in emp.warnings" :key="w.id">
                                            <td><strong>{{ w.warning_number }}</strong></td>
                                            <td>
                                                <span class="status" :class="w.warning_level === 'FINAL_TERMINATION' ? 'danger' : w.warning_level === 'SECOND' ? 'info' : 'warning'">
                                                    {{ String(w.warning_level || '').replaceAll('_', ' ') }}
                                                </span>
                                            </td>
                                            <td><strong>{{ w.subject }}</strong><small>{{ w.warning_reason?.name || 'General' }}</small></td>
                                            <td>{{ fmtDate(w.issue_date) }}</td>
                                            <td class="number">{{ w.fine_minor > 0 ? fmtMoney(w.fine_minor) : 'None' }}</td>
                                            <td><span class="status" :class="w.status === 'ACKNOWLEDGED' ? 'success' : w.status === 'REVOKED' ? 'neutral' : 'warning'">{{ w.status }}</span></td>
                                            <td class="number">
                                                <button type="button" class="hrd-btn-ghost" style="padding: 4px 10px" @click="openWarningPdf(w.id)">
                                                    <AppIcon name="print" :size="13" /> Letter
                                                </button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- Tab 6: Lifecycle Timeline -->
                <div v-if="activeTab === 'audit'" style="display: grid; gap: 16px">
                    <section v-if="emp.final_settlements?.length" class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div>
                                <h2 class="hrd-card__title">Exit Clearance &amp; Final Settlement</h2>
                                <p class="hrd-card__sub">Separation settlement, multi-department clearance gates, and relieving certificates</p>
                            </div>
                            <RouterLink to="/hr/final-settlements" class="hrd-btn-ghost" style="padding: 6px 12px">Open Settlements →</RouterLink>
                        </div>
                        <div class="hrd-card__body hrd-card__body--flush">
                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Ref #</th>
                                            <th>Exit &amp; LWD</th>
                                            <th>Clearances</th>
                                            <th class="number">Net Payable</th>
                                            <th>Status</th>
                                            <th class="number">PDFs</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="fs in emp.final_settlements" :key="fs.id">
                                            <td><strong>{{ fs.settlement_number }}</strong></td>
                                            <td><strong>{{ fs.exit_type }}</strong><small>LWD: {{ fmtDate(fs.last_working_date) }}</small></td>
                                            <td>
                                                <div style="display: flex; flex-wrap: wrap; gap: 4px">
                                                    <span
                                                        v-for="clr in fs.clearances || []"
                                                        :key="clr.id"
                                                        class="status"
                                                        :class="clr.status === 'CLEARED' ? 'success' : clr.status === 'WAIVED' ? 'info' : 'warning'"
                                                    >
                                                        {{ clr.department_code }}
                                                    </span>
                                                </div>
                                            </td>
                                            <td class="number"><strong>{{ fmtMoney(fs.net_payable_minor) }}</strong></td>
                                            <td><span class="status" :class="fs.status === 'PAID' ? 'success' : fs.status === 'APPROVED' ? 'info' : 'warning'">{{ fs.status }}</span></td>
                                            <td class="number">
                                                <div class="row-actions" style="justify-content: flex-end">
                                                    <button type="button" class="hrd-btn-ghost" style="padding: 4px 9px" @click="openSettlementPdf(fs.id, 'statement')">
                                                        Statement
                                                    </button>
                                                    <button
                                                        v-if="fs.status === 'APPROVED' || fs.status === 'PAID'"
                                                        type="button"
                                                        class="hrd-btn-ghost"
                                                        style="padding: 4px 9px"
                                                        @click="openSettlementPdf(fs.id, 'experience')"
                                                    >
                                                        Exp. Cert
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </section>

                    <section class="hrd-card" style="margin-bottom: 0">
                        <div class="hrd-card__head">
                            <div>
                                <h2 class="hrd-card__title">Employment Lifecycle Audit Timeline</h2>
                                <p class="hrd-card__sub">Chronological record of onboarding, probation confirmations, suspensions, and exits</p>
                            </div>
                        </div>
                        <div class="hrd-card__body">
                            <div v-if="!emp.status_logs?.length" class="empty-state">No status history recorded.</div>
                            <div v-else class="hr-timeline">
                                <div v-for="log in emp.status_logs" :key="log.id" class="hr-timeline-item">
                                    <div style="background: var(--hr-surface-alt); border: 1px solid var(--hr-border); border-radius: 10px; padding: 11px 14px">
                                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap">
                                            <span class="status" :class="statusBadge(log.to_status)">{{ log.from_status ? `${log.from_status} → ${log.to_status}` : log.to_status }}</span>
                                            <strong style="font-size: 12px">{{ fmtDate(log.effective_date) }}</strong>
                                            <small style="color: var(--hr-muted)">by {{ log.actor?.name || 'System' }}</small>
                                        </div>
                                        <p style="margin: 6px 0 0; font-size: 13px; color: var(--hr-text)">{{ log.reason || 'Status updated' }}</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>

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
                        <button type="button" class="hrd-btn-ghost" @click="showStatusModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">{{ busy ? 'Updating...' : 'Confirm Status Change' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
