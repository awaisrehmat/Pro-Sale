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
const today = localDateString();

const activeTab = ref(['ledger', 'milestones'].includes(route.query.tab) ? route.query.tab : 'projects');
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const canPostGl = computed(() => can('gl.manual_journal'));
const canReverseGl = computed(() => can('gl.reverse'));

const summary = ref({
    active_count: 0,
    completed_count: 0,
    total_contract_minor: 0,
    total_budget_minor: 0,
    total_revenue_minor: 0,
    total_cost_minor: 0,
    net_profit_minor: 0,
    overall_margin_percent: 0,
});
const projects = ref([]);
const entries = ref([]);
const milestones = ref([]);
const lookups = ref({ customers: [], suppliers: [], departments: [], locations: [], employees: [] });

const projectsPager = useClientPagination(projects, 15);
const entriesPager = useClientPagination(entries, 15);
const milestonesPager = useClientPagination(milestones, 15);

const filters = reactive({
    department_id: '',
    customer_id: '',
    project_type: '',
    status: '',
    project_id: '',
    entry_type: '',
    search: '',
});

// Modal 1: Create / Edit Project
const showProjectModal = ref(false);
const editingProjectId = ref(null);
const projectForm = reactive({
    project_code: '',
    name: '',
    project_type: 'CLIENT_CONTRACT',
    customer_id: '',
    department_id: '',
    manager_employee_id: '',
    location_id: '',
    start_date: today,
    target_end_date: '',
    contract_value: 0,
    budget_cost: 0,
    progress_percent: 0,
    status: 'ACTIVE',
    description: '',
});

// Modal 2: Post Project Cost or Revenue Entry (GL)
const showEntryModal = ref(false);
const entryTargetProject = ref(null);
const entryForm = reactive({
    project_id: '',
    entry_type: 'COST',
    category: 'MATERIAL',
    entry_date: today,
    description: '',
    amount: '',
    payment_method: 'bank_transfer',
    supplier_id: '',
    employee_id: '',
    reference_no: '',
});

// Modal 3: Add Milestone
const showMsModal = ref(false);
const msForm = reactive({
    project_id: '',
    title: '',
    due_date: '',
    weight_percent: 25,
    billing_amount: 0,
    notes: '',
});

// Modal 4: Bill Milestone (GL)
const showBillMsModal = ref(false);
const billMsTarget = ref(null);
const billMsForm = reactive({
    billing_date: today,
    amount: '',
    payment_method: 'ar_invoice',
    reference_no: '',
});

watch(
    () => route.query.tab,
    (t) => {
        activeTab.value = ['ledger', 'milestones'].includes(String(t || '')) ? String(t) : 'projects';
    }
);

function switchTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/accounting/projects', query: tab === 'projects' ? {} : { tab } });
}

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtShort = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');

const statusBadge = (st) => {
    if (['ACTIVE', 'COMPLETED', 'BILLED', 'POSTED'].includes(st)) return 'success';
    if (['PLANNING', 'IN_PROGRESS'].includes(st)) return 'info';
    if (['ON_HOLD', 'PENDING'].includes(st)) return 'warning';
    return 'danger';
};

async function loadOverview() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/gl/projects/overview', { params });
        const d = res.data.data || {};
        summary.value = d.summary || summary.value;
        projects.value = d.projects || [];
        entries.value = d.entries || [];
        milestones.value = d.milestones || [];
        lookups.value = d.lookups || lookups.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load projects & cost centers.';
    } finally {
        loading.value = false;
    }
}

function resetFilters() {
    Object.assign(filters, { department_id: '', customer_id: '', project_type: '', status: '', project_id: '', entry_type: '', search: '' });
    loadOverview();
}

function openProjectModal(p = null) {
    editingProjectId.value = p ? p.id : null;
    Object.assign(projectForm, {
        project_code: p?.project_code || '',
        name: p?.name || '',
        project_type: p?.project_type || 'CLIENT_CONTRACT',
        customer_id: p?.customer_id || '',
        department_id: p?.department_id || '',
        manager_employee_id: p?.manager_employee_id || '',
        location_id: p?.location_id || lookups.value.locations[0]?.id || '',
        start_date: p?.start_date ? fmtDate(p.start_date) : today,
        target_end_date: p?.target_end_date ? fmtDate(p.target_end_date) : '',
        contract_value: p ? Number((p.contract_value_minor || 0) / 100) : 0,
        budget_cost: p ? Number((p.budget_cost_minor || 0) / 100) : 0,
        progress_percent: p?.progress_percent || 0,
        status: p?.status || 'ACTIVE',
        description: p?.description || '',
    });
    showProjectModal.value = true;
}

