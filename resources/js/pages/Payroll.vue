<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../services/api';
import { localDateString } from '../services/format';
import AppIcon from '../components/common/AppIcon.vue';
import DataPagination from '../components/common/DataPagination.vue';
import { useClientPagination } from '../composables/usePagination';
import PayrollFlowSteps from '../components/payroll/PayrollFlowSteps.vue';
import PayrollSessionBar from '../components/payroll/PayrollSessionBar.vue';

const route = useRoute();
const router = useRouter();

const now = new Date();
const activeTab = ref('pipeline'); // pipeline | adjustments | loans
const activeStage = ref('gen'); // gen | hr | fin | dis | pending
const selectedSessionId = ref(null);
const selectedSession = ref(null);
const activeWorkingSession = ref(null);
const sessionsLoaded = ref(false);
const sessionBarRef = ref(null);
const isReadOnlySession = computed(() => {
    if (selectedSession.value) {
        return !selectedSession.value.is_active || selectedSession.value.status !== 'OPEN';
    }
    return sessionsLoaded.value && !activeWorkingSession.value;
});

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({ departments: [], employees_min: [] });

// Pipeline state
const pipeline = ref({ state: {}, counts: {}, runs: [], held_items: [] });
const stageSearch = ref('');
const disSubTab = ref('all'); // all | bank | cash
const selectedStageRunId = ref(null);
const hasAutoPickedStage = ref(false);
const showGenerateModal = ref(false);
const genForm = reactive({
    period_year: now.getFullYear(),
    period_month: now.getMonth() + 1,
    posting_date: localDateString(),
    department_id: '',
    notes: '',
});

const showEditItemModal = ref(false);
const editTargetItem = ref(null);
const editItemForm = reactive({
    deductible_days: 0,
    overtime_minutes: 0,
    hold: false,
    hold_reason: '',
});

const showDistributeModal = ref(false);
const distributeTargetRun = ref(null);
const distForm = reactive({ payment_method: 'bank_transfer', payment_date: localDateString(), payment_mode_filter: 'ALL' });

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

// Employee Loans & Salary Advances state
const loans = ref({
    data: [],
    current_page: 1,
    last_page: 1,
    total: 0,
    summary: {
        active_loans_count: 0,
        active_loans_minor: 0,
        active_advances_count: 0,
        active_advances_minor: 0,
        total_repaid_minor: 0,
        active_total_count: 0,
    },
});
const loanFilter = reactive({ department_id: '', employee_id: '', loan_type: '', repayment_mode: '', status: '' });
const showLoanModal = ref(false);
const loanDeptId = ref('');
const loanForm = reactive({
    loan_type: 'LOAN',
    repayment_mode: 'SALARY',
    employee_id: '',
    disbursed_date: localDateString(),
    target_period_year: now.getFullYear(),
    target_period_month: now.getMonth() + 1,
    principal: 50000,
    installment: 5000,
    payment_method: 'bank_transfer',
    notes: '',
});

const showRepayModal = ref(false);
const repayTarget = ref(null);
const repayForm = reactive({
    repayment_date: localDateString(),
    amount: 0,
    payment_method: 'cash',
    reference_number: '',
    notes: '',
});

const showRepayLedgerModal = ref(false);
const repayLedgerData = ref(null);
const repayLedgerLoading = ref(false);

const loanFilterEmployees = computed(() =>
    loanFilter.department_id
        ? lookups.value.employees_min.filter((e) => String(e.department_id) === String(loanFilter.department_id))
        : lookups.value.employees_min
);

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

const stageRunsMap = computed(() => {
    const runs = (pipeline.value.runs || []).filter((r) => r.status !== 'REVERSED');
    return {
        gen: runs.filter((r) => r.stage === 'GENERATED'),
        hr: runs.filter((r) => r.stage === 'HR_PENDING'),
        fin: runs.filter((r) => r.stage === 'HR_APPROVED'),
        dis: runs.filter((r) => ['FINANCE_APPROVED', 'DISTRIBUTED'].includes(r.stage)),
    };
});

const stageCounts = computed(() => {
    if (pipeline.value.counts && Object.keys(pipeline.value.counts).length) {
        return pipeline.value.counts;
    }
    const countItems = (arr) => arr.reduce((sum, r) => sum + (r.items?.length || 0), 0);
    return {
        gen: countItems(stageRunsMap.value.gen),
        hr: countItems(stageRunsMap.value.hr),
        fin: countItems(stageRunsMap.value.fin),
        dis: countItems(stageRunsMap.value.dis),
        pending: (pipeline.value.held_items || []).length,
    };
});

const currentStageRuns = computed(() => stageRunsMap.value[activeStage.value] || []);

const activeStageRun = computed(() => {
    const list = currentStageRuns.value;
    if (!list.length) return null;
    const match = list.find((r) => r.id === selectedStageRunId.value);
    return match || list[0];
});

const matchesSearch = (item) => {
    const q = stageSearch.value.trim().toLowerCase();
    if (!q) return true;
    const emp = item.employee || {};
    return (
        String(emp.name || '').toLowerCase().includes(q) ||
        String(emp.employee_code || '').toLowerCase().includes(q) ||
        String(emp.department?.name || '').toLowerCase().includes(q) ||
        String(emp.designation_ref?.title || emp.designation || '').toLowerCase().includes(q)
    );
};

const currentStageItems = computed(() => {
    const run = activeStageRun.value;
    if (!run) return [];
    let items = (run.items || []).filter(matchesSearch);
    if (activeStage.value === 'dis') {
        if (disSubTab.value === 'bank') items = items.filter((i) => String(i.payment_mode || 'BANK').toUpperCase() === 'BANK');
        else if (disSubTab.value === 'cash') items = items.filter((i) => String(i.payment_mode || '').toUpperCase() === 'CASH');
    }
    return items;
});
const stageItemsPager = useClientPagination(currentStageItems, 20);

const disChannelStats = computed(() => {
    const items = activeStageRun.value?.items || [];
    const bank = items.filter((i) => String(i.payment_mode || 'BANK').toUpperCase() === 'BANK');
    const cash = items.filter((i) => String(i.payment_mode || '').toUpperCase() === 'CASH');
    return {
        allCount: items.length,
        allPending: items.filter((i) => i.payout_status === 'PENDING' && i.net_salary_minor > 0).length,
        bankCount: bank.length,
        bankPending: bank.filter((i) => i.payout_status === 'PENDING' && i.net_salary_minor > 0).length,
        bankPendingMinor: bank.filter((i) => i.payout_status === 'PENDING').reduce((s, i) => s + (i.net_salary_minor || 0), 0),
        cashCount: cash.length,
        cashPending: cash.filter((i) => i.payout_status === 'PENDING' && i.net_salary_minor > 0).length,
        cashPendingMinor: cash.filter((i) => i.payout_status === 'PENDING').reduce((s, i) => s + (i.net_salary_minor || 0), 0),
        anyDistributed: items.some((i) => i.payout_status === 'DISTRIBUTED'),
    };
});

const pendingSessionGroups = computed(() => {
    const map = new Map();
    const items = (pipeline.value.held_items || []).filter(matchesSearch);
    for (const item of items) {
        const sess = item.payroll_run?.payroll_session;
        const key = sess ? `s-${sess.id}` : `r-${item.payroll_run_id}`;
        if (!map.has(key)) {
            map.set(key, {
                key,
                sessionName: sess?.name || fmtMonth(item.payroll_run?.period_year, item.payroll_run?.period_month),
                sessionCode: sess?.code || item.payroll_run?.run_number || '—',
                runNumber: item.payroll_run?.run_number || '—',
                totalHeldMinor: 0,
                items: [],
            });
        }
        const g = map.get(key);
        g.items.push(item);
        g.totalHeldMinor += Number(item.net_salary_minor || 0);
    }
    return Array.from(map.values());
});

const stageSummary = computed(() => {
    const items = currentStageItems.value;
    return {
        staff: items.length,
        ready: items.filter((i) => i.payout_status !== 'HELD').length,
        held: items.filter((i) => i.payout_status === 'HELD').length,
        basic: items.reduce((s, i) => s + (i.base_salary_minor || 0) + (i.stipend_minor || 0), 0),
        deductions: items.reduce((s, i) => s + (i.attendance_deduction_minor || 0), 0),
        overtime: items.reduce((s, i) => s + (i.overtime_pay_minor || 0), 0),
        dues: items.reduce((s, i) => s + (i.loan_deduction_minor || 0) + (i.tax_deduction_minor || 0) + (i.eobi_deduction_minor || 0) + (i.pf_employee_minor || 0) + (i.other_deductions_minor || 0), 0),
        allowances: items.reduce((s, i) => s + (i.allowances_minor || 0) + (i.fuel_welfare_minor || 0) + (i.bonus_arrears_minor || 0), 0),
        net: items.reduce((s, i) => s + (i.net_salary_minor || 0), 0),
    };
});

const fmtDedDays = (item) => {
    const d = item?.breakdown_json?.deductible_days;
    if (d !== undefined && d !== null) return Number(d);
    return Number(item?.absent_days || 0);
};
const fmtPresentDays = (item) => item?.breakdown_json?.present_days ?? '—';
const fmtTotalDays = (item) => item?.breakdown_json?.days_in_month ?? 30;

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
        const params = {};
        if (selectedSessionId.value) params.payroll_session_id = selectedSessionId.value;
        const res = await api.get('/payroll/pipeline', { params });
        pipeline.value = res.data.data;

        // On first visit without explicit ?stage=, land on the first phase that actually has waiting salaries
        if (!hasAutoPickedStage.value && !route.query.stage) {
            hasAutoPickedStage.value = true;
            const order = ['gen', 'hr', 'fin', 'dis', 'pending'];
            const firstActive = order.find((k) => Number(pipeline.value.counts?.[k] || 0) > 0);
            if (firstActive) activeStage.value = firstActive;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load payroll pipeline.';
    } finally {
        loading.value = false;
    }
}

