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
const today = localDateString();

const activeTab = ref(['depreciation', 'disposals'].includes(route.query.tab) ? route.query.tab : 'register');
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const canPostGl = computed(() => can('gl.manual_journal'));
const canReverseGl = computed(() => can('gl.reverse'));

const summary = ref({
    active_count: 0,
    total_cost_minor: 0,
    total_accumulated_dep_minor: 0,
    total_nbv_minor: 0,
    disposed_count: 0,
    net_disposal_gain_loss_minor: 0,
    runs_posted: 0,
});
const assets = ref([]);
const runs = ref([]);
const lookups = ref({ departments: [], locations: [], employees: [], suppliers: [] });

const filters = reactive({
    category: '',
    status: '',
    method: '',
    department_id: '',
    search: '',
});

const activeAssets = computed(() => assets.value.filter((a) => a.status !== 'DISPOSED'));
const disposedAssets = computed(() => assets.value.filter((a) => a.status === 'DISPOSED'));

const registerPager = useClientPagination(activeAssets, 15);
const runsPager = useClientPagination(runs, 12);
const disposalsPager = useClientPagination(disposedAssets, 15);

// Modal 1: Register / Capitalize Asset
const showAssetModal = ref(false);
const assetForm = reactive({
    asset_code: '',
    name: '',
    category: 'IT_EQUIPMENT',
    serial_number: '',
    department_id: '',
    location_id: '',
    custodian_employee_id: '',
    supplier_id: '',
    acquisition_date: today,
    in_service_date: today,
    funding_source: 'bank_transfer',
    acquisition_cost: '',
    salvage_value: 0,
    opening_accumulated_depreciation: 0,
    useful_life_months: 60,
    depreciation_method: 'STRAIGHT_LINE',
    annual_rate_percent: 20,
    notes: '',
});

const assetModalEmployees = computed(() =>
    assetForm.department_id
        ? lookups.value.employees.filter((e) => String(e.department_id) === String(assetForm.department_id))
        : lookups.value.employees
);

// Modal 2: Preview & Post Monthly Depreciation Batch
const showDepModal = ref(false);
const depForm = reactive({
    period_year: now.getFullYear(),
    period_month: now.getMonth() + 1,
    posting_date: today,
    notes: '',
});
const depPreview = ref(null);
const previewLoading = ref(false);

// Modal 3: Dispose / Retire Asset
const showDisposeModal = ref(false);
const disposeTarget = ref(null);
const disposeForm = reactive({
    disposal_type: 'SOLD',
    disposal_date: today,
    sale_proceeds: 0,
    payment_method: 'bank_transfer',
    disposal_notes: '',
});

const disposeGainLossMinor = computed(() => {
    if (!disposeTarget.value) return 0;
    const proceeds = disposeForm.disposal_type === 'SOLD' ? Math.round(Number(disposeForm.sale_proceeds || 0) * 100) : 0;
    const nbv = Number(disposeTarget.value.net_book_value_minor || 0);
    return proceeds - nbv;
});

// Modal 4: Inspect Asset Depreciation Schedule
const inspectedAsset = ref(null);
const inspectedRun = ref(null);

watch(
    () => route.query.tab,
    (t) => {
        activeTab.value = ['depreciation', 'disposals'].includes(String(t || '')) ? String(t) : 'register';
    }
);

function switchTab(tab) {
    activeTab.value = tab;
    router.replace({ path: '/accounting/fixed-assets', query: tab === 'register' ? {} : { tab } });
}

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtShort = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const fmtPeriod = (y, m) => (y && m ? new Date(y, m - 1, 1).toLocaleDateString(undefined, { month: 'short', year: 'numeric' }) : '—');

const categories = [
    ['IT_EQUIPMENT', 'IT & Computers'],
    ['VEHICLES', 'Vehicles & Fleet'],
    ['FURNITURE', 'Furniture & Fixtures'],
    ['MACHINERY', 'Plant & Machinery'],
    ['BUILDINGS', 'Buildings & Civil'],
    ['OFFICE_EQUIPMENT', 'Office Equipment'],
    ['OTHER', 'Other Fixed Assets'],
];