async function submitProject() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...projectForm };
        for (const k of ['project_code', 'customer_id', 'department_id', 'manager_employee_id', 'location_id', 'target_end_date']) {
            if (payload[k] === '') payload[k] = null;
        }
        const res = editingProjectId.value
            ? await api.put(`/gl/projects/${editingProjectId.value}`, payload)
            : await api.post('/gl/projects', payload);
        success.value = res.data.message;
        showProjectModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save project.';
    } finally {
        busy.value = false;
    }
}

function openEntryModal(p = null, type = 'COST') {
    entryTargetProject.value = p;
    Object.assign(entryForm, {
        project_id: p?.id || projects.value[0]?.id || '',
        entry_type: type,
        category: type === 'REVENUE' ? 'MILESTONE_BILLING' : 'MATERIAL',
        entry_date: today,
        description: '',
        amount: '',
        payment_method: type === 'REVENUE' && p?.customer_id ? 'ar_invoice' : 'bank_transfer',
        supplier_id: '',
        employee_id: '',
        reference_no: '',
    });
    showEntryModal.value = true;
}

function onEntryTypeChange() {
    entryForm.category = entryForm.entry_type === 'REVENUE' ? 'MILESTONE_BILLING' : 'MATERIAL';
    entryForm.payment_method = entryForm.entry_type === 'REVENUE' ? 'bank_transfer' : 'bank_transfer';
}

async function submitEntry() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            ...entryForm,
            supplier_id: entryForm.supplier_id || null,
            employee_id: entryForm.employee_id || null,
        };
        const res = await api.post(`/gl/projects/${entryForm.project_id}/entries`, payload);
        success.value = res.data.message;
        showEntryModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to post project entry.';
    } finally {
        busy.value = false;
    }
}

async function reverseEntry(e) {
    const reason = prompt(`Enter reversal reason for ${e.entry_number}:`);
    if (!reason) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/gl/projects/entries/${e.id}/reverse`, { reason });
        success.value = res.data.message;
        await loadOverview();
    } catch (err) {
        error.value = err.response?.data?.message || 'Unable to reverse entry.';
    } finally {
        busy.value = false;
    }
}

function openMsModal(p = null) {
    Object.assign(msForm, {
        project_id: p?.id || projects.value[0]?.id || '',
        title: '',
        due_date: '',
        weight_percent: 25,
        billing_amount: 0,
        notes: '',
    });
    showMsModal.value = true;
}

async function submitMilestone() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...msForm, due_date: msForm.due_date || null };
        const res = await api.post(`/gl/projects/${msForm.project_id}/milestones`, payload);
        success.value = res.data.message;
        showMsModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to add milestone.';
    } finally {
        busy.value = false;
    }
}

async function markMilestoneComplete(ms) {
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/gl/projects/milestones/${ms.id}/status`, { status: 'COMPLETED' });
        success.value = res.data.message;
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to update milestone.';
    } finally {
        busy.value = false;
    }
}

function openBillMsModal(ms) {
    billMsTarget.value = ms;
    Object.assign(billMsForm, {
        billing_date: today,
        amount: Number(((ms.billing_amount_minor || 0) / 100).toFixed(2)),
        payment_method: ms.project?.customer_id ? 'ar_invoice' : 'bank_transfer',
        reference_no: `MS-${ms.id}`,
    });
    showBillMsModal.value = true;
}

async function submitBillMilestone() {
    if (!billMsTarget.value) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post(`/gl/projects/milestones/${billMsTarget.value.id}/bill`, billMsForm);
        success.value = res.data.message;
        showBillMsModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to bill milestone.';
    } finally {
        busy.value = false;
    }
}

