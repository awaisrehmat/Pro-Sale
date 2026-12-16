<script setup>
import { onMounted, ref } from 'vue';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';

const loading = ref(true);
const error = ref('');
const emp = ref(null);

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');

async function openMyPayslip(item) {
    try {
        const res = await api.get(`/hr/me/payslips/${item.id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open payslip PDF.';
    }
}

onMounted(async () => {
    try {
        const res = await api.get('/hr/me');
        emp.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Your user account is not linked to an employee profile yet.';
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <div>
        <div class="page-head">
            <div>
                <span class="eyebrow">Employee Self-Service</span>
                <h1>My HR Portal</h1>
                <p class="page-subtitle">Your employment record, shift schedule, documents, loans, and payslip history.</p>
            </div>
        </div>

        <div v-if="loading" class="dashboard-loading panel">
            <span class="spinner dark"></span>
            <span>Loading your employee profile...</span>
        </div>

        <div v-else-if="error" class="panel empty-state">
            <strong>{{ error }}</strong>
            <span>Ask your HR administrator to link your user login to your employee record.</span>
        </div>

        <template v-else-if="emp">
            <section class="hr-profile-banner">
                <div class="hr-profile-identity">
                    <div class="hr-avatar lg">
                        <img v-if="emp.photo_url" :src="emp.photo_url" :alt="emp.name" />
                        <template v-else>{{ emp.name.slice(0, 2).toUpperCase() }}</template>
                    </div>
                    <div>
                        <span class="eyebrow" style="color: #7dd3fc">{{ emp.employee_code }} · {{ emp.status }}</span>
                        <h1>{{ emp.name }}</h1>
                        <p>{{ emp.designation_ref?.title || emp.designation }} · {{ emp.department?.name || 'General' }} · {{ emp.location?.name || '' }}</p>
                        <div class="hr-profile-badges">
                            <span v-if="emp.shift">Shift: {{ emp.shift.name }} ({{ emp.shift.start_time }}–{{ emp.shift.end_time }})</span>
                            <span v-if="emp.reporting_manager">Reports to: {{ emp.reporting_manager.name }}</span>
                            <span>Joined: {{ fmtDate(emp.joining_date) }}</span>
                        </div>
                    </div>
                </div>
            </section>

            <section class="hr-grid-2">
                <div class="panel table-panel">
                    <div class="panel-head">
                        <div>
                            <h2>My Payslips</h2>
                            <p>Monthly posted salary history</p>
                        </div>
                    </div>
                    <div v-if="!emp.payroll_items?.length" class="empty-state">No payroll slips available yet.</div>
                    <table v-else>
                        <thead><tr><th>Run</th><th>Period</th><th class="number">Gross</th><th class="number">Net Salary</th><th class="number">PDF</th></tr></thead>
                        <tbody>
                            <tr v-for="p in emp.payroll_items" :key="p.id">
                                <td><strong>{{ p.payroll_run?.run_number }}</strong></td>
                                <td>{{ p.payroll_run ? `${p.payroll_run.period_year}-${String(p.payroll_run.period_month).padStart(2, '0')}` : '—' }}</td>
                                <td class="number">{{ fmtMoney(p.gross_salary_minor) }}</td>
                                <td class="number"><strong>{{ fmtMoney(p.net_salary_minor) }}</strong></td>
                                <td class="number">
                                    <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 10px" @click="openMyPayslip(p)">
                                        <AppIcon name="print" :size="12" /> Slip
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="panel table-panel">
                    <div class="panel-head">
                        <div>
                            <h2>My Documents & Loans</h2>
                            <p>HR documents on file and active loan balances</p>
                        </div>
                    </div>
                    <div v-if="!emp.documents?.length && !emp.loans?.length" class="empty-state">No documents or loans on file.</div>
                    <table v-else>
                        <thead><tr><th>Category</th><th>Detail</th><th>Date / Status</th></tr></thead>
                        <tbody>
                            <tr v-for="doc in emp.documents" :key="'d' + doc.id">
                                <td><span class="status info">{{ doc.document_type }}</span></td>
                                <td><strong>{{ doc.title }}</strong><small>{{ doc.original_filename }}</small></td>
                                <td>
                                    <a v-if="doc.file_url" :href="doc.file_url" target="_blank" class="btn secondary with-icon" style="padding: 4px 8px; font-size: 10px">
                                        <AppIcon name="download" :size="12" /> Open
                                    </a>
                                </td>
                            </tr>
                            <tr v-for="ln in emp.loans" :key="'l' + ln.id">
                                <td><span class="status warning">LOAN</span></td>
                                <td><strong>{{ ln.loan_number }}</strong><small>Balance: {{ fmtMoney(ln.balance_minor) }}</small></td>
                                <td>{{ ln.status }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>
    </div>
</template>
