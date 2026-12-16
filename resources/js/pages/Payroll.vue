<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../services/api';
import { localDateString } from '../services/format';
import AppIcon from '../components/common/AppIcon.vue';
import PayrollFlowSteps from '../components/payroll/PayrollFlowSteps.vue';

const route = useRoute();
const router = useRouter();

const now = new Date();
const activeTab = ref('pipeline'); // pipeline | adjustments | loans
const activeStage = ref('gen'); // gen | hr | fin | dis | pending

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({ departments: [], employees_min: [] });

// Pipeline state
const pipeline = ref({ state: {}, runs: [], held_items: [] });
const selectedRun = ref(null);
const showGenerateModal = ref(false);
const genForm = reactive({
    period_year: now.getFullYear(),
    period_month: now.getMonth() + 1,
    posting_date: localDateString(),
    department_id: '',
    notes: '',
});

const showDistributeModal = ref(false);
const distributeTargetRun = ref(null);
const distForm = reactive({ payment_method: 'bank_transfer', payment_date: localDateString() });

const showHoldModal = ref(false);
const holdTargetItem = ref(null);
const holdReason = ref('');

const showReleaseModal = ref(false);
const releaseTargetItem = ref(null);
const releaseForm = reactive({ payment_method: 'bank_transfer', payment_date: localDateString(), reference: '' });

// Adjustments (Pay Components) state
const adjustments = ref({ data: [], current_page: 1, last_page: 1, total: 0 });
const adjFilter = reactive({ period_year: now.getFullYear(), period_month: now.getMonth() + 1, department_id: '', category: '' });
const showAdjModal = ref(false);
const adjDeptId = ref('');
const adjForm = reactive({
    employee_id: '',
    period_year: now.getFullYear(),
    period_month: now.getMonth() + 1,
    category: 'ALLOWANCE',
    direction: 'EARNING',
    title: '',
    amount: 0,
    is_recurring: false,
    is_taxable: true,
    notes: '',
});

// Employee Loans state
const loans = ref({ data: [], current_page: 1, last_page: 1, total: 0 });
const showLoanModal = ref(false);
const loanDeptId = ref('');
const loanForm = reactive({
    employee_id: '',
    disbursed_date: localDateString(),
    principal: 50000,
    installment: 5000,
    payment_method: 'bank_transfer',
    notes: '',
});

// Cascading dropdowns: Department -> Employee
const adjEmployees = computed(() =>
    adjDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(adjDeptId.value))
        : lookups.value.employees_min
);
const loanEmployees = computed(() =>
    loanDeptId.value
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(loanDeptId.value))
        : lookups.value.employees_min
);

const stageCounts = computed(() => {
    const runs = pipeline.value.runs || [];
    return {
        gen: runs.filter((r) => r.stage === 'GENERATED').length,
        hr: runs.filter((r) => r.stage === 'HR_APPROVED').length,
        fin: runs.filter((r) => r.stage === 'FINANCE_APPROVED' && r.status === 'POSTED').length,
        dis: runs.filter((r) => r.stage === 'DISTRIBUTED' || r.status === 'PAID').length,
        pending: (pipeline.value.held_items || []).length,
    };
});

const filteredStageRuns = computed(() => {
    const runs = pipeline.value.runs || [];
    if (activeStage.value === 'gen') return runs.filter((r) => r.stage === 'GENERATED');
    if (activeStage.value === 'hr') return runs.filter((r) => ['GENERATED', 'HR_APPROVED'].includes(r.stage));
    if (activeStage.value === 'fin') return runs.filter((r) => ['HR_APPROVED', 'FINANCE_APPROVED'].includes(r.stage));
    if (activeStage.value === 'dis') return runs.filter((r) => ['FINANCE_APPROVED', 'DISTRIBUTED'].includes(r.stage) || r.status === 'PAID');
    return runs;
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtShort = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });
const fmtMonth = (y, m) => dateLabel(y, m);
function dateLabel(y, m) {
    if (!y || !m) return '—';
    return new Date(y, m - 1, 1).toLocaleDateString(undefined, { month: 'short', year: 'numeric' });
}

const stageBadge = (stage) => {
    if (stage === 'DISTRIBUTED') return 'success';
    if (stage === 'FINANCE_APPROVED') return 'info';
    if (stage === 'HR_APPROVED') return 'warning';
    if (stage === 'REVERSED') return 'danger';
    return 'neutral';
};

function onCategoryChange() {
    const deductions = ['FINE', 'DUES', 'TAX_HOLDING', 'OTHER_DEDUCTION'];
    adjForm.direction = deductions.includes(adjForm.category) ? 'DEDUCTION' : 'EARNING';
    adjForm.is_taxable = adjForm.direction === 'EARNING' && !['FUEL', 'WELFARE'].includes(adjForm.category);
}

async function loadLookups() {
    const res = await api.get('/hr/settings/overview');
    lookups.value = res.data.data;
}