async function loadAdjustments(page = 1) {
    loading.value = true;
    error.value = '';
    try {
        const params = { ...adjFilter, page };
        if (selectedSessionId.value) {
            params.payroll_session_id = selectedSessionId.value;
            delete params.period_year;
            delete params.period_month;
        }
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

async function loadLoans(page = 1, perPage = 25) {
    loading.value = true;
    error.value = '';
    try {
        const params = { page, per_page: perPage, ...loanFilter };
        if (selectedSessionId.value) params.payroll_session_id = selectedSessionId.value;
        Object.keys(params).forEach((k) => {
            if (!params[k]) delete params[k];
        });
        const res = await api.get('/employee-loans', { params });
        loans.value = {
            ...loans.value,
            ...res.data.data,
            summary: res.data.data?.summary || loans.value.summary,
        };
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load employee loans & advances.';
    } finally {
        loading.value = false;
    }
}

function openDisburseModal(type = 'LOAN') {
    loanForm.loan_type = type;
    loanForm.repayment_mode = type === 'SALARY_ADVANCE' ? 'SALARY' : 'BOTH';
    loanForm.principal = type === 'SALARY_ADVANCE' ? 25000 : 50000;
    loanForm.installment = type === 'SALARY_ADVANCE' ? 25000 : 5000;
    loanForm.target_period_year = now.getFullYear();
    loanForm.target_period_month = now.getMonth() + 1;
    loanForm.disbursed_date = localDateString();
    loanForm.notes = '';
    showLoanModal.value = true;
}

function onLoanTypeChange() {
    if (loanForm.loan_type === 'SALARY_ADVANCE') {
        loanForm.installment = loanForm.principal;
    }
}

function openRepayModal(ln) {
    repayTarget.value = ln;
    const defaultAmt = Math.min(ln.installment_minor || ln.remaining_minor, ln.remaining_minor);
    repayForm.repayment_date = localDateString();
    repayForm.amount = Number((defaultAmt / 100).toFixed(2));
    repayForm.payment_method = 'cash';
    repayForm.reference_number = '';
    repayForm.notes = '';
    showRepayModal.value = true;
}

async function submitManualRepayment() {
    if (!repayTarget.value) return;
    const payload = { ...repayForm, payroll_session_id: selectedSessionId.value || null };
    const res = await runApi(() => api.post(`/employee-loans/${repayTarget.value.id}/repay`, payload), 'loans');
    if (res) {
        showRepayModal.value = false;
        sessionBarRef.value?.reload();
        if (showRepayLedgerModal.value && repayLedgerData.value?.loan?.id === repayTarget.value.id) {
            await openRepayLedger(repayTarget.value);
        }
    }
}

async function openRepayLedger(ln) {
    showRepayLedgerModal.value = true;
    repayLedgerLoading.value = true;
    repayLedgerData.value = null;
    try {
        const res = await api.get(`/employee-loans/${ln.id}/repayments`);
        repayLedgerData.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load repayment ledger.';
        showRepayLedgerModal.value = false;
    } finally {
        repayLedgerLoading.value = false;
    }
}

async function reverseManualRepayment(rep) {
    const reason = prompt(`Enter reversal reason for manual repayment ${rep.repayment_number}:`);
    if (!reason) return;
    const res = await runApi(() => api.post(`/employee-loan-repayments/${rep.id}/reverse`, { reason }), 'loans');
    if (res && repayLedgerData.value?.loan) {
        await openRepayLedger(repayLedgerData.value.loan);
    }
}

const repaymentModeLabel = (mode) =>
    mode === 'MANUAL' ? 'Manual Only' : mode === 'BOTH' ? 'Salary + Manual' : 'Salary Deduction';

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
    selectedStageRunId.value = null;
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

function syncSessionToForms(session) {
    selectedSession.value = session;
    if (!session) return;
    genForm.period_year = session.period_year;
    genForm.period_month = session.period_month;
    adjForm.period_year = session.period_year;
    adjForm.period_month = session.period_month;
    adjFilter.period_year = session.period_year;
    adjFilter.period_month = session.period_month;
    loanForm.target_period_year = session.period_year;
    loanForm.target_period_month = session.period_month;
}

function onSessionChanged(session) {
    syncSessionToForms(session);
    if (activeTab.value === 'pipeline') loadPipeline();
    else if (activeTab.value === 'adjustments') loadAdjustments();
    else if (activeTab.value === 'loans') loadLoans();
}

function onSessionLoaded(session) {
    const firstLoad = !selectedSession.value && Boolean(session);
    syncSessionToForms(session);
    if (firstLoad) {
        if (activeTab.value === 'pipeline') loadPipeline();
        else if (activeTab.value === 'adjustments') loadAdjustments();
        else if (activeTab.value === 'loans') loadLoans();
    }
}

async function submitGenerate() {
    const payload = {
        ...genForm,
        payroll_session_id: selectedSessionId.value || null,
        department_id: genForm.department_id || null,
    };
    const res = await runApi(() => api.post('/payroll/runs/generate', payload), 'pipeline');
    if (res) {
        showGenerateModal.value = false;
        activeStage.value = 'gen';
        selectedStageRunId.value = res.data.data?.id || null;
        sessionBarRef.value?.reload();
    }
}

function openEditStageOneItem(item) {
    editTargetItem.value = item;
    editItemForm.deductible_days = fmtDedDays(item);
    editItemForm.overtime_minutes = Number(item.overtime_minutes || 0);
    editItemForm.hold = item.payout_status === 'HELD';
    editItemForm.hold_reason = item.hold_reason || '';
    showEditItemModal.value = true;
}

async function submitEditStageOneItem() {
    if (!editTargetItem.value) return;
    const res = await runApi(
        () =>
            api.put(`/payroll/items/${editTargetItem.value.id}`, {
                deductible_days: Number(editItemForm.deductible_days || 0),
                overtime_minutes: Number(editItemForm.overtime_minutes || 0),
                hold: Boolean(editItemForm.hold),
                hold_reason: editItemForm.hold ? editItemForm.hold_reason || 'Held during Stage 1 review' : null,
            }),
        'pipeline'
    );
    if (res) showEditItemModal.value = false;
}

const proceedToHr = (run) => {
    if (!confirm(`Move ${run.run_number} (${run.items?.length || 0} employees) from Salary Generation to HR Approval?`)) return;
    runApi(() => api.post(`/payroll/runs/${run.id}/proceed-hr`), 'pipeline').then((r) => {
        if (r) {
            selectedStageRunId.value = run.id;
            selectStage('hr');
        }
    });
};

const revertStageRun = (run, targetStage, label) => {
    if (!confirm(`Return ${run.run_number} back to ${label}?`)) return;
    runApi(() => api.post(`/payroll/runs/${run.id}/revert-stage`), 'pipeline').then((r) => {
        if (r) {
            selectedStageRunId.value = run.id;
            selectStage(targetStage);
        }
    });
};

const syncFinanceAdjustments = (run) =>
    runApi(() => api.post(`/payroll/runs/${run.id}/sync-adjustments`), 'pipeline');

const approveHr = (run) => {
    if (!confirm(`Approve ${run.run_number} in HR and move all employees to Finance Approval?`)) return;
    runApi(() => api.post(`/payroll/runs/${run.id}/hr-approve`), 'pipeline').then((r) => {
        if (r) {
            selectedStageRunId.value = run.id;
            selectStage('fin');
        }
    });
};

const approveFinance = (run) => {
    if (!confirm(`Finance-approve ${run.run_number}? This deducts active employee loans, posts the immutable GL accrual journal, and moves salaries to Step 4 (Distribution).`)) return;
    runApi(() => api.post(`/payroll/runs/${run.id}/finance-approve`), 'pipeline').then((r) => {
        if (r) {
            selectedStageRunId.value = run.id;
            disSubTab.value = 'all';
            selectStage('dis');
        }
    });
};

function openDistribute(run, modeFilter = 'ALL') {
    distributeTargetRun.value = run;
    distForm.payment_mode_filter = modeFilter;
    distForm.payment_method = modeFilter === 'CASH' ? 'cash' : 'bank_transfer';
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
    selectedStageRunId.value = null;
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
    const payload = { ...adjForm, payroll_session_id: selectedSessionId.value || null };
    const res = await runApi(() => api.post('/payroll/adjustments', payload), 'adjustments');
    if (res) {
        showAdjModal.value = false;
        adjForm.title = '';
        adjForm.amount = 0;
        adjForm.notes = '';
        sessionBarRef.value?.reload();
    }
}

const deleteAdjustment = (adj) => {
    if (!confirm(`Remove "${adj.title}"?`)) return;
    runApi(() => api.delete(`/payroll/adjustments/${adj.id}`), 'adjustments');
};

async function submitLoan() {
    const payload = {
        ...loanForm,
        payroll_session_id: selectedSessionId.value || null,
        installment:
            loanForm.repayment_mode === 'MANUAL' && !loanForm.installment
                ? loanForm.principal
                : loanForm.installment,
    };
    const res = await runApi(() => api.post('/employee-loans', payload), 'loans');
    if (res) {
        showLoanModal.value = false;
        loanForm.notes = '';
        sessionBarRef.value?.reload();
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
                <button v-if="activeTab === 'adjustments'" type="button" class="hrd-btn-primary" :disabled="isReadOnlySession" @click="showAdjModal = true"><AppIcon name="plus" :size="14" /> Add Pay Component</button>
                <template v-else-if="activeTab === 'loans'">
                    <button type="button" class="hrd-btn-ghost" :disabled="isReadOnlySession" @click="openDisburseModal('SALARY_ADVANCE')"><AppIcon name="plus" :size="14" /> Salary Advance (GL)</button>
                    <button type="button" class="hrd-btn-primary" :disabled="isReadOnlySession" @click="openDisburseModal('LOAN')"><AppIcon name="plus" :size="14" /> Disburse Loan (GL)</button>
                </template>
                <button v-else type="button" class="hrd-btn-primary" :disabled="isReadOnlySession" @click="showGenerateModal = true"><AppIcon name="plus" :size="15" /> Generate Monthly Payroll</button>
            </div>
        </section>

        <!-- Active Payroll Session Switcher Bar -->
        <PayrollSessionBar
            ref="sessionBarRef"
            v-model="selectedSessionId"
            @session-loaded="onSessionLoaded"
            @changed="onSessionChanged"
            @active-changed="(s) => { activeWorkingSession = s; sessionsLoaded = true; }"
        />

        <div v-if="isReadOnlySession" class="inline-warning">
            <template v-if="selectedSession">
                Viewing read-only session <strong>{{ selectedSession?.name }} ({{ selectedSession?.status }})</strong>.
                Only the single active OPEN session accepts new payroll runs, pay components, loans, or advances.
            </template>
            <template v-else>
                No active payroll session is currently open. Click <strong>Manage Sessions</strong> above to open the next payroll session before creating new runs, components, or loans.
            </template>
        </div>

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

        <!-- ==================== TAB 1: 5-STAGE PIPELINE (EXCLUSIVE SAG-ERP PHASE VIEWS) ==================== -->
        <template v-if="activeTab === 'pipeline'">
            <PayrollFlowSteps :active="activeStage" :state="pipeline.state" :counts="stageCounts" @select="selectStage" />

            <!-- ==================== STEP 1: SALARY GENERATION (stage === 'GENERATED') ==================== -->
            <section v-if="activeStage === 'gen'" class="hrd-card">
                <div class="hrd-card__head" style="flex-wrap: wrap; gap: 12px">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="file" :size="16" /> Step 1: Salary Generation</h2>
                        <p class="hrd-card__sub">
                            Review generated attendance deductions &amp; overtime, adjust any employee if needed, then click
                            <strong>Proceed for HR Approval</strong> to move them to Step 2.
                        </p>
                    </div>
                    <div class="row-actions" style="flex-wrap: wrap">
                        <select v-if="currentStageRuns.length > 1" v-model="selectedStageRunId" class="ps-bar__select" style="min-width: 190px">
                            <option v-for="r in currentStageRuns" :key="r.id" :value="r.id">
                                {{ r.run_number }} · {{ fmtMonth(r.period_year, r.period_month) }} ({{ r.items?.length || 0 }})
                            </option>
                        </select>
                        <input v-model="stageSearch" type="search" placeholder="Search employee / code / dept..." style="width: 220px" />
                        <template v-if="activeStageRun">
                            <button type="button" class="hrd-btn-ghost danger-button" :disabled="busy" title="Delete draft run" @click="deleteDraft(activeStageRun)">
                                <AppIcon name="trash" :size="13" /> Delete Draft
                            </button>
                            <button type="button" class="hrd-btn-primary" :disabled="busy" @click="proceedToHr(activeStageRun)">
                                Proceed for HR Approval →
                            </button>
                        </template>
                        <button v-else type="button" class="hrd-btn-primary" :disabled="isReadOnlySession" @click="showGenerateModal = true">
                            <AppIcon name="plus" :size="14" /> Generate Monthly Payroll
                        </button>
                    </div>
                </div>

                <div v-if="activeStageRun" class="hrd-card__body" style="padding-bottom: 0">
                    <div class="ep-salary-tiles">
                        <div class="ep-sal-tile indigo"><span>Run &amp; Staff</span><strong>{{ activeStageRun.run_number }} · {{ stageSummary.staff }} staff</strong></div>
                        <div class="ep-sal-tile"><span>Basic + Stipend</span><strong>{{ fmtMoney(stageSummary.basic) }}</strong></div>
                        <div class="ep-sal-tile red"><span>Att. Deductions</span><strong>{{ fmtMoney(stageSummary.deductions) }}</strong></div>
                        <div class="ep-sal-tile green"><span>Est. Net Payable</span><strong>{{ fmtMoney(stageSummary.net) }}</strong></div>
                    </div>
                </div>

                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Emp. Code &amp; Status</th>
                                    <th>Employee Name</th>
                                    <th>Session</th>
                                    <th class="number">T. Days</th>
                                    <th class="number">P</th>
                                    <th class="number">A</th>
                                    <th class="number">Late</th>
                                    <th class="number">Ded. Days</th>
                                    <th class="number">OT (m)</th>
                                    <th class="number">Basic Salary</th>
                                    <th class="number">Ded. Amt.</th>
                                    <th class="number">OT Amt.</th>
                                    <th class="number">Total Payable</th>
                                    <th class="number">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!currentStageItems.length">
                                    <td colspan="14" class="empty-state">
                                        <strong>No salaries currently in Step 1 (Salary Generation)</strong>
                                        <span>
                                            Generate monthly payroll for the active session, or check
                                            <a href="#" style="color: var(--hr-primary); font-weight: 700" @click.prevent="selectStage('hr')">Step 2 (HR Approval)</a>
                                            if you already proceeded.
                                        </span>
                                    </td>
                                </tr>
                                <tr v-for="item in stageItemsPager.pagedItems.value" :key="item.id">
                                    <td>
                                        <strong>{{ item.employee?.employee_code }}</strong>
                                        <span class="status" :class="item.payout_status === 'HELD' ? 'danger' : 'success'" style="margin-top: 2px">
                                            {{ item.payout_status === 'HELD' ? 'Hold' : 'Ready' }}
                                        </span>
                                    </td>
                                    <td>
                                        <strong>{{ item.employee?.name }}</strong>
                                        <small>{{ item.employee?.department?.name || '—' }} · {{ item.employee?.designation_ref?.title || item.employee?.designation || '—' }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ activeStageRun.payroll_session?.name || fmtMonth(activeStageRun.period_year, activeStageRun.period_month) }}</strong>
                                        <small>{{ activeStageRun.run_number }}</small>
                                    </td>
                                    <td class="number">{{ fmtTotalDays(item) }}</td>
                                    <td class="number">{{ fmtPresentDays(item) }}</td>
                                    <td class="number">{{ item.absent_days || 0 }}</td>
                                    <td class="number">{{ item.late_days || 0 }}</td>
                                    <td class="number"><strong>{{ fmtDedDays(item) }}</strong></td>
                                    <td class="number">{{ item.overtime_minutes || 0 }}</td>
                                    <td class="number">{{ fmtShort((item.base_salary_minor || 0) + (item.stipend_minor || 0)) }}</td>
                                    <td class="number" style="color: #dc2626">{{ item.attendance_deduction_minor ? '-' + fmtShort(item.attendance_deduction_minor) : '—' }}</td>
                                    <td class="number" style="color: #16a34a">{{ item.overtime_pay_minor ? '+' + fmtShort(item.overtime_pay_minor) : '—' }}</td>
                                    <td class="number"><strong>{{ fmtMoney(item.net_salary_minor) }}</strong></td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openEditStageOneItem(item)">Edit</button>
                                            <button
                                                type="button"
                                                class="hrd-btn-ghost"
                                                :class="item.payout_status === 'HELD' ? '' : 'danger-button'"
                                                style="padding: 4px 8px; font-size: 12px"
                                                @click="openHold(item)"
                                            >
                                                {{ item.payout_status === 'HELD' ? 'Ready' : 'Hold' }}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="stageItemsPager.page.value" :last-page="stageItemsPager.lastPage.value" :total="stageItemsPager.total.value" :per-page="stageItemsPager.perPage.value" :loading="loading" @page-change="stageItemsPager.setPage" @per-page-change="stageItemsPager.setPerPage" />
                </div>
            </section>

            <!-- ==================== STEP 2: HR APPROVAL (stage === 'HR_PENDING') ==================== -->
            <section v-else-if="activeStage === 'hr'" class="hrd-card">
                <div class="hrd-card__head" style="flex-wrap: wrap; gap: 12px">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="shield" :size="16" /> Step 2: HR Approval</h2>
                        <p class="hrd-card__sub">
                            Verify staff attendance deductions, overtime, and Ready/Hold status, then click
                            <strong>Proceed to Finance Approval</strong> to move them to Step 3.
                        </p>
                    </div>
                    <div class="row-actions" style="flex-wrap: wrap">
                        <select v-if="currentStageRuns.length > 1" v-model="selectedStageRunId" class="ps-bar__select" style="min-width: 190px">
                            <option v-for="r in currentStageRuns" :key="r.id" :value="r.id">
                                {{ r.run_number }} · {{ fmtMonth(r.period_year, r.period_month) }} ({{ r.items?.length || 0 }})
                            </option>
                        </select>
                        <input v-model="stageSearch" type="search" placeholder="Search employee / code / dept..." style="width: 220px" />
                        <template v-if="activeStageRun">
                            <button type="button" class="hrd-btn-ghost" :disabled="busy" @click="revertStageRun(activeStageRun, 'gen', 'Step 1 (Salary Generation)')">
                                ← Back to Generation
                            </button>
                            <button type="button" class="hrd-btn-primary" :disabled="busy" @click="approveHr(activeStageRun)">
                                Proceed to Finance Approval →
                            </button>
                        </template>
                    </div>
                </div>

                <div v-if="activeStageRun" class="hrd-card__body" style="padding-bottom: 0">
                    <div class="ep-salary-tiles">
                        <div class="ep-sal-tile indigo"><span>Awaiting HR Approval</span><strong>{{ activeStageRun.run_number }} · {{ stageSummary.staff }} staff</strong></div>
                        <div class="ep-sal-tile"><span>Ready / On Hold</span><strong>{{ stageSummary.ready }} Ready · {{ stageSummary.held }} Hold</strong></div>
                        <div class="ep-sal-tile red"><span>Att. Deductions</span><strong>{{ fmtMoney(stageSummary.deductions) }}</strong></div>
                        <div class="ep-sal-tile green"><span>Total Payable</span><strong>{{ fmtMoney(stageSummary.net) }}</strong></div>
                    </div>
                </div>

                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Emp. Code &amp; Status</th>
                                    <th>Employee Name</th>
                                    <th>Session</th>
                                    <th class="number">Ded. Days</th>
                                    <th class="number">O.T (min)</th>
                                    <th class="number">Basic Salary</th>
                                    <th class="number">Ded. Amt.</th>
                                    <th class="number">OT Amt.</th>
                                    <th class="number">Total Payable</th>
                                    <th class="number">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!currentStageItems.length">
                                    <td colspan="10" class="empty-state">
                                        <strong>No salaries awaiting HR Approval</strong>
                                        <span>
                                            Proceed a generated batch from
                                            <a href="#" style="color: var(--hr-primary); font-weight: 700" @click.prevent="selectStage('gen')">Step 1 (Salary Generation)</a>,
                                            or review approved staff in
                                            <a href="#" style="color: var(--hr-primary); font-weight: 700" @click.prevent="selectStage('fin')">Step 3 (Finance Approval)</a>.
                                        </span>
                                    </td>
                                </tr>
                                <tr v-for="item in stageItemsPager.pagedItems.value" :key="item.id">
                                    <td>
                                        <strong>{{ item.employee?.employee_code }}</strong>
                                        <span class="status" :class="item.payout_status === 'HELD' ? 'danger' : 'success'" style="margin-top: 2px">
                                            {{ item.payout_status === 'HELD' ? 'Hold' : 'Ready' }}
                                        </span>
                                        <small v-if="item.hold_reason">{{ item.hold_reason }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ item.employee?.name }}</strong>
                                        <small>{{ item.employee?.department?.name || '—' }} · {{ item.employee?.designation_ref?.title || item.employee?.designation || '—' }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ activeStageRun.payroll_session?.name || fmtMonth(activeStageRun.period_year, activeStageRun.period_month) }}</strong>
                                        <small>{{ activeStageRun.run_number }}</small>
                                    </td>
                                    <td class="number">
                                        <strong>{{ fmtDedDays(item) }}</strong>
                                        <small v-if="item.absent_days || item.late_days">{{ item.absent_days }}A / {{ item.late_days }}L</small>
                                    </td>
                                    <td class="number">{{ item.overtime_minutes || 0 }}</td>
                                    <td class="number">{{ fmtShort((item.base_salary_minor || 0) + (item.stipend_minor || 0)) }}</td>
                                    <td class="number" style="color: #dc2626">{{ item.attendance_deduction_minor ? '-' + fmtShort(item.attendance_deduction_minor) : '—' }}</td>
                                    <td class="number" style="color: #16a34a">{{ item.overtime_pay_minor ? '+' + fmtShort(item.overtime_pay_minor) : '—' }}</td>
                                    <td class="number"><strong>{{ fmtMoney(item.net_salary_minor) }}</strong></td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openPayslip(item)">
                                                <AppIcon name="print" :size="12" /> Slip
                                            </button>
                                            <button
                                                type="button"
                                                class="hrd-btn-ghost"
                                                :class="item.payout_status === 'HELD' ? '' : 'danger-button'"
                                                style="padding: 4px 8px; font-size: 12px"
                                                @click="openHold(item)"
                                            >
                                                {{ item.payout_status === 'HELD' ? 'Set Ready' : 'Hold' }}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="stageItemsPager.page.value" :last-page="stageItemsPager.lastPage.value" :total="stageItemsPager.total.value" :per-page="stageItemsPager.perPage.value" :loading="loading" @page-change="stageItemsPager.setPage" @per-page-change="stageItemsPager.setPerPage" />
                </div>
            </section>

            <!-- ==================== STEP 3: FINANCE APPROVAL (stage === 'HR_APPROVED') ==================== -->
            <section v-else-if="activeStage === 'fin'" class="hrd-card">
                <div class="hrd-card__head" style="flex-wrap: wrap; gap: 12px">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="ledger" :size="16" /> Step 3: Finance Approval</h2>
                        <p class="hrd-card__sub">
                            Verify Loans, Advances, FBR Tax, EOBI, PF, Allowances &amp; Arrears, sync any newly approved components, then click
                            <strong>Proceed for Distribution (Post GL)</strong> to post the balanced GL accrual and move to Step 4.
                        </p>
                    </div>
                    <div class="row-actions" style="flex-wrap: wrap">
                        <select v-if="currentStageRuns.length > 1" v-model="selectedStageRunId" class="ps-bar__select" style="min-width: 190px">
                            <option v-for="r in currentStageRuns" :key="r.id" :value="r.id">
                                {{ r.run_number }} · {{ fmtMonth(r.period_year, r.period_month) }} ({{ r.items?.length || 0 }})
                            </option>
                        </select>
                        <input v-model="stageSearch" type="search" placeholder="Search employee / code / dept..." style="width: 210px" />
                        <template v-if="activeStageRun">
                            <button type="button" class="hrd-btn-ghost" :disabled="busy" @click="revertStageRun(activeStageRun, 'hr', 'Step 2 (HR Approval)')">
                                ← Back to HR
                            </button>
                            <button type="button" class="hrd-btn-ghost" :disabled="busy" title="Re-sync approved allowances, bonuses, fines & active loan installments" @click="syncFinanceAdjustments(activeStageRun)">
                                <AppIcon name="refresh" :size="13" /> Sync Inst., Fines &amp; Allowances
                            </button>
                            <button type="button" class="hrd-btn-primary" :disabled="busy" @click="approveFinance(activeStageRun)">
                                Proceed for Distribution (Post GL) →
                            </button>
                        </template>
                    </div>
                </div>

                <div v-if="activeStageRun" class="hrd-card__body" style="padding-bottom: 0">
                    <div class="ep-salary-tiles">
                        <div class="ep-sal-tile indigo"><span>HR Approved · Ready for GL</span><strong>{{ activeStageRun.run_number }} · {{ stageSummary.staff }} staff</strong></div>
                        <div class="ep-sal-tile"><span>Allowances, Fuel, Bonus &amp; OT</span><strong>+{{ fmtMoney(stageSummary.allowances + stageSummary.overtime) }}</strong></div>
                        <div class="ep-sal-tile red"><span>Loans + Tax + EOBI + PF + Fines</span><strong>-{{ fmtMoney(stageSummary.dues) }}</strong></div>
                        <div class="ep-sal-tile green"><span>Final Net Payable</span><strong>{{ fmtMoney(stageSummary.net) }}</strong></div>
                    </div>
                </div>

                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Emp. Code &amp; Status</th>
                                    <th>Employee Detail</th>
                                    <th>Att. Detail</th>
                                    <th>Pending Dues (Loans / Tax / Stat / Fines)</th>
                                    <th>Arrears &amp; Allowances</th>
                                    <th class="number">Payable Salary</th>
                                    <th class="number">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!currentStageItems.length">
                                    <td colspan="7" class="empty-state">
                                        <strong>No salaries awaiting Finance Approval</strong>
                                        <span>
                                            Complete HR Approval in
                                            <a href="#" style="color: var(--hr-primary); font-weight: 700" @click.prevent="selectStage('hr')">Step 2 (HR Approval)</a>,
                                            or disburse Finance-approved batches in
                                            <a href="#" style="color: var(--hr-primary); font-weight: 700" @click.prevent="selectStage('dis')">Step 4 (Salary Distribution)</a>.
                                        </span>
                                    </td>
                                </tr>
                                <tr v-for="item in stageItemsPager.pagedItems.value" :key="item.id">
                                    <td>
                                        <strong>{{ item.employee?.employee_code }}</strong>
                                        <span class="status" :class="item.payout_status === 'HELD' ? 'danger' : 'success'" style="margin-top: 2px">
                                            {{ item.payout_status === 'HELD' ? 'Hold' : 'Ready' }}
                                        </span>
                                        <small v-if="item.hold_reason">{{ item.hold_reason }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ item.employee?.name }}</strong>
                                        <small>{{ item.employee?.department?.name || '—' }} · Basic {{ fmtShort(item.base_salary_minor) }}<template v-if="item.stipend_minor"> + Stipend {{ fmtShort(item.stipend_minor) }}</template></small>
                                    </td>
                                    <td>
                                        <div style="font-size: 12.5px">
                                            <span style="color: #dc2626">Ded: {{ item.attendance_deduction_minor ? '-' + fmtShort(item.attendance_deduction_minor) : '0' }}</span>
                                            <span style="margin-left: 8px; color: #16a34a">OT: {{ item.overtime_pay_minor ? '+' + fmtShort(item.overtime_pay_minor) : '0' }}</span>
                                        </div>
                                        <small>{{ fmtDedDays(item) }}d ded · {{ item.overtime_minutes || 0 }}m OT</small>
                                    </td>
                                    <td>
                                        <div style="font-size: 12.5px; line-height: 1.45">
                                            <div v-if="item.loan_deduction_minor" style="color: #d97706"><strong>Loan/Adv: -{{ fmtShort(item.loan_deduction_minor) }}</strong></div>
                                            <div v-if="item.tax_deduction_minor" style="color: #dc2626">FBR Tax: -{{ fmtShort(item.tax_deduction_minor) }}</div>
                                            <div v-if="item.eobi_deduction_minor || item.pf_employee_minor" style="color: #dc2626">
                                                EOBI/PF: -{{ fmtShort((item.eobi_deduction_minor || 0) + (item.pf_employee_minor || 0)) }}
                                            </div>
                                            <div v-if="item.other_deductions_minor" style="color: #dc2626">Fines/Dues: -{{ fmtShort(item.other_deductions_minor) }}</div>
                                            <span v-if="!(item.loan_deduction_minor || item.tax_deduction_minor || item.eobi_deduction_minor || item.pf_employee_minor || item.other_deductions_minor)" style="color: var(--hr-muted)">—</span>
                                        </div>
                                    </td>
                                    <td>
                                        <div style="font-size: 12.5px; line-height: 1.45; color: #16a34a">
                                            <div v-if="item.allowances_minor">Allowance: +{{ fmtShort(item.allowances_minor) }}</div>
                                            <div v-if="item.fuel_welfare_minor">Fuel/Welfare: +{{ fmtShort(item.fuel_welfare_minor) }}</div>
                                            <div v-if="item.bonus_arrears_minor">Bonus/Arrears: +{{ fmtShort(item.bonus_arrears_minor) }}</div>
                                            <span v-if="!(item.allowances_minor || item.fuel_welfare_minor || item.bonus_arrears_minor)" style="color: var(--hr-muted)">—</span>
                                        </div>
                                    </td>
                                    <td class="number">
                                        <strong>{{ fmtMoney(item.net_salary_minor) }}</strong>
                                        <small>{{ item.payment_mode }}</small>
                                    </td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openPayslip(item)">
                                                <AppIcon name="print" :size="12" /> Slip
                                            </button>
                                            <button
                                                type="button"
                                                class="hrd-btn-ghost"
                                                :class="item.payout_status === 'HELD' ? '' : 'danger-button'"
                                                style="padding: 4px 8px; font-size: 12px"
                                                @click="openHold(item)"
                                            >
                                                {{ item.payout_status === 'HELD' ? 'Set Ready' : 'Hold' }}
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="stageItemsPager.page.value" :last-page="stageItemsPager.lastPage.value" :total="stageItemsPager.total.value" :per-page="stageItemsPager.perPage.value" :loading="loading" @page-change="stageItemsPager.setPage" @per-page-change="stageItemsPager.setPerPage" />
                </div>
            </section>

            <!-- ==================== STEP 4: SALARY DISTRIBUTION (stage IN FINANCE_APPROVED, DISTRIBUTED) ==================== -->
            <section v-else-if="activeStage === 'dis'" class="hrd-card">
                <div class="hrd-card__head" style="flex-wrap: wrap; gap: 12px">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="payment" :size="16" /> Step 4: Salary Distribution</h2>
                        <p class="hrd-card__sub">
                            Generate payslips and disburse Finance-approved salaries via <strong>Bank Distribution</strong> or <strong>Cash Distribution</strong> (atomic GL payout).
                            Held salaries are routed to <strong>Step 5 (Pending Salaries)</strong>.
                        </p>
                    </div>
                    <div class="row-actions" style="flex-wrap: wrap">
                        <select v-if="currentStageRuns.length > 1" v-model="selectedStageRunId" class="ps-bar__select" style="min-width: 190px">
                            <option v-for="r in currentStageRuns" :key="r.id" :value="r.id">
                                {{ r.run_number }} · {{ fmtMonth(r.period_year, r.period_month) }} ({{ r.stage }})
                            </option>
                        </select>
                        <input v-model="stageSearch" type="search" placeholder="Search employee / code / dept..." style="width: 210px" />
                        <template v-if="activeStageRun">
                            <button type="button" class="hrd-btn-ghost" @click="downloadBankAdvice(activeStageRun)">
                                <AppIcon name="download" :size="13" /> Bank Advice CSV
                            </button>
                            <button
                                v-if="disSubTab === 'bank' && disChannelStats.bankPending > 0"
                                type="button"
                                class="hrd-btn-primary"
                                :disabled="busy"
                                @click="openDistribute(activeStageRun, 'BANK')"
                            >
                                Disburse Bank ({{ disChannelStats.bankPending }}) →
                            </button>
                            <button
                                v-else-if="disSubTab === 'cash' && disChannelStats.cashPending > 0"
                                type="button"
                                class="hrd-btn-primary"
                                :disabled="busy"
                                @click="openDistribute(activeStageRun, 'CASH')"
                            >
                                Disburse Cash ({{ disChannelStats.cashPending }}) →
                            </button>
                            <button
                                v-else-if="disChannelStats.allPending > 0"
                                type="button"
                                class="hrd-btn-primary"
                                :disabled="busy"
                                @click="openDistribute(activeStageRun, 'ALL')"
                            >
                                Disburse All Pending ({{ disChannelStats.allPending }}) →
                            </button>
                            <button
                                v-if="activeStageRun.status === 'POSTED' && !disChannelStats.anyDistributed"
                                type="button"
                                class="hrd-btn-ghost danger-button"
                                :disabled="busy"
                                @click="reversePostedRun(activeStageRun)"
                            >
                                Reverse Run
                            </button>
                        </template>
                    </div>
                </div>

                <!-- SAG-ERP Sub-Tabs: All / Bank Distribution / Cash Distribution -->
                <div v-if="activeStageRun" class="hrd-card__body" style="padding-bottom: 0">
                    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px">
                        <div class="ep-pills" style="margin-bottom: 0">
                            <button type="button" :class="{ active: disSubTab === 'all' }" @click="disSubTab = 'all'">
                                All / Generate Slips ({{ disChannelStats.allCount }})
                            </button>
                            <button type="button" :class="{ active: disSubTab === 'bank' }" @click="disSubTab = 'bank'">
                                Bank Distribution ({{ disChannelStats.bankCount }})
                            </button>
                            <button type="button" :class="{ active: disSubTab === 'cash' }" @click="disSubTab = 'cash'">
                                Cash Distribution ({{ disChannelStats.cashCount }})
                            </button>
                        </div>
                        <div style="font-size: 12.5px; color: var(--hr-muted)">
                            <strong>{{ activeStageRun.run_number }}</strong>
                            · Accrual GL #{{ activeStageRun.gl_transaction_id }}
                            <template v-if="activeStageRun.payment_gl_transaction_id"> · Payout GL #{{ activeStageRun.payment_gl_transaction_id }}</template>
                            · <span class="status" :class="stageBadge(activeStageRun.stage)">{{ activeStageRun.stage.replace('_', ' ') }}</span>
                        </div>
                    </div>

                    <div class="ep-salary-tiles">
                        <div class="ep-sal-tile indigo"><span>Filtered Staff</span><strong>{{ stageSummary.staff }} employees</strong></div>
                        <div class="ep-sal-tile"><span>Bank Pending</span><strong>{{ fmtMoney(disChannelStats.bankPendingMinor) }}</strong></div>
                        <div class="ep-sal-tile"><span>Cash Pending</span><strong>{{ fmtMoney(disChannelStats.cashPendingMinor) }}</strong></div>
                        <div class="ep-sal-tile green"><span>Tab Total Payable</span><strong>{{ fmtMoney(stageSummary.net) }}</strong></div>
                    </div>
                </div>

                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Emp. Code &amp; Status</th>
                                    <th>Employee Name</th>
                                    <th>{{ disSubTab === 'bank' ? 'Bank & IBAN' : 'Mode & Session' }}</th>
                                    <th class="number">Basic</th>
                                    <th class="number">Att. Ded.</th>
                                    <th class="number">OT</th>
                                    <th class="number">Loan Inst.</th>
                                    <th class="number">Tax / Stat / Fines</th>
                                    <th class="number">Allow. &amp; Bonus</th>
                                    <th class="number">Net Payable</th>
                                    <th class="number">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!currentStageItems.length">
                                    <td colspan="11" class="empty-state">
                                        <strong>No salaries in this distribution view</strong>
                                        <span>
                                            Complete Finance Approval in
                                            <a href="#" style="color: var(--hr-primary); font-weight: 700" @click.prevent="selectStage('fin')">Step 3 (Finance Approval)</a>
                                            to release approved salaries for distribution.
                                        </span>
                                    </td>
                                </tr>
                                <tr v-for="item in stageItemsPager.pagedItems.value" :key="item.id">
                                    <td>
                                        <strong>{{ item.employee?.employee_code }}</strong>
                                        <span
                                            class="status"
                                            :class="item.payout_status === 'DISTRIBUTED' ? 'success' : item.payout_status === 'HELD' ? 'danger' : 'warning'"
                                            style="margin-top: 2px"
                                        >
                                            {{ item.payout_status }}
                                        </span>
                                    </td>
                                    <td>
                                        <strong>{{ item.employee?.name }}</strong>
                                        <small>{{ item.employee?.department?.name || '—' }} · {{ item.employee?.designation_ref?.title || item.employee?.designation || '—' }}</small>
                                    </td>
                                    <td>
                                        <template v-if="disSubTab === 'bank'">
                                            <strong>{{ item.employee?.bank_name || 'Bank Not Set' }}</strong>
                                            <small>{{ item.employee?.iban || item.employee?.bank_account_number || '—' }}</small>
                                        </template>
                                        <template v-else>
                                            <strong>{{ item.payment_mode }}</strong>
                                            <small>{{ activeStageRun.payroll_session?.name || fmtMonth(activeStageRun.period_year, activeStageRun.period_month) }}</small>
                                        </template>
                                    </td>
                                    <td class="number">{{ fmtShort((item.base_salary_minor || 0) + (item.stipend_minor || 0)) }}</td>
                                    <td class="number" style="color: #dc2626">{{ item.attendance_deduction_minor ? '-' + fmtShort(item.attendance_deduction_minor) : '—' }}</td>
                                    <td class="number" style="color: #16a34a">{{ item.overtime_pay_minor ? '+' + fmtShort(item.overtime_pay_minor) : '—' }}</td>
                                    <td class="number" style="color: #d97706">{{ item.loan_deduction_minor ? '-' + fmtShort(item.loan_deduction_minor) : '—' }}</td>
                                    <td class="number" style="color: #dc2626">
                                        {{ (item.tax_deduction_minor + item.eobi_deduction_minor + item.pf_employee_minor + item.other_deductions_minor) ? '-' + fmtShort(item.tax_deduction_minor + item.eobi_deduction_minor + item.pf_employee_minor + item.other_deductions_minor) : '—' }}
                                    </td>
                                    <td class="number" style="color: #16a34a">
                                        {{ (item.allowances_minor + item.fuel_welfare_minor + item.bonus_arrears_minor) ? '+' + fmtShort(item.allowances_minor + item.fuel_welfare_minor + item.bonus_arrears_minor) : '—' }}
                                    </td>
                                    <td class="number"><strong>{{ fmtMoney(item.net_salary_minor) }}</strong></td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openPayslip(item)">
                                                <AppIcon name="print" :size="12" /> Slip
                                            </button>
                                            <button
                                                v-if="item.payout_status === 'PENDING'"
                                                type="button"
                                                class="hrd-btn-ghost danger-button"
                                                style="padding: 4px 8px; font-size: 12px"
                                                @click="openHold(item)"
                                            >
                                                Hold
                                            </button>
                                            <button
                                                v-else-if="item.payout_status === 'HELD'"
                                                type="button"
                                                class="hrd-btn-primary"
                                                style="padding: 4px 8px; font-size: 12px"
                                                @click="openRelease(item)"
                                            >
                                                Release
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="stageItemsPager.page.value" :last-page="stageItemsPager.lastPage.value" :total="stageItemsPager.total.value" :per-page="stageItemsPager.perPage.value" :loading="loading" @page-change="stageItemsPager.setPage" @per-page-change="stageItemsPager.setPerPage" />
                </div>
            </section>

            <!-- ==================== STEP 5: PENDING / HELD SALARIES (GROUPED BY SESSION) ==================== -->
            <section v-else-if="activeStage === 'pending'" class="hrd-card">
                <div class="hrd-card__head" style="flex-wrap: wrap; gap: 12px">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="alert" :size="16" /> Step 5: Pending &amp; Held Salaries Queue</h2>
                        <p class="hrd-card__sub">Grouped by Payroll Session — release deferred employee salaries individually with an atomic GL bank/cash payout</p>
                    </div>
                    <div class="row-actions">
                        <input v-model="stageSearch" type="search" placeholder="Search held employee..." style="width: 220px" />
                        <span class="status warning">{{ pipeline.held_items.length }} held</span>
                    </div>
                </div>
                <div class="hrd-card__body" v-if="!pendingSessionGroups.length">
                    <div class="empty-state">
                        <strong>No salaries on hold</strong>
                        <span>Any employee placed on Hold during Steps 1–4 appears here grouped by Payroll Session.</span>
                    </div>
                </div>
                <div v-else class="hrd-card__body" style="display: flex; flex-direction: column; gap: 16px">
                    <div
                        v-for="grp in pendingSessionGroups"
                        :key="grp.key"
                        style="border: 1px solid var(--hr-border); border-radius: 12px; overflow: hidden"
                    >
                        <div style="display: flex; align-items: center; justify-content: space-between; padding: 12px 16px; background: var(--hr-surface-alt); border-bottom: 1px solid var(--hr-border)">
                            <div>
                                <strong>{{ grp.sessionName }}</strong>
                                <span style="margin-left: 8px; font-size: 12.5px; color: var(--hr-muted)">{{ grp.sessionCode }} · {{ grp.runNumber }} · {{ grp.items.length }} employee(s)</span>
                            </div>
                            <strong style="color: #d97706">Remaining Held: {{ fmtMoney(grp.totalHeldMinor) }}</strong>
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Employee</th>
                                        <th>Run Stage</th>
                                        <th>Hold Reason</th>
                                        <th class="number">Basic</th>
                                        <th class="number">Net Held</th>
                                        <th class="number">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="item in grp.items" :key="item.id">
                                        <td>
                                            <strong>{{ item.employee?.name }}</strong>
                                            <small>{{ item.employee?.employee_code }} · {{ item.employee?.department?.name || '—' }} · {{ item.payment_mode }}</small>
                                        </td>
                                        <td>
                                            <span class="status" :class="stageBadge(item.payroll_run?.stage)">{{ String(item.payroll_run?.stage || '').replace('_', ' ') }}</span>
                                        </td>
                                        <td>{{ item.hold_reason || 'Held pending clearance' }}</td>
                                        <td class="number">{{ fmtShort((item.base_salary_minor || 0) + (item.stipend_minor || 0)) }}</td>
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
                                                <button
                                                    v-else
                                                    type="button"
                                                    class="hrd-btn-ghost"
                                                    style="padding: 4px 9px; font-size: 12px"
                                                    :disabled="busy"
                                                    @click="openHold(item)"
                                                >
                                                    Unhold (Ready)
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>
        </template>

        <!-- ==================== TAB 2: PAY COMPONENTS ==================== -->
        <template v-if="activeTab === 'adjustments'">
            <section class="hr-filter-card">
                <div class="hr-filter-grid-5">
                    <div class="field"><label>Year</label><input v-model.number="adjFilter.period_year" type="number" /></div>
                    <div class="field"><label>Month</label><input v-model.number="adjFilter.period_month" type="number" min="1" max="12" /></div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="adjFilter.department_id" @change="() => loadAdjustments(1)">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Category</label>
                        <select v-model="adjFilter.category" @change="() => loadAdjustments(1)">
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
                        <button type="button" class="hrd-btn-primary" style="width: 100%; justify-content: center" @click="() => loadAdjustments(1)">Filter</button>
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
                    <DataPagination
                        :page="adjustments.current_page || 1"
                        :last-page="adjustments.last_page || 1"
                        :total="adjustments.total || adjustments.data.length"
                        :per-page="adjustments.per_page || 30"
                        :show-per-page="false"
                        :loading="loading"
                        @page-change="(p) => loadAdjustments(p)"
                    />
                </div>
            </section>
        </template>

        <!-- ==================== TAB 3: EMPLOYEE LOANS & SALARY ADVANCES ==================== -->
        <template v-if="activeTab === 'loans'">
            <div class="hrd-kpis" style="grid-template-columns: repeat(4, minmax(0, 1fr))">
                <div class="hrd-kpi hrd-kpi--primary" style="cursor: default">
                    <div class="hrd-kpi__icon"><AppIcon name="payment" :size="18" /></div>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtShort(loans.summary?.active_loans_minor) }}</span>
                        <span class="hrd-kpi__label">Active Loans Receivable</span>
                        <span class="hrd-kpi__hint">{{ loans.summary?.active_loans_count || 0 }} active loan(s)</span>
                    </div>
                </div>
                <div class="hrd-kpi hrd-kpi--warning" style="cursor: default">
                    <div class="hrd-kpi__icon"><AppIcon name="calendar" :size="18" /></div>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtShort(loans.summary?.active_advances_minor) }}</span>
                        <span class="hrd-kpi__label">Active Salary Advances</span>
                        <span class="hrd-kpi__hint">{{ loans.summary?.active_advances_count || 0 }} pending advance(s)</span>
                    </div>
                </div>
                <div class="hrd-kpi hrd-kpi--success" style="cursor: default">
                    <div class="hrd-kpi__icon"><AppIcon name="report" :size="18" /></div>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtShort(loans.summary?.total_repaid_minor) }}</span>
                        <span class="hrd-kpi__label">Total Recovered (FY)</span>
                        <span class="hrd-kpi__hint">Payroll + manual cash/bank</span>
                    </div>
                </div>
                <div class="hrd-kpi hrd-kpi--info" style="cursor: default">
                    <div class="hrd-kpi__icon"><AppIcon name="customer" :size="18" /></div>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ loans.summary?.active_total_count || 0 }}</span>
                        <span class="hrd-kpi__label">Open Facilities</span>
                        <span class="hrd-kpi__hint">GL sub-ledger reconciled 1:1</span>
                    </div>
                </div>
            </div>

            <section class="hr-filter-card">
                <div class="hr-filter-grid-5">
                    <div class="field">
                        <label>Department</label>
                        <select v-model="loanFilter.department_id" @change="loanFilter.employee_id = ''; loadLoans()">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Employee</label>
                        <select v-model="loanFilter.employee_id" @change="() => loadLoans(1)">
                            <option value="">All Employees</option>
                            <option v-for="e in loanFilterEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Facility Type</label>
                        <select v-model="loanFilter.loan_type" @change="() => loadLoans(1)">
                            <option value="">Loans &amp; Advances</option>
                            <option value="LOAN">Employee Loans</option>
                            <option value="SALARY_ADVANCE">Salary Advances</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Repayment Mode</label>
                        <select v-model="loanFilter.repayment_mode" @change="() => loadLoans(1)">
                            <option value="">All Modes</option>
                            <option value="SALARY">Salary Deduction</option>
                            <option value="MANUAL">Manual Cash/Bank Only</option>
                            <option value="BOTH">Salary + Manual</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <select v-model="loanFilter.status" @change="() => loadLoans(1)">
                            <option value="">All Statuses</option>
                            <option value="ACTIVE">Active</option>
                            <option value="SETTLED">Settled</option>
                            <option value="REVERSED">Reversed</option>
                        </select>
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Employee Loans &amp; Salary Advances (GL Subledger)</h2>
                        <p class="hrd-card__sub">Disburse loans or salary advances, auto-deduct from payroll, or accept manual cash/bank repayments anytime with automatic GL posting</p>
                    </div>
                    <div class="row-actions">
                        <button type="button" class="hrd-btn-ghost" @click="openDisburseModal('SALARY_ADVANCE')"><AppIcon name="plus" :size="14" /> Salary Advance</button>
                        <button type="button" class="hrd-btn-primary" @click="openDisburseModal('LOAN')"><AppIcon name="plus" :size="14" /> Disburse Loan</button>
                    </div>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Ref #</th>
                                    <th>Employee</th>
                                    <th>Type &amp; Mode</th>
                                    <th>Disbursed</th>
                                    <th class="number">Principal</th>
                                    <th class="number">Installment</th>
                                    <th class="number">Remaining</th>
                                    <th>Progress</th>
                                    <th>Status</th>
                                    <th class="number">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!loans.data.length"><td colspan="10" class="empty-state">No employee loans or salary advances match the current filters.</td></tr>
                                <tr v-for="ln in loans.data" :key="ln.id">
                                    <td><strong>{{ ln.loan_number }}</strong><small>{{ String(ln.payment_method || '').replaceAll('_', ' ') }}</small></td>
                                    <td><strong>{{ ln.employee?.name }}</strong><small>{{ ln.employee?.employee_code }} · {{ ln.employee?.department?.name }}</small></td>
                                    <td>
                                        <span class="status" :class="ln.loan_type === 'SALARY_ADVANCE' ? 'warning' : 'info'">
                                            {{ ln.loan_type === 'SALARY_ADVANCE' ? 'Salary Advance' : 'Loan' }}
                                        </span>
                                        <small>
                                            {{ repaymentModeLabel(ln.repayment_mode) }}
                                            <template v-if="ln.target_period_year && ln.target_period_month"> · Due {{ fmtMonth(ln.target_period_year, ln.target_period_month) }}</template>
                                        </small>
                                    </td>
                                    <td>{{ String(ln.disbursed_date).slice(0, 10) }}</td>
                                    <td class="number">{{ fmtMoney(ln.principal_minor) }}</td>
                                    <td class="number">
                                        {{ ln.repayment_mode === 'MANUAL' ? 'Manual' : fmtMoney(ln.installment_minor) }}
                                    </td>
                                    <td class="number">
                                        <strong>{{ fmtMoney(ln.remaining_minor) }}</strong>
                                        <small v-if="ln.total_repaid_minor > 0">Paid {{ fmtShort(ln.total_repaid_minor) }}</small>
                                    </td>
                                    <td style="width: 110px">
                                        <div class="hr-comp-track">
                                            <div class="hr-comp-fill high" :style="{ width: Math.round(((ln.principal_minor - ln.remaining_minor) / Math.max(1, ln.principal_minor)) * 100) + '%' }"></div>
                                        </div>
                                        <small>{{ Math.round(((ln.principal_minor - ln.remaining_minor) / Math.max(1, ln.principal_minor)) * 100) }}%</small>
                                    </td>
                                    <td><span class="status" :class="ln.status === 'SETTLED' ? 'success' : ln.status === 'REVERSED' ? 'danger' : 'info'">{{ ln.status }}</span></td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button v-if="ln.status === 'ACTIVE' && ln.remaining_minor > 0" type="button" class="hrd-btn-primary" style="padding: 5px 10px" @click="openRepayModal(ln)">Pay Manually</button>
                                            <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openRepayLedger(ln)">Ledger ({{ ln.repayments_count || 0 }})</button>
                                            <button v-if="ln.status === 'ACTIVE' && ln.remaining_minor === ln.principal_minor" type="button" class="hrd-btn-ghost danger-button" style="padding: 5px 9px" @click="reverseLoan(ln)">Reverse</button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination
                        :page="loans.current_page || 1"
                        :last-page="loans.last_page || 1"
                        :total="loans.total || loans.data.length"
                        :per-page="loans.per_page || 25"
                        :loading="loading"
                        @page-change="(p) => loadLoans(p, loans.per_page || 25)"
                        @per-page-change="(s) => loadLoans(1, s)"
                    />
                </div>
            </section>
        </template>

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

        <!-- Stage 1 Edit Deduction / Overtime Modal -->
        <div v-if="showEditItemModal && editTargetItem" class="modal-backdrop" @click.self="showEditItemModal = false">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Step 1 · Salary Adjustment</span>
                        <strong>{{ editTargetItem.employee?.name }} ({{ editTargetItem.employee?.employee_code }})</strong>
                    </div>
                    <button class="secondary icon-only" @click="showEditItemModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitEditStageOneItem">
                    <div class="ep-salary-tiles" style="grid-template-columns: 1fr 1fr; margin-bottom: 14px">
                        <div class="ep-sal-tile"><span>Basic Salary</span><strong>{{ fmtMoney(editTargetItem.base_salary_minor) }}</strong></div>
                        <div class="ep-sal-tile green"><span>Current Payable</span><strong>{{ fmtMoney(editTargetItem.net_salary_minor) }}</strong></div>
                    </div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Deductible Days</label>
                            <input v-model.number="editItemForm.deductible_days" type="number" min="0" max="31" step="0.5" required />
                        </div>
                        <div class="field">
                            <label>Approved Overtime (minutes)</label>
                            <input v-model.number="editItemForm.overtime_minutes" type="number" min="0" max="10000" step="15" required />
                        </div>
                        <div class="field" style="grid-column: span 2">
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer">
                                <input v-model="editItemForm.hold" type="checkbox" style="width: auto" />
                                Place this employee's salary on Hold (routes to Step 5 Pending Salaries)
                            </label>
                        </div>
                        <div v-if="editItemForm.hold" class="field" style="grid-column: span 2">
                            <label>Hold Reason</label>
                            <input v-model="editItemForm.hold_reason" placeholder="Reason for holding salary" />
                        </div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showEditItemModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Recalculate &amp; Save</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Distribute Modal -->
        <div v-if="showDistributeModal" class="modal-backdrop" @click.self="showDistributeModal = false">
            <div class="detail-modal" style="max-width: 460px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Step 4 · {{ distForm.payment_mode_filter === 'BANK' ? 'Bank Distribution' : distForm.payment_mode_filter === 'CASH' ? 'Cash Distribution' : 'Full Batch Distribution' }} (GL)</span>
                        <strong>Distribute {{ distributeTargetRun?.run_number }}</strong>
                    </div>
                    <button class="secondary icon-only" @click="showDistributeModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitDistribute">
                    <p style="font-size: 13px; color: var(--hr-muted); margin: 0 0 12px">
                        <template v-if="distForm.payment_mode_filter === 'BANK'">
                            Disburses all pending <strong>BANK</strong> employees and posts DR Net Salary Payable / CR Bank. Cash and Held employees remain untouched.
                        </template>
                        <template v-else-if="distForm.payment_mode_filter === 'CASH'">
                            Disburses all pending <strong>CASH</strong> employees and posts DR Net Salary Payable / CR Cash. Bank and Held employees remain untouched.
                        </template>
                        <template v-else>
                            Disburses all remaining non-held pending salaries and posts DR Net Salary Payable / CR Bank or Cash. Held salaries stay safely queued in Step 5.
                        </template>
                    </p>
                    <div class="field" style="margin-bottom: 10px">
                        <label>Distribution Channel</label>
                        <select v-model="distForm.payment_mode_filter" @change="distForm.payment_method = distForm.payment_mode_filter === 'CASH' ? 'cash' : 'bank_transfer'">
                            <option value="ALL">All Pending Employees (Bank + Cash)</option>
                            <option value="BANK">Bank Mode Employees Only</option>
                            <option value="CASH">Cash Mode Employees Only</option>
                        </select>
                    </div>
                    <div class="field" style="margin-bottom: 10px">
                        <label>GL Payment Account *</label>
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

        <!-- Disburse Employee Loan / Salary Advance Modal (Cascading Dept -> Employee) -->
        <div v-if="showLoanModal" class="modal-backdrop" @click.self="showLoanModal = false">
            <div class="detail-modal" style="max-width: 580px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">GL Disbursement</span>
                        <strong>{{ loanForm.loan_type === 'SALARY_ADVANCE' ? 'Give Salary Advance (GL)' : 'Disburse Employee Loan (GL)' }}</strong>
                    </div>
                    <button class="secondary icon-only" @click="showLoanModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitLoan">
                    <div class="ep-pills" style="margin-bottom: 14px">
                        <button type="button" :class="{ active: loanForm.loan_type === 'LOAN' }" @click="loanForm.loan_type = 'LOAN'; onLoanTypeChange()">Employee Loan (Multi-Month)</button>
                        <button type="button" :class="{ active: loanForm.loan_type === 'SALARY_ADVANCE' }" @click="loanForm.loan_type = 'SALARY_ADVANCE'; onLoanTypeChange()">Salary Advance (Short-Term)</button>
                    </div>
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
                        <div class="field">
                            <label>Repayment Mode *</label>
                            <select v-model="loanForm.repayment_mode">
                                <option value="SALARY">Auto-Deduct in Salary (manual payoff also allowed)</option>
                                <option value="BOTH">Both — Salary Deduction &amp; Manual Cash/Bank</option>
                                <option value="MANUAL">Manual Cash / Bank Repayment Only (skip payroll)</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Disbursement Channel *</label>
                            <select v-model="loanForm.payment_method">
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="cash">Cash</option>
                            </select>
                        </div>
                        <div class="field"><label>Disbursed Date *</label><input v-model="loanForm.disbursed_date" type="date" required /></div>
                        <div class="field">
                            <label>{{ loanForm.loan_type === 'SALARY_ADVANCE' ? 'Advance Amount (PKR) *' : 'Loan Principal (PKR) *' }}</label>
                            <input
                                v-model.number="loanForm.principal"
                                type="number"
                                min="1"
                                step="0.01"
                                required
                                @input="loanForm.loan_type === 'SALARY_ADVANCE' && (loanForm.installment = loanForm.principal)"
                            />
                        </div>
                        <div v-if="loanForm.repayment_mode !== 'MANUAL'" class="field">
                            <label>Monthly Salary Deduction (PKR) *</label>
                            <input v-model.number="loanForm.installment" type="number" min="1" :max="loanForm.principal" step="0.01" required />
                        </div>
                        <template v-if="loanForm.loan_type === 'SALARY_ADVANCE'">
                            <div class="field">
                                <label>Recovery Salary Month</label>
                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px">
                                    <input v-model.number="loanForm.target_period_year" type="number" min="2020" max="2050" placeholder="Year" />
                                    <input v-model.number="loanForm.target_period_month" type="number" min="1" max="12" placeholder="Month" />
                                </div>
                            </div>
                        </template>
                        <div class="field" style="grid-column: span 2"><label>Notes / Reference</label><input v-model="loanForm.notes" placeholder="Reason / approval reference" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showLoanModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">
                            {{ loanForm.loan_type === 'SALARY_ADVANCE' ? 'Disburse Advance & Post GL' : 'Disburse Loan & Post GL' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Record Manual Cash / Bank Loan Repayment Modal -->
        <div v-if="showRepayModal && repayTarget" class="modal-backdrop" @click.self="showRepayModal = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Manual Repayment (DR Cash/Bank · CR Employee Receivable)</span>
                        <strong>{{ repayTarget.loan_number }} — {{ repayTarget.employee?.name }}</strong>
                    </div>
                    <button class="secondary icon-only" @click="showRepayModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitManualRepayment">
                    <div class="ep-salary-tiles" style="grid-template-columns: 1fr 1fr; margin-bottom: 14px">
                        <div class="ep-sal-tile">
                            <span>Remaining Balance</span>
                            <strong>{{ fmtMoney(repayTarget.remaining_minor) }}</strong>
                        </div>
                        <div class="ep-sal-tile green">
                            <span>Already Repaid</span>
                            <strong>{{ fmtMoney(repayTarget.total_repaid_minor) }}</strong>
                        </div>
                    </div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Repayment Date *</label>
                            <input v-model="repayForm.repayment_date" type="date" required />
                        </div>
                        <div class="field">
                            <label>Payment Method *</label>
                            <select v-model="repayForm.payment_method">
                                <option value="cash">Cash Received</option>
                                <option value="bank_transfer">Bank Transfer / Deposit</option>
                                <option value="card">Card</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Amount Received (PKR) *</label>
                            <input v-model.number="repayForm.amount" type="number" min="1" :max="repayTarget.remaining_minor / 100" step="0.01" required />
                        </div>
                        <div class="field" style="display: flex; align-items: flex-end">
                            <button type="button" class="hrd-btn-ghost" style="width: 100%" @click="repayForm.amount = Number((repayTarget.remaining_minor / 100).toFixed(2))">
                                Fill Full Balance ({{ fmtShort(repayTarget.remaining_minor) }})
                            </button>
                        </div>
                        <div class="field" style="grid-column: span 2">
                            <label>Receipt / Slip Reference #</label>
                            <input v-model="repayForm.reference_number" placeholder="e.g. CASH-RCPT-442 / Bank Deposit Slip" />
                        </div>
                        <div class="field" style="grid-column: span 2">
                            <label>Notes</label>
                            <input v-model="repayForm.notes" placeholder="Early partial/full payoff received from employee" />
                        </div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showRepayModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Record Repayment &amp; Post GL</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Repayment History Ledger Modal (Manual + Payroll Deductions) -->
        <div v-if="showRepayLedgerModal" class="modal-backdrop" @click.self="showRepayLedgerModal = false">
            <div class="detail-modal" style="max-width: 780px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Loan &amp; Advance Recovery Ledger</span>
                        <strong>{{ repayLedgerData?.loan?.loan_number || 'Loading…' }} — {{ repayLedgerData?.loan?.employee?.name || '' }}</strong>
                    </div>
                    <div class="row-actions">
                        <button
                            v-if="repayLedgerData?.loan?.status === 'ACTIVE' && repayLedgerData?.loan?.remaining_minor > 0"
                            type="button"
                            class="hrd-btn-primary"
                            @click="openRepayModal(repayLedgerData.loan)"
                        >
                            Record Manual Payment
                        </button>
                        <button class="secondary icon-only" @click="showRepayLedgerModal = false"><AppIcon name="close" :size="14" /></button>
                    </div>
                </div>
                <div class="hr-modal-body">
                    <div v-if="repayLedgerLoading" class="empty-state">Loading repayment history…</div>
                    <template v-else-if="repayLedgerData">
                        <div class="ep-salary-tiles" style="grid-template-columns: repeat(3, 1fr)">
                            <div class="ep-sal-tile"><span>Principal</span><strong>{{ fmtMoney(repayLedgerData.loan.principal_minor) }}</strong></div>
                            <div class="ep-sal-tile green"><span>Total Repaid</span><strong>{{ fmtMoney(repayLedgerData.loan.total_repaid_minor) }}</strong></div>
                            <div class="ep-sal-tile indigo"><span>Remaining</span><strong>{{ fmtMoney(repayLedgerData.loan.remaining_minor) }}</strong></div>
                        </div>
                        <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 10px">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Receipt #</th>
                                        <th>Date</th>
                                        <th>Channel</th>
                                        <th>Reference / Run</th>
                                        <th class="number">Amount</th>
                                        <th>Status</th>
                                        <th class="number">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="rep in repayLedgerData.repayments" :key="rep.id">
                                        <td><strong>{{ rep.repayment_number }}</strong><small v-if="rep.gl_transaction?.transaction_number">{{ rep.gl_transaction.transaction_number }}</small></td>
                                        <td>{{ String(rep.repayment_date).slice(0, 10) }}</td>
                                        <td>
                                            <span class="status" :class="rep.source === 'MANUAL' ? 'success' : 'info'">
                                                {{ rep.source === 'MANUAL' ? 'Manual (' + String(rep.payment_method).replaceAll('_', ' ') + ')' : 'Payroll Deduction' }}
                                            </span>
                                        </td>
                                        <td>{{ rep.payroll_run?.run_number || rep.reference_number || '—' }}<small v-if="rep.notes">{{ rep.notes }}</small></td>
                                        <td class="number"><strong>{{ fmtMoney(rep.amount_minor) }}</strong></td>
                                        <td><span class="status" :class="rep.status === 'POSTED' ? 'success' : 'danger'">{{ rep.status }}</span></td>
                                        <td class="number">
                                            <button
                                                v-if="rep.source === 'MANUAL' && rep.status === 'POSTED'"
                                                type="button"
                                                class="hrd-btn-ghost danger-button"
                                                style="padding: 4px 8px"
                                                :disabled="busy"
                                                @click="reverseManualRepayment(rep)"
                                            >
                                                Reverse
                                            </button>
                                        </td>
                                    </tr>
                                    <tr v-if="!repayLedgerData.repayments?.length">
                                        <td colspan="7" class="empty-state">No repayments or salary deductions recorded yet.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</template>