const statusBadge = (st) => {
    if (st === 'ACTIVE' || st === 'POSTED') return 'success';
    if (st === 'FULLY_DEPRECIATED') return 'info';
    if (st === 'DISPOSED' || st === 'REVERSED') return 'danger';
    return 'neutral';
};

async function loadOverview() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/gl/fixed-assets/overview', { params });
        const d = res.data.data || {};
        summary.value = d.summary || summary.value;
        assets.value = d.assets || [];
        runs.value = d.runs || [];
        lookups.value = d.lookups || lookups.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load Fixed Assets register.';
    } finally {
        loading.value = false;
    }
}

function resetFilters() {
    Object.assign(filters, { category: '', status: '', method: '', department_id: '', search: '' });
    loadOverview();
}

function openAssetModal() {
    Object.assign(assetForm, {
        asset_code: '',
        name: '',
        category: 'IT_EQUIPMENT',
        serial_number: '',
        department_id: '',
        location_id: lookups.value.locations[0]?.id || '',
        custodian_employee_id: '',
        supplier_id: '',
        acquisition_date: today,
        in_service_date: today,
        funding_source: 'bank_transfer',
        acquisition_cost: '',
        salvage_value: 0,
        opening_accumulated_depreciation: 0,
        useful_life_months: 60,
        depreciation_method: 'STRAIGHT_LINE',
        annual_rate_percent: 20,
        notes: '',
    });
    showAssetModal.value = true;
}

function syncRateFromLife() {
    if (assetForm.useful_life_months > 0) {
        assetForm.annual_rate_percent = Number((1200 / assetForm.useful_life_months).toFixed(2));
    }
}

async function submitAsset() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...assetForm };
        for (const k of ['asset_code', 'department_id', 'location_id', 'custodian_employee_id', 'supplier_id']) {
            if (payload[k] === '') payload[k] = null;
        }
        const res = await api.post('/gl/fixed-assets', payload);
        success.value = res.data.message;
        showAssetModal.value = false;
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to capitalize fixed asset.';
    } finally {
        busy.value = false;
    }
}

async function openDepModal() {
    depForm.period_year = now.getFullYear();
    depForm.period_month = now.getMonth() + 1;
    depForm.posting_date = today;
    depForm.notes = '';
    showDepModal.value = true;
    await fetchDepPreview();
}

async function fetchDepPreview() {
    previewLoading.value = true;
    depPreview.value = null;
    try {
        const res = await api.get('/gl/fixed-assets/depreciation/preview', {
            params: { period_year: depForm.period_year, period_month: depForm.period_month },
        });
        depPreview.value = res.data.data;
    } catch {
        depPreview.value = null;
    } finally {
        previewLoading.value = false;
    }
}

async function submitDepreciation() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/gl/fixed-assets/depreciation/run', depForm);
        success.value = res.data.message;
        showDepModal.value = false;
        switchTab('depreciation');
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to run monthly depreciation.';
    } finally {
        busy.value = false;
    }
}