async function loadPipeline() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/payroll/pipeline');
        pipeline.value = res.data.data;
        if (selectedRun.value) {
            const refreshed = (pipeline.value.runs || []).find((r) => r.id === selectedRun.value.id);
            if (refreshed) await inspectRun(refreshed.id);
            else selectedRun.value = null;
        } else if (pipeline.value.runs?.length) {
            await inspectRun(pipeline.value.runs[0].id);
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load payroll pipeline.';
    } finally {
        loading.value = false;
    }
}

async function inspectRun(runId) {
    try {
        const res = await api.get(`/payroll/runs/${runId}`);
        selectedRun.value = res.data.data;
    } catch {}
}

async function loadAdjustments() {
    loading.value = true;
    error.value = '';
    try {
        const params = { ...adjFilter };
        Object.keys(params).forEach((k) => {
            if (!params[k]) delete params[k];
        });
        const res = await api.get('/payroll/adjustments', { params });
        adjustments.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load pay components.';
    } finally {
        loading.value = false;
    }
}

async function loadLoans() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/employee-loans?per_page=50');
        loans.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load employee loans.';
    } finally {
        loading.value = false;
    }
}

function switchTab(tab, syncUrl = true) {
    activeTab.value = tab;
    error.value = '';
    if (syncUrl) {
        router.replace({ path: '/payroll', query: tab === 'pipeline' ? {} : { tab } });
    }
    if (tab === 'pipeline') loadPipeline();
    else if (tab === 'adjustments') loadAdjustments();
    else if (tab === 'loans') loadLoans();
}

function selectStage(stage) {
    activeStage.value = stage;
    router.replace({ path: '/payroll', query: { stage } });
}

async function runApi(fn, after = 'pipeline') {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await fn();
        if (res?.data?.message) success.value = res.data.message;
        if (after === 'pipeline') await loadPipeline();
        else if (after === 'adjustments') await loadAdjustments();
        else if (after === 'loans') await loadLoans();
        return res;
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Operation failed.';
        return null;
    } finally {
        busy.value = false;
    }
}

async function submitGenerate() {
    const payload = { ...genForm, department_id: genForm.department_id || null };
    const res = await runApi(() => api.post('/payroll/runs/generate', payload), 'pipeline');
    if (res) {
        showGenerateModal.value = false;
        activeStage.value = 'hr';
        if (res.data.data?.id) await inspectRun(res.data.data.id);
    }
}

const approveHr = (run) => runApi(() => api.post(`/payroll/runs/${run.id}/hr-approve`), 'pipeline').then((r) => r && (activeStage.value = 'fin'));
const approveFinance = (run) => {
    if (!confirm(`Finance-approve ${run.run_number}? This posts the immutable GL payroll accrual and deducts active employee loans.`)) return;
    runApi(() => api.post(`/payroll/runs/${run.id}/finance-approve`), 'pipeline').then((r) => r && (activeStage.value = 'dis'));
};

function openDistribute(run) {
    distributeTargetRun.value = run;
    distForm.payment_date = localDateString();
    showDistributeModal.value = true;
}

async function submitDistribute() {
    if (!distributeTargetRun.value) return;
    const res = await runApi(() => api.post(`/payroll/runs/${distributeTargetRun.value.id}/distribute`, distForm), 'pipeline');
    if (res) showDistributeModal.value = false;
}

async function deleteDraft(run) {
    if (!confirm(`Delete draft payroll run ${run.run_number}?`)) return;
    selectedRun.value = null;
    await runApi(() => api.delete(`/payroll/runs/${run.id}`), 'pipeline');
}

async function reversePostedRun(run) {
    const reason = prompt(`Enter reversal reason for ${run.run_number} (posts equal-and-opposite GL mirror entry):`);
    if (!reason) return;
    await runApi(() => api.post(`/payroll-runs/${run.id}/reverse`, { reason }), 'pipeline');
}

function openHold(item) {
    if (item.payout_status === 'HELD') {
        runApi(() => api.post(`/payroll/items/${item.id}/hold`, { hold: false }), 'pipeline');
        return;
    }
    holdTargetItem.value = item;
    holdReason.value = '';
    showHoldModal.value = true;
}

async function submitHold() {
    if (!holdTargetItem.value) return;
    const res = await runApi(() => api.post(`/payroll/items/${holdTargetItem.value.id}/hold`, { hold: true, reason: holdReason.value }), 'pipeline');
    if (res) showHoldModal.value = false;
}

function openRelease(item) {
    releaseTargetItem.value = item;
    releaseForm.payment_date = localDateString();
    releaseForm.reference = '';
    showReleaseModal.value = true;
}

async function submitRelease() {
    if (!releaseTargetItem.value) return;
    const res = await runApi(() => api.post(`/payroll/items/${releaseTargetItem.value.id}/release`, releaseForm), 'pipeline');
    if (res) showReleaseModal.value = false;
}