async function openProjectPdf(p) {
    try {
        const res = await api.get(`/gl/projects/${p.id}/pdf`, { responseType: 'blob' });
        window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
    } catch {
        error.value = 'Unable to generate Project Profitability PDF.';
    }
}

onMounted(loadOverview);
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="briefcase" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Project Management &amp; Cost Center Profitability</h1>
                    <p class="hrd-toolbar__sub">
                        Contract budgets, weighted milestone billing, project cost/revenue GL allocation, live margin analytics &amp; P&amp;L statements (PDF)
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button v-if="canPostGl" type="button" class="hrd-btn-ghost" @click="openMsModal(null)">
                    <AppIcon name="plus" :size="14" /> Add Milestone
                </button>
                <button v-if="canPostGl" type="button" class="hrd-btn-ghost" @click="openEntryModal(null, 'COST')">
                    <AppIcon name="payment" :size="14" /> Post Cost / Revenue (GL)
                </button>
                <button v-if="canPostGl" type="button" class="hrd-btn-primary" @click="openProjectModal(null)">
                    <AppIcon name="plus" :size="14" /> New Project
                </button>
            </div>
        </section>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 5 Executive KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(185px, 1fr))">
            <div class="hrd-kpi hrd-kpi--primary" @click="switchTab('projects')">
                <span class="hrd-kpi__icon"><AppIcon name="briefcase" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.active_count }}</span>
                    <span class="hrd-kpi__label">Active Projects</span>
                    <span class="hrd-kpi__hint">{{ summary.completed_count }} completed</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--indigo" @click="switchTab('projects')">
                <span class="hrd-kpi__icon"><AppIcon name="file" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.total_contract_minor) }}</span>
                    <span class="hrd-kpi__label">Total Contract Value</span>
                    <span class="hrd-kpi__hint">Budget Cost {{ fmtShort(summary.total_budget_minor) }}</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--success" @click="switchTab('ledger')">
                <span class="hrd-kpi__icon"><AppIcon name="payment" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.total_revenue_minor) }}</span>
                    <span class="hrd-kpi__label">Billed Revenue (GL)</span>
                    <span class="hrd-kpi__hint">Posted to Sales Revenue</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--warning" @click="switchTab('ledger')">
                <span class="hrd-kpi__icon"><AppIcon name="ledger" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.total_cost_minor) }}</span>
                    <span class="hrd-kpi__label">Actual Costs (GL)</span>
                    <span class="hrd-kpi__hint">Material, labor &amp; overhead</span>
                </div>
            </div>
            <div class="hrd-kpi" :class="summary.net_profit_minor >= 0 ? 'hrd-kpi--success' : 'hrd-kpi--danger'" @click="switchTab('projects')">
                <span class="hrd-kpi__icon"><AppIcon name="report" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.net_profit_minor) }}</span>
                    <span class="hrd-kpi__label">Net Project Profit</span>
                    <span class="hrd-kpi__hint">Margin: {{ summary.overall_margin_percent }}%</span>
                </div>
            </div>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: activeTab === 'projects' }" @click="switchTab('projects')">
                <AppIcon name="briefcase" :size="14" /> Projects &amp; Profitability ({{ projects.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'ledger' }" @click="switchTab('ledger')">
                <AppIcon name="ledger" :size="14" /> Cost &amp; Revenue GL Ledger ({{ entries.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'milestones' }" @click="switchTab('milestones')">
                <AppIcon name="award" :size="14" /> Milestones &amp; Billing ({{ milestones.length }})
            </button>
        </div>

        <!-- Filter Card -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Projects &amp; Cost Centers</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadOverview">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadOverview">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Client / Customer</label>
                    <select v-model="filters.customer_id" @change="loadOverview">
                        <option value="">All Clients</option>
                        <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                </div>
                <div v-if="activeTab !== 'projects'" class="field">
                    <label>Project</label>
                    <select v-model="filters.project_id" @change="loadOverview">
                        <option value="">All Projects</option>
                        <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.project_code }} — {{ p.name }}</option>
                    </select>
                </div>
                <div v-if="activeTab === 'projects'" class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadOverview">
                        <option value="">All Statuses</option>
                        <option value="PLANNING">Planning</option>
                        <option value="ACTIVE">Active</option>
                        <option value="ON_HOLD">On Hold</option>
                        <option value="COMPLETED">Completed</option>
                        <option value="CANCELLED">Cancelled</option>
                    </select>
                </div>
                <div v-if="activeTab === 'ledger'" class="field">
                    <label>Entry Type</label>
                    <select v-model="filters.entry_type" @change="loadOverview">
                        <option value="">Costs &amp; Revenue</option>
                        <option value="COST">Costs Only</option>
                        <option value="REVENUE">Revenue Only</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="Project code, name..." @keyup.enter="loadOverview" />
                </div>
            </div>
        </section>

        <!-- ==================== TAB 1: PROJECTS & PROFITABILITY ==================== -->
        <section v-if="activeTab === 'projects'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Projects &amp; Cost Center P&amp;L ({{ projects.length }})</h2>
                    <p class="hrd-card__sub">Real-time contract value, cost budget utilization, GL revenue/cost actuals, net profit, and margin %</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading projects...</span></div>
                <div v-else-if="!projects.length" class="empty-state">
                    <strong>No projects created yet.</strong>
                    <span>Click "New Project" above to establish a client contract or internal cost center.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Project &amp; Client</th>
                                <th>Dept &amp; Manager</th>
                                <th class="number">Contract / Budget</th>
                                <th class="number">Billed Revenue</th>
                                <th class="number">Actual Cost</th>
                                <th class="number">Profit &amp; Margin</th>
                                <th>Progress</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in projectsPager.pagedItems.value" :key="p.id">
                                <td>
                                    <strong>{{ p.name }}</strong>
                                    <small>{{ p.project_code }} · {{ p.customer?.name || 'Internal' }} · {{ p.project_type.replaceAll('_', ' ') }}</small>
                                </td>
                                <td>
                                    <strong>{{ p.department?.name || 'General' }}</strong>
                                    <small>{{ p.manager ? `PM: ${p.manager.name}` : 'Unassigned' }}</small>
                                </td>
                                <td class="number">
                                    <strong>{{ fmtShort(p.contract_value_minor) }}</strong>
                                    <small>Budget {{ fmtShort(p.budget_cost_minor) }} ({{ p.budget_used_percent }}% used)</small>
                                </td>
                                <td class="number" style="color: #16a34a"><strong>{{ fmtMoney(p.actual_revenue_minor) }}</strong></td>
                                <td class="number" style="color: #d97706"><strong>{{ fmtMoney(p.actual_cost_minor) }}</strong></td>
                                <td class="number">
                                    <strong :style="{ color: p.net_profit_minor >= 0 ? '#16a34a' : '#dc2626' }">
                                        {{ p.net_profit_minor >= 0 ? '+' : '' }}{{ fmtMoney(p.net_profit_minor) }}
                                    </strong>
                                    <small>Margin {{ p.margin_percent }}%</small>
                                </td>
                                <td style="min-width: 100px">
                                    <div class="hr-comp-track">
                                        <div class="hr-comp-fill high" :style="{ width: (p.progress_percent || 0) + '%' }"></div>
                                    </div>
                                    <small>{{ p.progress_percent || 0 }}% · {{ p.milestones_count || 0 }} ms</small>
                                </td>
                                <td><span class="status" :class="statusBadge(p.status)">{{ p.status }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openProjectPdf(p)">
                                            <AppIcon name="print" :size="12" /> P&amp;L PDF
                                        </button>
                                        <button v-if="canPostGl" type="button" class="hrd-btn-primary" style="padding: 4px 8px; font-size: 12px" @click="openEntryModal(p, 'COST')">+ Cost</button>
                                        <button v-if="canPostGl" type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openProjectModal(p)">Edit</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="projectsPager.page.value"
                    :last-page="projectsPager.lastPage.value"
                    :total="projectsPager.total.value"
                    :per-page="projectsPager.perPage.value"
                    :loading="loading"
                    @page-change="projectsPager.setPage"
                    @per-page-change="projectsPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== TAB 2: COST & REVENUE GL LEDGER ==================== -->
        <section v-else-if="activeTab === 'ledger'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Project Cost &amp; Revenue GL Ledger ({{ entries.length }})</h2>
                    <p class="hrd-card__sub">Every cost and revenue entry posts an atomic balanced journal to General Ledger with full reversal support</p>
                </div>
                <button v-if="canPostGl" type="button" class="hrd-btn-primary" @click="openEntryModal(null, 'COST')">
                    <AppIcon name="plus" :size="14" /> Post Cost / Revenue (GL)
                </button>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="!entries.length" class="empty-state">No project cost or revenue entries recorded yet.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Entry # &amp; Date</th>
                                <th>Project</th>
                                <th>Type &amp; Category</th>
                                <th>Description</th>
                                <th>GL Voucher</th>
                                <th class="number">Amount</th>
                                <th>Status</th>
                                <th class="number">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="e in entriesPager.pagedItems.value" :key="e.id">
                                <td><strong>{{ e.entry_number }}</strong><small>{{ fmtDate(e.entry_date) }}</small></td>
                                <td><strong>{{ e.project?.project_code }}</strong><small>{{ e.project?.name }}</small></td>
                                <td>
                                    <span class="status" :class="e.entry_type === 'REVENUE' ? 'success' : 'warning'">{{ e.entry_type }}</span>
                                    <small>{{ e.category.replaceAll('_', ' ') }} · {{ e.payment_method.replaceAll('_', ' ') }}</small>
                                </td>
                                <td style="white-space: normal; max-width: 280px">{{ e.description }}</td>
                                <td>{{ e.gl_transaction?.journal_number || '—' }}</td>
                                <td class="number" :style="{ color: e.entry_type === 'REVENUE' ? '#16a34a' : '#dc2626', fontWeight: 700 }">
                                    {{ e.entry_type === 'REVENUE' ? '+' : '-' }}{{ fmtMoney(e.amount_minor) }}
                                </td>
                                <td><span class="status" :class="statusBadge(e.status)">{{ e.status }}</span></td>
                                <td class="number">
                                    <button v-if="canReverseGl && e.status === 'POSTED'" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="reverseEntry(e)">Reverse</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="entriesPager.page.value"
                    :last-page="entriesPager.lastPage.value"
                    :total="entriesPager.total.value"
                    :per-page="entriesPager.perPage.value"
                    @page-change="entriesPager.setPage"
                    @per-page-change="entriesPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== TAB 3: MILESTONES & BILLING ==================== -->
        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Project Milestones &amp; Progress Billing ({{ milestones.length }})</h2>
                    <p class="hrd-card__sub">Completing or billing weighted milestones automatically updates project progress % and posts GL revenue</p>
                </div>
                <button v-if="canPostGl" type="button" class="hrd-btn-primary" @click="openMsModal(null)">
                    <AppIcon name="plus" :size="14" /> Add Milestone
                </button>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="!milestones.length" class="empty-state">No milestones defined yet.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Project</th>
                                <th>Milestone Title</th>
                                <th>Due Date</th>
                                <th class="number">Weight</th>
                                <th class="number">Billing Amount</th>
                                <th>Status &amp; GL</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="m in milestonesPager.pagedItems.value" :key="m.id">
                                <td><strong>{{ m.project?.project_code }}</strong><small>{{ m.project?.name }}</small></td>
                                <td><strong>{{ m.title }}</strong><small v-if="m.notes">{{ m.notes }}</small></td>
                                <td>{{ fmtDate(m.due_date) }}<small v-if="m.completed_date">Done {{ fmtDate(m.completed_date) }}</small></td>
                                <td class="number"><strong>{{ m.weight_percent }}%</strong></td>
                                <td class="number"><strong>{{ fmtMoney(m.billing_amount_minor) }}</strong></td>
                                <td>
                                    <span class="status" :class="statusBadge(m.status)">{{ m.status }}</span>
                                    <small v-if="m.gl_transaction">{{ m.gl_transaction.journal_number }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="canPostGl && ['PENDING', 'IN_PROGRESS'].includes(m.status)" type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="markMilestoneComplete(m)">Mark Complete</button>
                                        <button v-if="canPostGl && m.status !== 'BILLED'" type="button" class="hrd-btn-primary" style="padding: 4px 9px; font-size: 12px" @click="openBillMsModal(m)">Bill (GL)</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="milestonesPager.page.value"
                    :last-page="milestonesPager.lastPage.value"
                    :total="milestonesPager.total.value"
                    :per-page="milestonesPager.perPage.value"
                    @page-change="milestonesPager.setPage"
                    @per-page-change="milestonesPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== MODAL 1: CREATE / EDIT PROJECT ==================== -->
        <div v-if="showProjectModal" class="modal-backdrop" @click.self="showProjectModal = false">
            <div class="detail-modal" style="max-width: 700px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Cost Center / Contract</span><strong>{{ editingProjectId ? 'Edit Project' : 'Create New Project' }}</strong></div>
                    <button type="button" class="secondary icon-only" @click="showProjectModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitProject">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Project Name *</label><input v-model="projectForm.name" required placeholder="e.g. Warehouse Solar Expansion Phase 1" /></div>
                        <div class="field"><label>Project Code (blank = auto)</label><input v-model="projectForm.project_code" placeholder="Auto e.g. PRJ-2026-0001" /></div>
                        <div class="field">
                            <label>Project Type *</label>
                            <select v-model="projectForm.project_type" required>
                                <option value="CLIENT_CONTRACT">Client Contract (Billable)</option>
                                <option value="INTERNAL_CAPEX">Internal Capex</option>
                                <option value="OPERATIONAL">Operational Initiative</option>
                                <option value="REAL_ESTATE">Real Estate / Construction</option>
                                <option value="R_AND_D">R&amp;D</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Client / Customer</label>
                            <select v-model="projectForm.customer_id">
                                <option value="">Internal / No Customer</option>
                                <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Department</label>
                            <select v-model="projectForm.department_id">
                                <option value="">General</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Project Manager</label>
                            <select v-model="projectForm.manager_employee_id">
                                <option value="">Unassigned</option>
                                <option v-for="e in lookups.employees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field"><label>Start Date *</label><input v-model="projectForm.start_date" type="date" required /></div>
                        <div class="field"><label>Target End Date</label><input v-model="projectForm.target_end_date" type="date" /></div>
                        <div class="field"><label>Contract Value (PKR)</label><input v-model.number="projectForm.contract_value" type="number" min="0" step="0.01" /></div>
                        <div class="field"><label>Approved Cost Budget (PKR)</label><input v-model.number="projectForm.budget_cost" type="number" min="0" step="0.01" /></div>
                        <div class="field">
                            <label>Status</label>
                            <select v-model="projectForm.status">
                                <option value="PLANNING">Planning</option>
                                <option value="ACTIVE">Active</option>
                                <option value="ON_HOLD">On Hold</option>
                                <option value="COMPLETED">Completed</option>
                                <option value="CANCELLED">Cancelled</option>
                            </select>
                        </div>
                        <div class="field"><label>Manual Progress (%)</label><input v-model.number="projectForm.progress_percent" type="number" min="0" max="100" /></div>
                        <div class="field" style="grid-column: span 2"><label>Scope &amp; Deliverables</label><textarea v-model="projectForm.description" rows="2"></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showProjectModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">{{ editingProjectId ? 'Save Project' : 'Create Project' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 2: POST COST / REVENUE (GL) ==================== -->
        <div v-if="showEntryModal" class="modal-backdrop" @click.self="showEntryModal = false">
            <div class="detail-modal" style="max-width: 600px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Double-Entry Project Posting</span><strong>Post Project Cost or Revenue (GL)</strong></div>
                    <button type="button" class="secondary icon-only" @click="showEntryModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitEntry">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field" style="grid-column: span 2">
                            <label>Project *</label>
                            <select v-model="entryForm.project_id" required>
                                <option value="">Select Project</option>
                                <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.project_code }} — {{ p.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Entry Type *</label>
                            <select v-model="entryForm.entry_type" required @change="onEntryTypeChange">
                                <option value="COST">Project Cost (Expense)</option>
                                <option value="REVENUE">Project Revenue (Billing)</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Category *</label>
                            <select v-model="entryForm.category" required>
                                <template v-if="entryForm.entry_type === 'COST'">
                                    <option value="MATERIAL">Materials &amp; Supplies</option>
                                    <option value="LABOR">Labor / Site Staff</option>
                                    <option value="SUBCONTRACTOR">Subcontractor</option>
                                    <option value="EQUIPMENT">Equipment Rental</option>
                                    <option value="OVERHEAD">Project Overhead</option>
                                    <option value="OTHER">Other Cost</option>
                                </template>
                                <template v-else>
                                    <option value="MILESTONE_BILLING">Milestone Billing</option>
                                    <option value="RETAINER">Retainer / Advance</option>
                                    <option value="OTHER">Other Revenue</option>
                                </template>
                            </select>
                        </div>
                        <div class="field"><label>Posting Date *</label><input v-model="entryForm.entry_date" type="date" required /></div>
                        <div class="field"><label>Amount (PKR) *</label><input v-model.number="entryForm.amount" type="number" min="1" step="0.01" required /></div>
                        <div class="field">
                            <label>GL Counterparty / Channel *</label>
                            <select v-model="entryForm.payment_method" required>
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="cash">Cash</option>
                                <option v-if="entryForm.entry_type === 'COST'" value="ap_credit">Vendor Credit (AP Control)</option>
                                <option v-if="entryForm.entry_type === 'REVENUE'" value="ar_invoice">Customer Invoice (AR Control)</option>
                            </select>
                        </div>
                        <div v-if="entryForm.payment_method === 'ap_credit'" class="field">
                            <label>Supplier *</label>
                            <select v-model="entryForm.supplier_id" required>
                                <option value="">Select Supplier</option>
                                <option v-for="s in lookups.suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Ref #</label><input v-model="entryForm.reference_no" placeholder="INV / Bill / Site Ref" /></div>
                        <div class="field" style="grid-column: span 2"><label>Description *</label><input v-model="entryForm.description" required placeholder="e.g. Steel structure fabrication batch #2" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showEntryModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Post to Project &amp; GL</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 3: ADD MILESTONE ==================== -->
        <div v-if="showMsModal" class="modal-backdrop" @click.self="showMsModal = false">
            <div class="detail-modal" style="max-width: 520px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Delivery &amp; Billing Schedule</span><strong>Add Project Milestone</strong></div>
                    <button type="button" class="secondary icon-only" @click="showMsModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitMilestone">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field" style="grid-column: span 2">
                            <label>Project *</label>
                            <select v-model="msForm.project_id" required>
                                <option value="">Select Project</option>
                                <option v-for="p in projects" :key="p.id" :value="p.id">{{ p.project_code }} — {{ p.name }}</option>
                            </select>
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Milestone Title *</label><input v-model="msForm.title" required placeholder="e.g. Phase 1 Commissioning & Sign-off" /></div>
                        <div class="field"><label>Due Date</label><input v-model="msForm.due_date" type="date" /></div>
                        <div class="field"><label>Progress Weight (%) *</label><input v-model.number="msForm.weight_percent" type="number" min="1" max="100" required /></div>
                        <div class="field" style="grid-column: span 2"><label>Planned Billing Amount (PKR)</label><input v-model.number="msForm.billing_amount" type="number" min="0" step="0.01" /></div>
                        <div class="field" style="grid-column: span 2"><label>Notes</label><input v-model="msForm.notes" placeholder="Acceptance criteria..." /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showMsModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Add Milestone</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 4: BILL MILESTONE (GL) ==================== -->
        <div v-if="showBillMsModal && billMsTarget" class="modal-backdrop" @click.self="showBillMsModal = false">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Milestone Billing (GL Revenue)</span><strong>{{ billMsTarget.title }}</strong></div>
                    <button type="button" class="secondary icon-only" @click="showBillMsModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitBillMilestone">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Billing Date *</label><input v-model="billMsForm.billing_date" type="date" required /></div>
                        <div class="field"><label>Billing Amount (PKR) *</label><input v-model.number="billMsForm.amount" type="number" min="1" step="0.01" required /></div>
                        <div class="field">
                            <label>Settlement Channel *</label>
                            <select v-model="billMsForm.payment_method" required>
                                <option value="ar_invoice">Customer Receivable (AR Control)</option>
                                <option value="bank_transfer">Direct Bank Receipt</option>
                                <option value="cash">Direct Cash Receipt</option>
                            </select>
                        </div>
                        <div class="field"><label>Reference #</label><input v-model="billMsForm.reference_no" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showBillMsModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Bill Milestone &amp; Post GL</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