async function reverseRun(run) {
    const reason = prompt(`Enter reversal reason for depreciation run ${run.run_number}:`);
    if (!reason) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/gl/fixed-assets/depreciation/${run.id}/reverse`, { reason });
        success.value = res.data.message;
        await loadOverview();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to reverse depreciation run.';
    } finally {
        busy.value = false;
    }
}

function openDisposeModal(asset) {
    disposeTarget.value = asset;
    Object.assign(disposeForm, {
        disposal_type: 'SOLD',
        disposal_date: today,
        sale_proceeds: Number(((asset.net_book_value_minor || 0) / 100).toFixed(2)),
        payment_method: 'bank_transfer',
        disposal_notes: '',
    });
    showDisposeModal.value = true;
}

async function submitDispose() {
    if (!disposeTarget.value) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post(`/gl/fixed-assets/${disposeTarget.value.id}/dispose`, disposeForm);
        success.value = res.data.message;
        showDisposeModal.value = false;
        switchTab('disposals');
        await loadOverview();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to dispose asset.';
    } finally {
        busy.value = false;
    }
}

async function inspectAsset(asset) {
    try {
        const res = await api.get(`/gl/fixed-assets/${asset.id}`);
        inspectedAsset.value = res.data.data;
    } catch {
        error.value = 'Unable to load asset schedule.';
    }
}

async function downloadRegisterPdf() {
    try {
        const res = await api.get('/gl/fixed-assets/register/pdf', { responseType: 'blob' });
        window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
    } catch {
        error.value = 'Unable to generate Fixed Asset Register PDF.';
    }
}

onMounted(loadOverview);
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="ledger" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Fixed Assets, Depreciation &amp; Disposal (IAS 16)</h1>
                    <p class="hrd-toolbar__sub">
                        Capitalized Asset Book, automated monthly Straight-Line / Reducing-Balance (WDV) GL depreciation, and Gain/Loss retirement derecognition
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button type="button" class="hrd-btn-ghost" @click="downloadRegisterPdf">
                    <AppIcon name="print" :size="14" /> Register PDF
                </button>
                <button v-if="canPostGl" type="button" class="hrd-btn-ghost" @click="openDepModal">
                    <AppIcon name="calendar" :size="14" /> Run Monthly Depreciation (GL)
                </button>
                <button v-if="canPostGl" type="button" class="hrd-btn-primary" @click="openAssetModal">
                    <AppIcon name="plus" :size="14" /> Capitalize Asset (GL)
                </button>
            </div>
        </section>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 5 KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(185px, 1fr))">
            <div class="hrd-kpi hrd-kpi--primary" @click="switchTab('register')">
                <span class="hrd-kpi__icon"><AppIcon name="product" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.active_count }}</span>
                    <span class="hrd-kpi__label">Active Fixed Assets</span>
                    <span class="hrd-kpi__hint">{{ summary.runs_posted }} dep. run(s) posted</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--indigo" @click="switchTab('register')">
                <span class="hrd-kpi__icon"><AppIcon name="ledger" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.total_cost_minor) }}</span>
                    <span class="hrd-kpi__label">Gross Asset Cost</span>
                    <span class="hrd-kpi__hint">Account 1500-01-001</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--warning" @click="switchTab('depreciation')">
                <span class="hrd-kpi__icon"><AppIcon name="calendar" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.total_accumulated_dep_minor) }}</span>
                    <span class="hrd-kpi__label">Accum. Depreciation</span>
                    <span class="hrd-kpi__hint">Contra 1500-02-001</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--success" @click="switchTab('register')">
                <span class="hrd-kpi__icon"><AppIcon name="payment" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtShort(summary.total_nbv_minor) }}</span>
                    <span class="hrd-kpi__label">Net Book Value (NBV)</span>
                    <span class="hrd-kpi__hint">Carrying value on Balance Sheet</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--danger" @click="switchTab('disposals')">
                <span class="hrd-kpi__icon"><AppIcon name="alert" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.disposed_count }}</span>
                    <span class="hrd-kpi__label">Disposed / Retired</span>
                    <span class="hrd-kpi__hint">Net G/L: {{ summary.net_disposal_gain_loss_minor >= 0 ? '+' : '' }}{{ fmtShort(summary.net_disposal_gain_loss_minor) }}</span>
                </div>
            </div>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: activeTab === 'register' }" @click="switchTab('register')">
                <AppIcon name="ledger" :size="14" /> Asset Register &amp; Book ({{ activeAssets.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'depreciation' }" @click="switchTab('depreciation')">
                <AppIcon name="calendar" :size="14" /> Monthly Depreciation Runs ({{ runs.length }})
            </button>
            <button type="button" :class="{ active: activeTab === 'disposals' }" @click="switchTab('disposals')">
                <AppIcon name="alert" :size="14" /> Retired &amp; Disposed Assets ({{ disposedAssets.length }})
            </button>
        </div>

        <!-- Filter Bar (Tabs 1 & 3) -->
        <section v-if="activeTab !== 'depreciation'" class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Asset Register</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadOverview">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                <div class="field">
                    <label>Category</label>
                    <select v-model="filters.category" @change="loadOverview">
                        <option value="">All Categories</option>
                        <option v-for="[k, lbl] in categories" :key="k" :value="k">{{ lbl }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Depreciation Method</label>
                    <select v-model="filters.method" @change="loadOverview">
                        <option value="">All Methods</option>
                        <option value="STRAIGHT_LINE">Straight-Line (SLM)</option>
                        <option value="DECLINING_BALANCE">Reducing Balance (WDV)</option>
                    </select>
                </div>
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadOverview">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="Asset code, name, serial #..." @keyup.enter="loadOverview" />
                </div>
            </div>
        </section>

        <!-- ==================== TAB 1: ASSET REGISTER & BOOK ==================== -->
        <section v-if="activeTab === 'register'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Active Fixed Asset Book ({{ activeAssets.length }})</h2>
                    <p class="hrd-card__sub">Tracks capitalized cost, accumulated depreciation, remaining NBV, custodian, and GL capitalization reference</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading fixed assets...</span></div>
                <div v-else-if="!activeAssets.length" class="empty-state">
                    <strong>No active fixed assets registered yet.</strong>
                    <span>Click "Capitalize Asset (GL)" to register IT equipment, vehicles, machinery, or furniture.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Asset Code &amp; Name</th>
                                <th>Category &amp; Custodian</th>
                                <th>Method &amp; Life</th>
                                <th class="number">Acq. Cost</th>
                                <th class="number">Accum. Dep.</th>
                                <th class="number">Net Book Value</th>
                                <th>Depreciated</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="a in registerPager.pagedItems.value" :key="a.id">
                                <td>
                                    <strong>{{ a.name }}</strong>
                                    <small>{{ a.asset_code }} · Acq {{ fmtDate(a.acquisition_date) }} {{ a.serial_number ? `· SN: ${a.serial_number}` : '' }}</small>
                                </td>
                                <td>
                                    <strong>{{ a.category.replaceAll('_', ' ') }}</strong>
                                    <small>{{ a.department?.name || 'General' }} {{ a.custodian ? `· ${a.custodian.name}` : '' }}</small>
                                </td>
                                <td>
                                    <strong>{{ a.depreciation_method === 'DECLINING_BALANCE' ? 'WDV' : 'SLM' }} · {{ a.annual_rate_percent }}%/yr</strong>
                                    <small>{{ a.useful_life_months }} mos · Salvage {{ fmtShort(a.salvage_value_minor) }}</small>
                                </td>
                                <td class="number">
                                    <strong>{{ fmtMoney(a.acquisition_cost_minor) }}</strong>
                                    <small v-if="a.acquisition_gl_transaction">{{ a.acquisition_gl_transaction.journal_number }}</small>
                                </td>
                                <td class="number" style="color: #d97706">{{ fmtMoney(a.accumulated_depreciation_minor) }}</td>
                                <td class="number"><strong>{{ fmtMoney(a.net_book_value_minor) }}</strong></td>
                                <td style="min-width: 105px">
                                    <div class="hr-comp-track">
                                        <div
                                            class="hr-comp-fill high"
                                            :style="{ width: Math.min(100, Math.round((a.accumulated_depreciation_minor / Math.max(1, a.acquisition_cost_minor - a.salvage_value_minor)) * 100)) + '%' }"
                                        ></div>
                                    </div>
                                    <small>{{ Math.min(100, Math.round((a.accumulated_depreciation_minor / Math.max(1, a.acquisition_cost_minor - a.salvage_value_minor)) * 100)) }}%</small>
                                </td>
                                <td><span class="status" :class="statusBadge(a.status)">{{ a.status.replace('_', ' ') }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="inspectAsset(a)">Schedule</button>
                                        <button v-if="canPostGl" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" @click="openDisposeModal(a)">Retire / Sell</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="registerPager.page.value"
                    :last-page="registerPager.lastPage.value"
                    :total="registerPager.total.value"
                    :per-page="registerPager.perPage.value"
                    :loading="loading"
                    @page-change="registerPager.setPage"
                    @per-page-change="registerPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== TAB 2: MONTHLY DEPRECIATION RUNS ==================== -->
        <section v-else-if="activeTab === 'depreciation'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Monthly Depreciation Runs (GL Batch Engine)</h2>
                    <p class="hrd-card__sub">Each posted run debits Depreciation Expense (6030-01-001) and credits Accumulated Depreciation (1500-02-001)</p>
                </div>
                <button v-if="canPostGl" type="button" class="hrd-btn-primary" @click="openDepModal">
                    <AppIcon name="calendar" :size="14" /> Preview &amp; Post Monthly Depreciation
                </button>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="!runs.length" class="empty-state">
                    <strong>No depreciation runs posted yet.</strong>
                    <span>Click "Preview & Post Monthly Depreciation" to calculate and post monthly depreciation charges across all active assets.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Run #</th>
                                <th>Period</th>
                                <th>Posting Date</th>
                                <th class="number">Assets Depreciated</th>
                                <th class="number">Total Charge</th>
                                <th>GL Voucher</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in runsPager.pagedItems.value" :key="r.id">
                                <td><strong>{{ r.run_number }}</strong><small v-if="r.creator">By {{ r.creator.name }}</small></td>
                                <td><strong>{{ fmtPeriod(r.period_year, r.period_month) }}</strong></td>
                                <td>{{ fmtDate(r.posting_date) }}</td>
                                <td class="number"><strong>{{ r.assets_count }}</strong></td>
                                <td class="number"><strong>{{ fmtMoney(r.total_depreciation_minor) }}</strong></td>
                                <td>{{ r.gl_transaction?.journal_number || '—' }}</td>
                                <td><span class="status" :class="statusBadge(r.status)">{{ r.status }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="inspectedRun = r">View Lines</button>
                                        <button v-if="canReverseGl && r.status === 'POSTED'" type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 8px; font-size: 12px" :disabled="busy" @click="reverseRun(r)">Reverse</button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="runsPager.page.value"
                    :last-page="runsPager.lastPage.value"
                    :total="runsPager.total.value"
                    :per-page="runsPager.perPage.value"
                    @page-change="runsPager.setPage"
                    @per-page-change="runsPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== TAB 3: RETIRED & DISPOSED ASSETS ==================== -->
        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Retired &amp; Disposed Assets Ledger ({{ disposedAssets.length }})</h2>
                    <p class="hrd-card__sub">Sold, scrapped, or written-off assets derecognized from the Asset Book with automatic Gain/Loss GL posting</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="!disposedAssets.length" class="empty-state">
                    <strong>No disposed or retired assets recorded.</strong>
                    <span>Use "Retire / Sell" on any active asset in the Register to post an IFRS disposal journal.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Asset</th>
                                <th>Disposal Type &amp; Date</th>
                                <th class="number">Orig. Cost</th>
                                <th class="number">Accum. Dep.</th>
                                <th class="number">Sale Proceeds</th>
                                <th class="number">Gain / (Loss)</th>
                                <th>GL Voucher</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="a in disposalsPager.pagedItems.value" :key="a.id">
                                <td><strong>{{ a.name }}</strong><small>{{ a.asset_code }} · {{ a.category.replaceAll('_', ' ') }}</small></td>
                                <td>
                                    <span class="status warning">{{ a.disposal_type }}</span>
                                    <small>{{ fmtDate(a.disposal_date) }} {{ a.disposal_notes ? `· ${a.disposal_notes}` : '' }}</small>
                                </td>
                                <td class="number">{{ fmtMoney(a.acquisition_cost_minor) }}</td>
                                <td class="number">{{ fmtMoney(a.accumulated_depreciation_minor) }}</td>
                                <td class="number"><strong>{{ fmtMoney(a.disposal_proceeds_minor) }}</strong></td>
                                <td class="number">
                                    <span class="status" :class="a.disposal_gain_loss_minor >= 0 ? 'success' : 'danger'">
                                        {{ a.disposal_gain_loss_minor >= 0 ? '+' : '' }}{{ fmtMoney(a.disposal_gain_loss_minor) }}
                                    </span>
                                </td>
                                <td>{{ a.disposal_gl_transaction?.journal_number || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination
                    :page="disposalsPager.page.value"
                    :last-page="disposalsPager.lastPage.value"
                    :total="disposalsPager.total.value"
                    :per-page="disposalsPager.perPage.value"
                    @page-change="disposalsPager.setPage"
                    @per-page-change="disposalsPager.setPerPage"
                />
            </div>
        </section>

        <!-- ==================== MODAL 1: CAPITALIZE ASSET ==================== -->
        <div v-if="showAssetModal" class="modal-backdrop" @click.self="showAssetModal = false">
            <div class="detail-modal" style="max-width: 720px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">IAS 16 Capitalization (GL)</span><strong>Register &amp; Capitalize Fixed Asset</strong></div>
                    <button type="button" class="secondary icon-only" @click="showAssetModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitAsset">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Asset Name *</label><input v-model="assetForm.name" required placeholder="e.g. Dell PowerEdge Server / Toyota Corolla" /></div>
                        <div class="field"><label>Asset Code (blank = auto)</label><input v-model="assetForm.asset_code" placeholder="Auto e.g. FA-2026-0001" /></div>
                        <div class="field">
                            <label>Category *</label>
                            <select v-model="assetForm.category" required>
                                <option v-for="[k, lbl] in categories" :key="k" :value="k">{{ lbl }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Serial / Chassis / Tag #</label><input v-model="assetForm.serial_number" placeholder="SN-889922" /></div>
                        <div class="field">
                            <label>Department</label>
                            <select v-model="assetForm.department_id" @change="assetForm.custodian_employee_id = ''">
                                <option value="">General</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Custodian Employee</label>
                            <select v-model="assetForm.custodian_employee_id">
                                <option value="">Unassigned</option>
                                <option v-for="e in assetModalEmployees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Funding / Credit Source *</label>
                            <select v-model="assetForm.funding_source" required>
                                <option value="bank_transfer">Bank Transfer (CR Bank)</option>
                                <option value="cash">Cash Purchase (CR Cash)</option>
                                <option value="vendor_credit">Vendor Credit / Payable (CR AP Control)</option>
                                <option value="opening_balance">Opening Balance Migration (CR Opening Equity)</option>
                            </select>
                        </div>
                        <div v-if="assetForm.funding_source === 'vendor_credit'" class="field">
                            <label>Vendor / Supplier *</label>
                            <select v-model="assetForm.supplier_id" required>
                                <option value="">Select Supplier</option>
                                <option v-for="s in lookups.suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Acquisition Date *</label><input v-model="assetForm.acquisition_date" type="date" required /></div>
                        <div class="field"><label>In-Service Date *</label><input v-model="assetForm.in_service_date" type="date" required /></div>
                        <div class="field"><label>Acquisition Cost (PKR) *</label><input v-model.number="assetForm.acquisition_cost" type="number" min="1" step="0.01" required /></div>
                        <div class="field"><label>Salvage / Residual Value (PKR)</label><input v-model.number="assetForm.salvage_value" type="number" min="0" step="0.01" /></div>
                        <div class="field">
                            <label>Depreciation Method *</label>
                            <select v-model="assetForm.depreciation_method" required>
                                <option value="STRAIGHT_LINE">Straight-Line (SLM)</option>
                                <option value="DECLINING_BALANCE">Reducing Balance (WDV)</option>
                            </select>
                        </div>
                        <div class="field"><label>Useful Life (Months) *</label><input v-model.number="assetForm.useful_life_months" type="number" min="1" max="600" required @input="syncRateFromLife" /></div>
                        <div class="field"><label>Annual Rate (%)</label><input v-model.number="assetForm.annual_rate_percent" type="number" step="0.01" min="0.01" max="100" required /></div>
                        <div v-if="assetForm.funding_source === 'opening_balance'" class="field">
                            <label>Opening Accum. Dep. (PKR)</label>
                            <input v-model.number="assetForm.opening_accumulated_depreciation" type="number" min="0" step="0.01" />
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Notes</label><input v-model="assetForm.notes" placeholder="Warranty / invoice / location notes" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showAssetModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Capitalize &amp; Post GL</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 2: MONTHLY DEPRECIATION PREVIEW & RUN ==================== -->
        <div v-if="showDepModal" class="modal-backdrop" @click.self="showDepModal = false">
            <div class="detail-modal" style="max-width: 780px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Automated GL Batch</span><strong>Run Monthly Asset Depreciation</strong></div>
                    <button type="button" class="secondary icon-only" @click="showDepModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitDepreciation">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr auto; align-items: end">
                        <div class="field"><label>Year *</label><input v-model.number="depForm.period_year" type="number" min="2020" max="2100" required /></div>
                        <div class="field"><label>Month (1–12) *</label><input v-model.number="depForm.period_month" type="number" min="1" max="12" required /></div>
                        <div class="field"><label>GL Posting Date *</label><input v-model="depForm.posting_date" type="date" required /></div>
                        <button type="button" class="hrd-btn-ghost" :disabled="previewLoading" @click="fetchDepPreview">Refresh Preview</button>
                    </div>

                    <div v-if="previewLoading" class="empty-state">Calculating monthly depreciation schedule...</div>
                    <template v-else-if="depPreview">
                        <div class="ep-salary-tiles" style="grid-template-columns: 1fr 1fr; margin: 14px 0">
                            <div class="ep-sal-tile indigo"><span>Eligible Assets</span><strong>{{ depPreview.assets_count }} asset(s)</strong></div>
                            <div class="ep-sal-tile red"><span>Total GL Charge (DR Dep Exp / CR Accum Dep)</span><strong>{{ fmtMoney(depPreview.total_depreciation_minor) }}</strong></div>
                        </div>
                        <div v-if="depPreview.lines?.length" class="table-wrap" style="max-height: 260px; border: 1px solid var(--hr-border); border-radius: 10px">
                            <table>
                                <thead><tr><th>Asset</th><th>Method</th><th class="number">Opening NBV</th><th class="number">Monthly Charge</th><th class="number">Closing NBV</th></tr></thead>
                                <tbody>
                                    <tr v-for="l in depPreview.lines" :key="l.fixed_asset_id">
                                        <td><strong>{{ l.asset_code }}</strong><small>{{ l.name }}</small></td>
                                        <td>{{ l.method === 'DECLINING_BALANCE' ? `WDV ${l.annual_rate_percent}%` : `SLM ${l.annual_rate_percent}%` }}</td>
                                        <td class="number">{{ fmtMoney(l.opening_nbv_minor) }}</td>
                                        <td class="number" style="color: #dc2626"><strong>-{{ fmtMoney(l.depreciation_minor) }}</strong></td>
                                        <td class="number"><strong>{{ fmtMoney(l.closing_nbv_minor) }}</strong></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div v-else class="inline-warning">All active assets have already been depreciated for this month (or none are in service yet).</div>
                    </template>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showDepModal = false">Cancel</button>
                        <button type="submit" :disabled="busy || !depPreview?.assets_count" class="hrd-btn-primary">Post Monthly Depreciation to GL</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 3: DISPOSE / RETIRE ASSET ==================== -->
        <div v-if="showDisposeModal && disposeTarget" class="modal-backdrop" @click.self="showDisposeModal = false">
            <div class="detail-modal" style="max-width: 560px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">IAS 16 Derecognition (GL)</span><strong>Retire / Dispose {{ disposeTarget.asset_code }}</strong></div>
                    <button type="button" class="secondary icon-only" @click="showDisposeModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitDispose">
                    <div class="ep-salary-tiles" style="grid-template-columns: repeat(3, 1fr); margin-bottom: 14px">
                        <div class="ep-sal-tile"><span>Orig. Cost</span><strong>{{ fmtShort(disposeTarget.acquisition_cost_minor) }}</strong></div>
                        <div class="ep-sal-tile indigo"><span>Current NBV</span><strong>{{ fmtShort(disposeTarget.net_book_value_minor) }}</strong></div>
                        <div class="ep-sal-tile" :class="disposeGainLossMinor >= 0 ? 'green' : 'red'">
                            <span>Projected {{ disposeGainLossMinor >= 0 ? 'Gain' : 'Loss' }}</span>
                            <strong>{{ disposeGainLossMinor >= 0 ? '+' : '' }}{{ fmtShort(disposeGainLossMinor) }}</strong>
                        </div>
                    </div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field">
                            <label>Disposal Type *</label>
                            <select v-model="disposeForm.disposal_type" required>
                                <option value="SOLD">Sold to Buyer</option>
                                <option value="SCRAPPED">Scrapped (Zero Proceeds)</option>
                                <option value="WRITTEN_OFF">Written Off</option>
                                <option value="LOST_DAMAGED">Lost / Damaged Beyond Repair</option>
                            </select>
                        </div>
                        <div class="field"><label>Disposal Date *</label><input v-model="disposeForm.disposal_date" type="date" required /></div>
                        <template v-if="disposeForm.disposal_type === 'SOLD'">
                            <div class="field"><label>Sale Proceeds (PKR) *</label><input v-model.number="disposeForm.sale_proceeds" type="number" min="0" step="0.01" required /></div>
                            <div class="field">
                                <label>Receipt Account *</label>
                                <select v-model="disposeForm.payment_method">
                                    <option value="bank_transfer">Bank Transfer</option>
                                    <option value="cash">Cash</option>
                                </select>
                            </div>
                        </template>
                        <div class="field" style="grid-column: span 2"><label>Disposal Remarks / Buyer Info</label><input v-model="disposeForm.disposal_notes" placeholder="Buyer name, auction reference, scrap certificate..." /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showDisposeModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary">Confirm Disposal &amp; Post GL</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ==================== MODAL 4: ASSET SCHEDULE INSPECTOR ==================== -->
        <div v-if="inspectedAsset" class="modal-backdrop" @click.self="inspectedAsset = null">
            <div class="detail-modal" style="max-width: 720px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Asset Depreciation Ledger</span><strong>{{ inspectedAsset.asset_code }} — {{ inspectedAsset.name }}</strong></div>
                    <button type="button" class="secondary icon-only" @click="inspectedAsset = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <div class="hr-modal-body">
                    <div class="ep-salary-tiles" style="grid-template-columns: repeat(3, 1fr); margin-bottom: 14px">
                        <div class="ep-sal-tile"><span>Cost</span><strong>{{ fmtMoney(inspectedAsset.acquisition_cost_minor) }}</strong></div>
                        <div class="ep-sal-tile red"><span>Accum. Dep.</span><strong>{{ fmtMoney(inspectedAsset.accumulated_depreciation_minor) }}</strong></div>
                        <div class="ep-sal-tile green"><span>Current NBV</span><strong>{{ fmtMoney(inspectedAsset.net_book_value_minor) }}</strong></div>
                    </div>
                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 10px">
                        <table>
                            <thead><tr><th>Period</th><th>Run #</th><th class="number">Opening NBV</th><th class="number">Charge</th><th class="number">Closing NBV</th><th>Status</th></tr></thead>
                            <tbody>
                                <tr v-if="!inspectedAsset.depreciation_lines?.length"><td colspan="6" class="empty-state">No depreciation posted for this asset yet.</td></tr>
                                <tr v-for="l in inspectedAsset.depreciation_lines" :key="l.id">
                                    <td><strong>{{ fmtPeriod(l.period_year, l.period_month) }}</strong></td>
                                    <td>{{ l.run?.run_number || '—' }}</td>
                                    <td class="number">{{ fmtMoney(l.opening_nbv_minor) }}</td>
                                    <td class="number" style="color: #dc2626">-{{ fmtMoney(l.depreciation_minor) }}</td>
                                    <td class="number"><strong>{{ fmtMoney(l.closing_nbv_minor) }}</strong></td>
                                    <td><span class="status" :class="statusBadge(l.status)">{{ l.status }}</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== MODAL 5: DEPRECIATION RUN LINES ==================== -->
        <div v-if="inspectedRun" class="modal-backdrop" @click.self="inspectedRun = null">
            <div class="detail-modal" style="max-width: 760px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Batch Depreciation Detail</span><strong>{{ inspectedRun.run_number }} — {{ fmtPeriod(inspectedRun.period_year, inspectedRun.period_month) }}</strong></div>
                    <button type="button" class="secondary icon-only" @click="inspectedRun = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <div class="hr-modal-body">
                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 10px">
                        <table>
                            <thead><tr><th>Asset</th><th>Method</th><th class="number">Opening NBV</th><th class="number">Charge</th><th class="number">Closing NBV</th></tr></thead>
                            <tbody>
                                <tr v-for="l in inspectedRun.lines || []" :key="l.id">
                                    <td><strong>{{ l.asset?.asset_code }}</strong><small>{{ l.asset?.name }}</small></td>
                                    <td>{{ l.method }}</td>
                                    <td class="number">{{ fmtMoney(l.opening_nbv_minor) }}</td>
                                    <td class="number" style="color: #dc2626"><strong>-{{ fmtMoney(l.depreciation_minor) }}</strong></td>
                                    <td class="number"><strong>{{ fmtMoney(l.closing_nbv_minor) }}</strong></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