async function openPayslip(item) {
    try {
        const res = await api.get(`/payroll/items/${item.id}/payslip/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open payslip PDF.';
    }
}

async function downloadBankAdvice(run) {
    try {
        const res = await api.get(`/payroll/runs/${run.id}/bank-advice`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'text/csv;charset=utf-8;' }));
        const a = document.createElement('a');
        a.href = url;
        a.download = `bank-advice-${run.run_number}.csv`;
        a.click();
        URL.revokeObjectURL(url);
    } catch {
        error.value = 'Unable to export bank advice CSV.';
    }
}

async function submitAdjustment() {
    const res = await runApi(() => api.post('/payroll/adjustments', adjForm), 'adjustments');
    if (res) {
        showAdjModal.value = false;
        adjForm.title = '';
        adjForm.amount = 0;
        adjForm.notes = '';
    }
}

const deleteAdjustment = (adj) => {
    if (!confirm(`Remove "${adj.title}"?`)) return;
    runApi(() => api.delete(`/payroll/adjustments/${adj.id}`), 'adjustments');
};

async function submitLoan() {
    const res = await runApi(() => api.post('/employee-loans', loanForm), 'loans');
    if (res) {
        showLoanModal.value = false;
        loanForm.notes = '';
    }
}

async function reverseLoan(loan) {
    const reason = prompt(`Enter reversal reason for loan ${loan.loan_number}:`);
    if (!reason) return;
    await runApi(() => api.post(`/employee-loans/${loan.id}/reverse`, { reason }), 'loans');
}

watch(
    () => [route.query.tab, route.query.stage],
    ([tab, stage]) => {
        if (stage && ['gen', 'hr', 'fin', 'dis', 'pending'].includes(String(stage))) {
            activeStage.value = String(stage);
            if (activeTab.value !== 'pipeline') switchTab('pipeline', false);
        }
        const target = ['adjustments', 'loans'].includes(String(tab || '')) ? String(tab) : 'pipeline';
        if (target !== activeTab.value) switchTab(target, false);
    }
);

onMounted(async () => {
    await loadLookups();
    if (route.query.stage && ['gen', 'hr', 'fin', 'dis', 'pending'].includes(String(route.query.stage))) {
        activeStage.value = String(route.query.stage);
    }
    const initTab = ['adjustments', 'loans'].includes(String(route.query.tab || '')) ? String(route.query.tab) : 'pipeline';
    switchTab(initTab, false);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="payment" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Enterprise Payroll Management</h1>
                    <p class="hrd-toolbar__sub">5-stage approval pipeline, FBR progressive tax engine, allowances &amp; bonuses, loan recovery, bank advice &amp; GL posting</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/payroll/dashboard" class="hrd-btn-ghost"><AppIcon name="dashboard" :size="14" /> Payroll Dashboard</RouterLink>
                <RouterLink to="/payroll/salaries" class="hrd-btn-ghost"><AppIcon name="customer" :size="14" /> Employee Salaries</RouterLink>
                <button v-if="activeTab === 'adjustments'" type="button" class="hrd-btn-primary" @click="showAdjModal = true"><AppIcon name="plus" :size="14" /> Add Pay Component</button>
                <button v-else-if="activeTab === 'loans'" type="button" class="hrd-btn-primary" @click="showLoanModal = true"><AppIcon name="plus" :size="14" /> Disburse Loan (GL)</button>
                <button v-else type="button" class="hrd-btn-primary" @click="showGenerateModal = true"><AppIcon name="plus" :size="15" /> Generate Monthly Payroll</button>
            </div>
        </section>

        <!-- Top Pill Switcher -->
        <div class="ep-pills">
            <button :class="{ active: activeTab === 'pipeline' }" @click="switchTab('pipeline')">
                <AppIcon name="payment" :size="14" /> 5-Stage Salary Pipeline
            </button>
            <button :class="{ active: activeTab === 'adjustments' }" @click="switchTab('adjustments')">
                <AppIcon name="award" :size="14" /> Allowances, Fuel, Bonuses &amp; Deductions
            </button>
            <button :class="{ active: activeTab === 'loans' }" @click="switchTab('loans')">
                <AppIcon name="ledger" :size="14" /> Employee Loans &amp; Advances
            </button>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- ==================== TAB 1: 5-STAGE PIPELINE ==================== -->
        <template v-if="activeTab === 'pipeline'">
            <PayrollFlowSteps :active="activeStage" :state="pipeline.state" :counts="stageCounts" @select="selectStage" />

            <!-- Step 5: Pending / Held Salaries View -->
            <section v-if="activeStage === 'pending'" class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="alert" :size="16" /> Step 5: Pending &amp; Held Salaries Queue</h2>
                        <p class="hrd-card__sub">Release deferred employee salaries individually with an atomic GL bank/cash payout</p>
                    </div>
                    <span class="status warning">{{ pipeline.held_items.length }} held</span>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <table>
                        <thead><tr><th>Employee</th><th>Payroll Run</th><th>Hold Reason</th><th class="number">Net Held</th><th class="number">Actions</th></tr></thead>
                        <tbody>
                            <tr v-if="!pipeline.held_items.length">
                                <td colspan="5" class="empty-state"><strong>No salaries on hold</strong><span>You can place any employee's salary on hold before Step 4 Distribution.</span></td>
                            </tr>
                            <tr v-for="item in pipeline.held_items" :key="item.id">
                                <td><strong>{{ item.employee?.name }}</strong><small>{{ item.employee?.employee_code }} · {{ item.employee?.department?.name }}</small></td>
                                <td><strong>{{ item.payroll_run?.run_number }}</strong><small>{{ fmtMonth(item.payroll_run?.period_year, item.payroll_run?.period_month) }} ({{ item.payroll_run?.stage }})</small></td>
                                <td>{{ item.hold_reason || 'Held pending clearance' }}</td>
                                <td class="number"><strong>{{ fmtMoney(item.net_salary_minor) }}</strong></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 4px 9px; font-size: 12px" @click="openPayslip(item)">Payslip PDF</button>
                                        <button
                                            v-if="['POSTED', 'PAID'].includes(item.payroll_run?.status)"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 10px; font-size: 12px"
                                            :disabled="busy"
                                            @click="openRelease(item)"
                                        >
                                            Release &amp; Pay (GL)
                                        </button>
                                        <span v-else class="status neutral">Awaiting Finance GL</span>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Steps 1-4: Payroll Runs Table + Selected Run Detailed Salary Sheet -->
            <template v-else>
                <section class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Payroll Runs ({{ filteredStageRuns.length }} in current stage view · {{ pipeline.runs.length }} total)</h2>
                            <p class="hrd-card__sub">Click any run to inspect the full employee breakdown, payslips, and stage actions</p>
                        </div>
                        <button type="button" class="hrd-btn-primary" @click="showGenerateModal = true">
                            <AppIcon name="plus" :size="14" /> Generate Monthly Run
                        </button>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Run # &amp; Period</th>
                                        <th>Pipeline Stage</th>
                                        <th class="number">Gross Earned</th>
                                        <th class="number">Tax / EOBI / PF</th>
                                        <th class="number">Loan Ded.</th>
                                        <th class="number">Net Payable</th>
                                        <th class="number">Stage Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="!pipeline.runs.length">
                                        <td colspan="7" class="empty-state">
                                            <strong>No payroll runs created yet</strong>
                                            <span>Click "Generate Monthly Run" to compute salaries automatically from Attendance, Overtime, Pay Components, FBR Tax Slabs, and Loans.</span>
                                        </td>
                                    </tr>
                                    <tr
                                        v-for="run in (filteredStageRuns.length ? filteredStageRuns : pipeline.runs)"
                                        :key="run.id"
                                        class="hrd-row-click"
                                        :style="selectedRun?.id === run.id ? 'background: rgba(115,103,240,0.08)' : ''"
                                        @click="inspectRun(run.id)"
                                    >
                                        <td><strong>{{ run.run_number }}</strong><small>{{ fmtMonth(run.period_year, run.period_month) }} · {{ run.items?.length || 0 }} staff</small></td>
                                        <td>
                                            <span class="status" :class="stageBadge(run.stage)">{{ run.stage.replace('_', ' ') }}</span>
                                            <small v-if="run.gl_transaction_id">GL #{{ run.gl_transaction_id }} <span v-if="run.payment_gl_transaction_id">· Pay GL #{{ run.payment_gl_transaction_id }}</span></small>
                                        </td>
                                        <td class="number">{{ fmtShort(run.total_gross_minor) }}</td>
                                        <td class="number">{{ fmtShort((run.total_tax_minor || 0) + (run.total_eobi_minor || 0) + (run.total_pf_employee_minor || 0)) }}</td>
                                        <td class="number">{{ fmtShort(run.total_loan_deduction_minor) }}</td>
                                        <td class="number"><strong>{{ fmtShort(run.total_net_payable_minor) }}</strong></td>
                                        <td class="number" @click.stop>
                                            <div class="row-actions" style="justify-content: flex-end">
                                                <button v-if="run.stage === 'GENERATED'" type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" :disabled="busy" @click="approveHr(run)">HR Approve →</button>
                                                <button v-if="run.stage === 'HR_APPROVED'" type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" :disabled="busy" @click="approveFinance(run)">Finance Approve (GL) →</button>
                                                <button v-if="run.stage === 'FINANCE_APPROVED' && run.status === 'POSTED'" type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" :disabled="busy" @click="openDistribute(run)">Distribute (GL)</button>
                                                <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" title="Download Bank Transfer Advice CSV" @click="downloadBankAdvice(run)"><AppIcon name="download" :size="12" /> Bank CSV</button>
                                                <button v-if="['GENERATED', 'HR_APPROVED'].includes(run.stage)" type="button" class="secondary icon-only danger-button" title="Delete draft" @click="deleteDraft(run)"><AppIcon name="trash" :size="12" /></button>
                                                <button v-if="run.status === 'POSTED'" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" @click="reversePostedRun(run)">Reverse</button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- Selected Run Itemized Salary Sheet -->
                <section v-if="selectedRun" class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Salary Sheet Breakdown — {{ selectedRun.run_number }} ({{ fmtMonth(selectedRun.period_year, selectedRun.period_month) }})</h2>
                            <p class="hrd-card__sub">
                                Stage: <strong>{{ selectedRun.stage }}</strong>
                                <span v-if="selectedRun.hr_approver"> · HR: {{ selectedRun.hr_approver.name }}</span>
                                <span v-if="selectedRun.finance_approver"> · Finance: {{ selectedRun.finance_approver.name }}</span>
                                <span v-if="selectedRun.distributor"> · Distributed: {{ selectedRun.distributor.name }}</span>
                            </p>
                        </div>
                        <button type="button" class="hrd-btn-ghost" @click="downloadBankAdvice(selectedRun)">
                            <AppIcon name="download" :size="13" /> Export Bank Advice CSV
                        </button>
                    </div>
                    <div class="hrd-card__body">
                        <div class="ep-salary-tiles">
                            <div class="ep-sal-tile indigo"><span>Total Gross Earned</span><strong>{{ fmtMoney(selectedRun.total_gross_minor) }}</strong></div>
                            <div class="ep-sal-tile"><span>Allowances, Fuel &amp; OT</span><strong>{{ fmtMoney((selectedRun.total_allowances_minor || 0) + (selectedRun.total_overtime_minor || 0) + (selectedRun.total_bonuses_arrears_minor || 0)) }}</strong></div>
                            <div class="ep-sal-tile red"><span>Tax + EOBI + PF + Loans</span><strong>{{ fmtMoney((selectedRun.total_tax_minor || 0) + (selectedRun.total_eobi_minor || 0) + (selectedRun.total_pf_employee_minor || 0) + (selectedRun.total_loan_deduction_minor || 0) + (selectedRun.total_other_deductions_minor || 0)) }}</strong></div>
                            <div class="ep-sal-tile green"><span>Net Salary Payable</span><strong>{{ fmtMoney(selectedRun.total_net_payable_minor) }}</strong></div>
                        </div>

                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Employee</th>
                                        <th class="number">Base + Stipend</th>
                                        <th class="number">Allow. / Bonus / OT</th>
                                        <th class="number">Att. Ded.</th>
                                        <th class="number">FBR Tax</th>
                                        <th class="number">EOBI / PF / Other</th>
                                        <th class="number">Loan Ded.</th>
                                        <th class="number">Net Payable</th>
                                        <th>Payout</th>
                                        <th class="number">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="item in selectedRun.items" :key="item.id">
                                        <td>
                                            <strong>{{ item.employee?.name }}</strong>
                                            <small>{{ item.employee?.employee_code }} · {{ item.employee?.department?.name || '—' }} · {{ item.payment_mode }}</small>
                                        </td>
                                        <td class="number">{{ fmtShort((item.base_salary_minor || item.gross_salary_minor) + (item.stipend_minor || 0)) }}</td>
                                        <td class="number" style="color: #16a34a">
                                            +{{ fmtShort((item.allowances_minor || 0) + (item.fuel_welfare_minor || 0) + (item.bonus_arrears_minor || 0) + (item.overtime_pay_minor || 0)) }}
                                            <small v-if="item.overtime_minutes">OT {{ item.overtime_minutes }}m</small>
                                        </td>
                                        <td class="number" style="color: #dc2626">
                                            {{ item.attendance_deduction_minor ? '-' + fmtShort(item.attendance_deduction_minor) : '—' }}
                                            <small v-if="item.absent_days || item.late_days">{{ item.absent_days }}A / {{ item.late_days }}L</small>
                                        </td>
                                        <td class="number" style="color: #dc2626">{{ item.tax_deduction_minor ? '-' + fmtShort(item.tax_deduction_minor) : '—' }}</td>
                                        <td class="number" style="color: #dc2626">{{ (item.eobi_deduction_minor + item.pf_employee_minor + item.other_deductions_minor) ? '-' + fmtShort(item.eobi_deduction_minor + item.pf_employee_minor + item.other_deductions_minor) : '—' }}</td>
                                        <td class="number" style="color: #d97706">{{ item.loan_deduction_minor ? '-' + fmtShort(item.loan_deduction_minor) : '—' }}</td>
                                        <td class="number"><strong>{{ fmtMoney(item.net_salary_minor) }}</strong></td>
                                        <td>
                                            <span class="status" :class="item.payout_status === 'DISTRIBUTED' ? 'success' : item.payout_status === 'HELD' ? 'danger' : 'warning'">
                                                {{ item.payout_status }}
                                            </span>
                                            <small v-if="item.hold_reason">{{ item.hold_reason }}</small>
                                        </td>
                                        <td class="number">
                                            <div class="row-actions" style="justify-content: flex-end">
                                                <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openPayslip(item)">
                                                    <AppIcon name="print" :size="12" /> Slip
                                                </button>
                                                <button
                                                    v-if="item.payout_status !== 'DISTRIBUTED' && selectedRun.status !== 'REVERSED'"
                                                    type="button"
                                                    class="hrd-btn-ghost"
                                                    :class="item.payout_status === 'HELD' ? '' : 'danger-button'"
                                                    style="padding: 4px 8px; font-size: 12px"
                                                    @click="openHold(item)"
                                                >
                                                    {{ item.payout_status === 'HELD' ? 'Unhold' : 'Hold' }}
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </template>
        </template>

        <!-- ==================== TAB 2: PAY COMPONENTS ==================== -->
        <template v-if="activeTab === 'adjustments'">
            <section class="hr-filter-card">
                <div class="hr-filter-grid-5">
                    <div class="field"><label>Year</label><input v-model.number="adjFilter.period_year" type="number" /></div>
                    <div class="field"><label>Month</label><input v-model.number="adjFilter.period_month" type="number" min="1" max="12" /></div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="adjFilter.department_id" @change="loadAdjustments">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Category</label>
                        <select v-model="adjFilter.category" @change="loadAdjustments">
                            <option value="">All Categories</option>
                            <option value="ALLOWANCE">Allowance</option>
                            <option value="FUEL">Fuel Allowance</option>
                            <option value="WELFARE">Welfare / Medical</option>
                            <option value="BONUS">Bonus</option>
                            <option value="ARREARS">Arrears</option>
                            <option value="FINE">Fine / Penalty</option>
                            <option value="DUES">Other Dues</option>
                        </select>
                    </div>
                    <div class="field" style="display: flex; align-items: flex-end">
                        <button type="button" class="hrd-btn-primary" style="width: 100%; justify-content: center" @click="loadAdjustments">Filter</button>
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Monthly &amp; Recurring Pay Components</h2>
                        <p class="hrd-card__sub">Allowances, fuel, welfare, bonuses, arrears, and fines are automatically picked up during Step 1 Payroll Generation</p>
                    </div>
                    <button type="button" class="hrd-btn-primary" @click="showAdjModal = true"><AppIcon name="plus" :size="14" /> Add Component</button>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <table>
                        <thead><tr><th>Employee</th><th>Period</th><th>Category &amp; Title</th><th>Flags</th><th class="number">Amount</th><th>Status</th><th class="number">Action</th></tr></thead>
                        <tbody>
                            <tr v-if="!adjustments.data.length"><td colspan="7" class="empty-state">No pay components found for this period.</td></tr>
                            <tr v-for="a in adjustments.data" :key="a.id">
                                <td><strong>{{ a.employee?.name }}</strong><small>{{ a.employee?.employee_code }} · {{ a.employee?.department?.name }}</small></td>
                                <td>{{ fmtMonth(a.period_year, a.period_month) }}</td>
                                <td><strong>{{ a.title }}</strong><small>{{ a.category }} · {{ a.direction }}</small></td>
                                <td>
                                    <span v-if="a.is_recurring" class="status info" style="margin-right: 4px">Recurring</span>
                                    <span v-if="a.is_taxable" class="status neutral">Taxable</span>
                                </td>
                                <td class="number" :style="{ color: a.direction === 'EARNING' ? '#16a34a' : '#dc2626', fontWeight: 700 }">
                                    {{ a.direction === 'EARNING' ? '+' : '-' }}{{ fmtMoney(a.amount_minor) }}
                                </td>
                                <td><span class="status" :class="a.status === 'APPLIED' ? 'success' : 'info'">{{ a.status }}</span></td>
                                <td class="number">
                                    <button v-if="a.status !== 'APPLIED'" type="button" class="secondary icon-only danger-button" @click="deleteAdjustment(a)"><AppIcon name="trash" :size="13" /></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <!-- ==================== TAB 3: EMPLOYEE LOANS ==================== -->
        <section v-if="activeTab === 'loans'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Employee Loans &amp; Advances (GL Subledger)</h2>
                    <p class="hrd-card__sub">Disbursements post DR Employee Loans Receivable / CR Bank or Cash; installments auto-deduct in Payroll</p>
                </div>
                <button type="button" class="hrd-btn-primary" @click="showLoanModal = true"><AppIcon name="plus" :size="14" /> Disburse Loan</button>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <table>
                    <thead><tr><th>Loan #</th><th>Employee</th><th>Disbursed</th><th class="number">Principal</th><th class="number">Installment</th><th class="number">Remaining</th><th>Repayment</th><th>Status</th><th class="number">Actions</th></tr></thead>
                    <tbody>
                        <tr v-if="!loans.data.length"><td colspan="9" class="empty-state">No employee loans disbursed in this Fiscal Year.</td></tr>
                        <tr v-for="ln in loans.data" :key="ln.id">
                            <td><strong>{{ ln.loan_number }}</strong><small>{{ ln.payment_method }}</small></td>
                            <td><strong>{{ ln.employee?.name }}</strong><small>{{ ln.employee?.employee_code }} · {{ ln.employee?.department?.name }}</small></td>
                            <td>{{ String(ln.disbursed_date).slice(0, 10) }}</td>
                            <td class="number">{{ fmtMoney(ln.principal_minor) }}</td>
                            <td class="number">{{ fmtMoney(ln.installment_minor) }}</td>
                            <td class="number"><strong>{{ fmtMoney(ln.remaining_minor) }}</strong></td>
                            <td style="width: 120px">
                                <div class="hr-comp-track">
                                    <div class="hr-comp-fill high" :style="{ width: Math.round(((ln.principal_minor - ln.remaining_minor) / Math.max(1, ln.principal_minor)) * 100) + '%' }"></div>
                                </div>
                            </td>
                            <td><span class="status" :class="ln.status === 'SETTLED' ? 'success' : ln.status === 'REVERSED' ? 'danger' : 'info'">{{ ln.status }}</span></td>
                            <td class="number">
                                <button v-if="ln.status === 'ACTIVE' && ln.remaining_minor === ln.principal_minor" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" @click="reverseLoan(ln)">Reverse</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- ==================== MODALS ==================== -->
        <!-- Generate Monthly Payroll Modal -->
        <div v-if="showGenerateModal" class="modal-backdrop" @click.self="showGenerateModal = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar"><div><span class="eyebrow">Step 1 · Salary Engine</span><strong>Generate Monthly Payroll Run</strong></div><button class="secondary icon-only" @click="showGenerateModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitGenerate">
                    <p style="font-size: 13px; color: #6c7589; margin: 0 0 14px">
                        Automatically computes Basic + Stipend + Approved Allowances/Fuel/Bonuses + Approved Overtime − Attendance Deductions − FBR Progressive Tax − EOBI − PF − Active Loan Installments. No GL impact until Step 3 (Finance Approval).
                    </p>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Year *</label><input v-model.number="genForm.period_year" type="number" min="2020" max="2100" required /></div>
                        <div class="field"><label>Month *</label><input v-model.number="genForm.period_month" type="number" min="1" max="12" required /></div>
                        <div class="field"><label>Posting Date *</label><input v-model="genForm.posting_date" type="date" required /></div>
                        <div class="field">
                            <label>Department (optional)</label>
                            <select v-model="genForm.department_id">
                                <option value="">All Active Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Run Notes</label><input v-model="genForm.notes" placeholder="e.g. December 2026 Regular Monthly Payroll" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showGenerateModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">{{ busy ? 'Generating...' : 'Generate Draft Run' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Distribute Modal -->
        <div v-if="showDistributeModal" class="modal-backdrop" @click.self="showDistributeModal = false">
            <div class="detail-modal" style="max-width: 440px">
                <div class="modal-toolbar"><div><span class="eyebrow">Step 4 · Bank/Cash GL Payout</span><strong>Distribute {{ distributeTargetRun?.run_number }}</strong></div><button class="secondary icon-only" @click="showDistributeModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitDistribute">
                    <p style="font-size: 13px; color: #6c7589; margin: 0 0 12px">Disburses all non-held salaries and posts DR Net Salary Payable / CR Bank or Cash. Held salaries stay safely queued in Step 5.</p>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Payment Method *</label>
                        <select v-model="distForm.payment_method">
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="cash">Cash</option>
                        </select>
                    </div>
                    <div class="field" style="margin-bottom: 14px"><label>Payment Date *</label><input v-model="distForm.payment_date" type="date" required /></div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showDistributeModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Confirm Distribution (GL)</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Hold Salary Modal -->
        <div v-if="showHoldModal" class="modal-backdrop" @click.self="showHoldModal = false">
            <div class="detail-modal" style="max-width: 440px">
                <div class="modal-toolbar"><div><span class="eyebrow">Salary Hold</span><strong>Hold Salary for {{ holdTargetItem?.employee?.name }}</strong></div><button class="secondary icon-only" @click="showHoldModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitHold">
                    <div class="field" style="margin-bottom: 14px"><label>Reason for Hold *</label><textarea v-model="holdReason" rows="3" required placeholder="e.g. Pending asset clearance / notice period verification"></textarea></div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showHoldModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Place on Hold</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Release Held Salary Modal (Step 5) -->
        <div v-if="showReleaseModal" class="modal-backdrop" @click.self="showReleaseModal = false">
            <div class="detail-modal" style="max-width: 450px">
                <div class="modal-toolbar"><div><span class="eyebrow">Step 5 · Individual GL Payout</span><strong>Release {{ releaseTargetItem?.employee?.name }}</strong></div><button class="secondary icon-only" @click="showReleaseModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitRelease">
                    <div class="ep-sal-tile green" style="margin-bottom: 14px"><span>Net Amount to Release</span><strong>{{ fmtMoney(releaseTargetItem?.net_salary_minor) }}</strong></div>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Payment Method *</label>
                        <select v-model="releaseForm.payment_method">
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="cash">Cash</option>
                        </select>
                    </div>
                    <div class="field" style="margin-bottom: 10px"><label>Payment Date *</label><input v-model="releaseForm.payment_date" type="date" required /></div>
                    <div class="field" style="margin-bottom: 14px"><label>Reference / Cheque / Transfer #</label><input v-model="releaseForm.reference" placeholder="FT-2026-8841" /></div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showReleaseModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Release &amp; Post GL</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Add Pay Component Modal (Cascading Dept -> Employee) -->
        <div v-if="showAdjModal" class="modal-backdrop" @click.self="showAdjModal = false">
            <div class="detail-modal" style="max-width: 540px">
                <div class="modal-toolbar"><div><span class="eyebrow">Pay Component</span><strong>Add Allowance, Bonus, Fuel, Arrears or Fine</strong></div><button class="secondary icon-only" @click="showAdjModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitAdjustment">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Department (filter)</label>
                            <select v-model="adjDeptId" @change="adjForm.employee_id = ''">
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
                        <div class="field"><label>Year *</label><input v-model.number="adjForm.period_year" type="number" required /></div>
                        <div class="field"><label>Month *</label><input v-model.number="adjForm.period_month" type="number" min="1" max="12" required /></div>
                        <div class="field">
                            <label>Category *</label>
                            <select v-model="adjForm.category" @change="onCategoryChange">
                                <option value="ALLOWANCE">House / General Allowance (+)</option>
                                <option value="FUEL">Fuel Allowance (+)</option>
                                <option value="WELFARE">Medical / Welfare (+)</option>
                                <option value="BONUS">Performance Bonus (+)</option>
                                <option value="ARREARS">Salary Arrears (+)</option>
                                <option value="FINE">Disciplinary Fine (−)</option>
                                <option value="DUES">Recovery / Dues (−)</option>
                                <option value="OTHER_DEDUCTION">Other Deduction (−)</option>
                            </select>
                        </div>
                        <div class="field"><label>Amount (PKR) *</label><input v-model.number="adjForm.amount" type="number" min="1" step="0.01" required /></div>
                        <div class="field" style="grid-column: span 2"><label>Component Title *</label><input v-model="adjForm.title" required placeholder="e.g. Monthly Fuel Allowance / Q4 Sales Bonus" /></div>
                    </div>
                    <div style="display: flex; gap: 18px; margin: 12px 0; font-size: 13px">
                        <label style="display: flex; align-items: center; gap: 6px; cursor: pointer"><input v-model="adjForm.is_recurring" type="checkbox" style="width: auto" /> Recurring every month</label>
                        <label style="display: flex; align-items: center; gap: 6px; cursor: pointer"><input v-model="adjForm.is_taxable" type="checkbox" style="width: auto" /> Include in taxable income</label>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showAdjModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Save Component</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Disburse Employee Loan Modal (Cascading Dept -> Employee) -->
        <div v-if="showLoanModal" class="modal-backdrop" @click.self="showLoanModal = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar"><div><span class="eyebrow">GL Loan Disbursement</span><strong>Disburse Employee Loan</strong></div><button class="secondary icon-only" @click="showLoanModal = false"><AppIcon name="close" :size="14" /></button></div>
                <form class="hr-modal-body" @submit.prevent="submitLoan">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Department (filter)</label>
                            <select v-model="loanDeptId" @change="loanForm.employee_id = ''">
                                <option value="">All Departments</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Employee *</label>
                            <select v-model="loanForm.employee_id" required>
                                <option value="">Select employee</option>
                                <option v-for="e in loanEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Disbursed Date *</label><input v-model="loanForm.disbursed_date" type="date" required /></div>
                        <div class="field">
                            <label>Payment Method *</label>
                            <select v-model="loanForm.payment_method">
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="cash">Cash</option>
                            </select>
                        </div>
                        <div class="field"><label>Principal Amount (PKR) *</label><input v-model.number="loanForm.principal" type="number" min="1" required /></div>
                        <div class="field"><label>Monthly Installment (PKR) *</label><input v-model.number="loanForm.installment" type="number" min="1" required /></div>
                        <div class="field" style="grid-column: span 2"><label>Notes</label><input v-model="loanForm.notes" placeholder="Reason / approval reference" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showLoanModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Disburse &amp; Post GL</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
