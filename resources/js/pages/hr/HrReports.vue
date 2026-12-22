<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import api from '../../services/api';
import { can } from '../../services/auth';
import { csvCell, localDateString, localMonthStartString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const now = new Date();
const today = localDateString();
const monthStart = localMonthStartString();

const loading = ref(true);
const exporting = ref(false);
const error = ref('');

const catalog = ref([]);
const meta = ref({
    departments: [],
    designations: [],
    locations: [],
    leave_types: [],
    employees: [],
    payroll_runs: [],
});

const activeCategory = ref('Workforce'); // Workforce | Attendance | Leaves | Payroll | Consolidated
const activeKey = ref('employee-directory');

const report = ref({
    report: { key: '', category: '', title: 'HR & Payroll Reports', subtitle: '', generated_at: '' },
    summary: [],
    columns: [],
    rows: [],
});
const rowsPager = useClientPagination(() => report.value.rows || [], 25);

const filters = reactive({
    date_from: monthStart,
    date_to: today,
    year: now.getFullYear(),
    month: now.getMonth() + 1,
    payroll_run_id: '',
    department_id: '',
    designation_id: '',
    location_id: '',
    employee_id: '',
    leave_type_id: '',
    status: '',
    employment_type: '',
    search: '',
});

const categories = computed(() => {
    const base = ['Workforce', 'Attendance', 'Leaves', 'Payroll'];
    if (can('reports.consolidated')) base.push('Consolidated');
    return base;
});

const categoryReports = computed(() => catalog.value.filter((r) => r.category === activeCategory.value));
const activeDefinition = computed(() => catalog.value.find((r) => r.key === activeKey.value) || null);
const activeFilterSet = computed(() => new Set(activeDefinition.value?.filters || []));
const isConsolidated = computed(() => activeCategory.value === 'Consolidated');

// Cascading Dropdowns (Department -> Designation -> Employee)
const filteredDesignations = computed(() =>
    filters.department_id
        ? meta.value.designations.filter((d) => !d.department_id || String(d.department_id) === String(filters.department_id))
        : meta.value.designations
);

const filteredEmployees = computed(() =>
    meta.value.employees.filter((e) => {
        if (filters.department_id && String(e.department_id) !== String(filters.department_id)) return false;
        if (filters.designation_id && String(e.designation_id) !== String(filters.designation_id)) return false;
        return true;
    })
);

watch(
    () => filters.department_id,
    () => {
        if (filters.designation_id && !filteredDesignations.value.some((d) => String(d.id) === String(filters.designation_id))) {
            filters.designation_id = '';
        }
        if (filters.employee_id && !filteredEmployees.value.some((e) => String(e.id) === String(filters.employee_id))) {
            filters.employee_id = '';
        }
    }
);

watch(
    () => filters.designation_id,
    () => {
        if (filters.employee_id && !filteredEmployees.value.some((e) => String(e.id) === String(filters.employee_id))) {
            filters.employee_id = '';
        }
    }
);

const months = [
    { value: 1, label: 'January' },
    { value: 2, label: 'February' },
    { value: 3, label: 'March' },
    { value: 4, label: 'April' },
    { value: 5, label: 'May' },
    { value: 6, label: 'June' },
    { value: 7, label: 'July' },
    { value: 8, label: 'August' },
    { value: 9, label: 'September' },
    { value: 10, label: 'October' },
    { value: 11, label: 'November' },
    { value: 12, label: 'December' },
];

const fmtMoney = (val) =>
    'PKR ' + Number(val || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function formatSummaryValue(card) {
    if (card.format === 'money') return fmtMoney(card.value);
    if (card.format === 'percent') return `${Number(card.value || 0).toFixed(1)}%`;
    return Number(card.value || 0).toLocaleString();
}

function formatCell(val, type) {
    if (val === null || val === undefined || val === '') return '—';
    if (type === 'money') return fmtMoney(val);
    if (type === 'percent') return `${Number(val).toFixed(1)}%`;
    if (type === 'number') return Number(val).toLocaleString();
    return val;
}

function statusTone(val) {
    const s = String(val || '').toUpperCase();
    if (['ACTIVE', 'APPROVED', 'DISTRIBUTED', 'PAID', 'P', 'E', 'OUTSTANDING', 'EXCEEDS_EXPECTATIONS', 'CLEAN', 'SETTLED'].includes(s)) {
        return 'success';
    }
    if (['PROBATION', 'HOD_APPROVED', 'MEETS_EXPECTATIONS', 'LE', 'H', 'WO', 'FINALIZED'].includes(s)) {
        return 'info';
    }
    if (['PENDING', 'L', 'HD', 'FIRST', 'NEEDS_IMPROVEMENT', 'HELD', 'SUSPENDED'].includes(s)) {
        return 'warning';
    }
    if (['A', 'REJECTED', 'CANCELLED', 'RESIGNED', 'TERMINATED', 'FINAL_TERMINATION', 'UNSATISFACTORY', 'REVERSED'].includes(s)) {
        return 'danger';
    }
    return 'neutral';
}

const statusFilterOptions = computed(() => {
    if (activeKey.value === 'employee-directory') {
        return ['ACTIVE', 'PROBATION', 'SUSPENDED', 'RESIGNED', 'TERMINATED'];
    }
    if (activeKey.value === 'daily-attendance') {
        return ['P', 'L', 'HD', 'A', 'LE', 'H', 'WO', 'E'];
    }
    if (activeKey.value === 'leave-history') {
        return ['PENDING', 'HOD_APPROVED', 'APPROVED', 'REJECTED', 'CANCELLED'];
    }
    if (activeKey.value === 'loan-recovery-ledger') {
        return ['ACTIVE', 'SETTLED', 'REVERSED'];
    }
    return [];
});

function buildQueryParams() {
    if (isConsolidated.value) {
        return { year: filters.year, month: filters.month };
    }
    const params = {};
    for (const key of activeFilterSet.value) {
        const val = filters[key];
        if (val !== '' && val !== null && val !== undefined) {
            params[key] = val;
        }
    }
    return params;
}

async function loadMeta() {
    try {
        const res = await api.get('/hr/reports/meta');
        const d = res.data.data || {};
        catalog.value = d.catalog || [];
        meta.value = {
            departments: d.departments || [],
            designations: d.designations || [],
            locations: d.locations || [],
            leave_types: d.leave_types || [],
            employees: d.employees || [],
            payroll_runs: d.payroll_runs || [],
        };
        if (meta.value.payroll_runs.length && !filters.payroll_run_id) {
            filters.payroll_run_id = meta.value.payroll_runs[0].id;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load HR report catalog.';
    }
}

async function loadReport() {
    loading.value = true;
    error.value = '';
    try {
        if (isConsolidated.value) {
            const res = await api.get('/hr/reports-consolidated/workforce-payroll', { params: buildQueryParams() });
            const d = res.data.data || {};
            report.value = {
                report: {
                    key: 'consolidated-workforce-payroll',
                    category: 'Consolidated',
                    title: `Consolidated Group HR & Payroll Rollup (${d.period || ''})`,
                    subtitle: 'Cross-company active headcount, exits, monthly base payroll, loan exposure, and period net payroll',
                    generated_at: new Date().toISOString(),
                },
                summary: d.summary || [],
                columns: d.columns || [],
                rows: d.rows || [],
            };
        } else {
            const res = await api.get(`/hr/reports/${activeKey.value}`, { params: buildQueryParams() });
            report.value = res.data.data;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to generate report.';
    } finally {
        loading.value = false;
    }
}

function selectCategory(cat) {
    activeCategory.value = cat;
    filters.status = '';
    if (cat !== 'Consolidated') {
        const first = catalog.value.find((r) => r.category === cat);
        if (first) activeKey.value = first.key;
    }
    loadReport();
}

function selectReport(key) {
    activeKey.value = key;
    filters.status = '';
    if (key === 'new-hires' || key === 'attrition') {
        filters.date_from = `${now.getFullYear()}-01-01`;
        filters.date_to = today;
    }
    loadReport();
}

function resetFilters() {
    Object.assign(filters, {
        date_from: activeKey.value === 'new-hires' || activeKey.value === 'attrition' ? `${now.getFullYear()}-01-01` : monthStart,
        date_to: today,
        year: now.getFullYear(),
        month: now.getMonth() + 1,
        payroll_run_id: meta.value.payroll_runs[0]?.id || '',
        department_id: '',
        designation_id: '',
        location_id: '',
        employee_id: '',
        leave_type_id: '',
        status: '',
        employment_type: '',
        search: '',
    });
    loadReport();
}

async function exportCsv() {
    exporting.value = true;
    error.value = '';
    try {
        if (isConsolidated.value) {
            const cols = report.value.columns || [];
            const lines = [
                cols.map((c) => csvCell(c.label)).join(','),
                ...(report.value.rows || []).map((r) => cols.map((c) => csvCell(r[c.key])).join(',')),
            ];
            const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `consolidated-hr-payroll-${filters.year}-${String(filters.month).padStart(2, '0')}.csv`;
            a.click();
            URL.revokeObjectURL(url);
        } else {
            const res = await api.get(`/hr/reports/${activeKey.value}/csv`, {
                params: buildQueryParams(),
                responseType: 'blob',
            });
            const url = URL.createObjectURL(new Blob([res.data], { type: 'text/csv;charset=utf-8;' }));
            const a = document.createElement('a');
            a.href = url;
            a.download = `${activeKey.value}-${today}.csv`;
            a.click();
            URL.revokeObjectURL(url);
        }
    } catch {
        error.value = 'Unable to export CSV report.';
    } finally {
        exporting.value = false;
    }
}

function printReport() {
    window.print();
}

onMounted(async () => {
    await loadMeta();
    await loadReport();
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="report" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">HR &amp; Payroll Reports Hub</h1>
                    <p class="hrd-toolbar__sub">
                        14 filterable executive reports across Workforce, Attendance, Leaves, Payroll, Bank Advice, Cash Distribution &amp; Loans
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button type="button" class="hrd-btn-ghost" @click="printReport">
                    <AppIcon name="print" :size="14" /> Print Report
                </button>
                <button type="button" class="hrd-btn-primary" :disabled="exporting || loading" @click="exportCsv">
                    <AppIcon name="download" :size="14" /> {{ exporting ? 'Exporting...' : 'Export CSV' }}
                </button>
            </div>
        </div>

        <div v-if="error" class="error">{{ error }}</div>

        <!-- Category Tabs -->
        <div class="ep-pills" style="margin-bottom: 12px">
            <button
                v-for="cat in categories"
                :key="cat"
                type="button"
                :class="{ active: activeCategory === cat }"
                @click="selectCategory(cat)"
            >
                {{ cat === 'Consolidated' ? 'Group Consolidated Rollup' : `${cat} Reports` }}
            </button>
        </div>

        <!-- Report Selector Cards within Category -->
        <div
            v-if="!isConsolidated && categoryReports.length"
            style="display: grid; grid-template-columns: repeat(auto-fit, minmax(225px, 1fr)); gap: 10px; margin-bottom: 16px"
        >
            <button
                v-for="item in categoryReports"
                :key="item.key"
                type="button"
                class="hrd-kpi"
                :class="activeKey === item.key ? 'hrd-kpi--primary active' : 'hrd-kpi--muted'"
                style="padding: 12px 14px"
                @click="selectReport(item.key)"
            >
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__label" style="margin-top: 0">{{ item.title }}</span>
                    <span class="hrd-kpi__hint" style="white-space: normal; line-height: 1.35; margin-top: 3px">
                        {{ item.subtitle }}
                    </span>
                </div>
            </button>
        </div>

        <!-- Context-Aware Cascading Filter Card -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Report Filters</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadReport">Generate Report</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                <div v-if="!isConsolidated && activeFilterSet.has('payroll_run_id')" class="field">
                    <label>Payroll Run</label>
                    <select v-model="filters.payroll_run_id" @change="loadReport">
                        <option value="">All Runs (Use Year / Month)</option>
                        <option v-for="run in meta.payroll_runs" :key="run.id" :value="run.id">
                            {{ run.run_number }} ({{ run.period_year }}-{{ String(run.period_month).padStart(2, '0') }} · {{ run.stage }})
                        </option>
                    </select>
                </div>

                <div v-if="isConsolidated || activeFilterSet.has('year')" class="field">
                    <label>Year</label>
                    <input v-model.number="filters.year" type="number" min="2020" max="2040" @change="loadReport" />
                </div>

                <div v-if="isConsolidated || activeFilterSet.has('month')" class="field">
                    <label>Month</label>
                    <select v-model.number="filters.month" @change="loadReport">
                        <option v-for="m in months" :key="m.value" :value="m.value">{{ m.label }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('date_from')" class="field">
                    <label>From Date</label>
                    <input v-model="filters.date_from" type="date" @change="loadReport" />
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('date_to')" class="field">
                    <label>To Date</label>
                    <input v-model="filters.date_to" type="date" @change="loadReport" />
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('department_id')" class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadReport">
                        <option value="">All Departments</option>
                        <option v-for="d in meta.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('designation_id')" class="field">
                    <label>Designation</label>
                    <select v-model="filters.designation_id" @change="loadReport">
                        <option value="">All Designations</option>
                        <option v-for="dg in filteredDesignations" :key="dg.id" :value="dg.id">{{ dg.title }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('location_id')" class="field">
                    <label>Location</label>
                    <select v-model="filters.location_id" @change="loadReport">
                        <option value="">All Locations</option>
                        <option v-for="loc in meta.locations" :key="loc.id" :value="loc.id">{{ loc.name }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('employee_id')" class="field">
                    <label>Employee</label>
                    <select v-model="filters.employee_id" @change="loadReport">
                        <option value="">All Employees</option>
                        <option v-for="e in filteredEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('leave_type_id')" class="field">
                    <label>Leave Type</label>
                    <select v-model="filters.leave_type_id" @change="loadReport">
                        <option value="">All Leave Types</option>
                        <option v-for="lt in meta.leave_types" :key="lt.id" :value="lt.id">{{ lt.code }} — {{ lt.name }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('employment_type')" class="field">
                    <label>Employment Type</label>
                    <select v-model="filters.employment_type" @change="loadReport">
                        <option value="">All Types</option>
                        <option value="PERMANENT">Permanent</option>
                        <option value="PROBATION">Probation</option>
                        <option value="CONTRACT">Contract</option>
                        <option value="INTERN">Intern</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('status') && statusFilterOptions.length" class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadReport">
                        <option value="">All Statuses</option>
                        <option v-for="st in statusFilterOptions" :key="st" :value="st">{{ st }}</option>
                    </select>
                </div>

                <div v-if="!isConsolidated && activeFilterSet.has('search')" class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="Name, code, CNIC..." @keyup.enter="loadReport" />
                </div>
            </div>
        </section>

        <!-- Executive Summary KPI Cards -->
        <div
            v-if="report.summary?.length"
            class="hrd-kpis"
            style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))"
        >
            <div
                v-for="card in report.summary"
                :key="card.key"
                class="hrd-kpi"
                :class="`hrd-kpi--${card.tone || 'primary'}`"
                style="cursor: default"
            >
                <span class="hrd-kpi__icon"><AppIcon name="report" :size="18" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ formatSummaryValue(card) }}</span>
                    <span class="hrd-kpi__label">{{ card.label }}</span>
                </div>
            </div>
        </div>

        <!-- Report Table -->
        <section class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">{{ report.report?.title || 'Report Output' }} ({{ report.rows?.length || 0 }})</h2>
                    <p class="hrd-card__sub">{{ report.report?.subtitle }}</p>
                </div>
                <span style="font-size: 12.5px; color: var(--hr-muted)">
                    Generated {{ new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) }}
                </span>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading">
                    <span class="spinner dark"></span>
                    <span>Compiling HR &amp; Payroll report...</span>
                </div>
                <div v-else-if="!report.rows?.length" class="empty-state">
                    <strong>No records match the selected filters.</strong>
                    <span>Try widening the date range, switching payroll period, or resetting department/employee filters.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th style="width: 48px">S. No.</th>
                                <th
                                    v-for="col in report.columns"
                                    :key="col.key"
                                    :class="{ number: col.type === 'money' || col.type === 'number' || col.type === 'percent' }"
                                >
                                    {{ col.label }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(row, idx) in rowsPager.pagedItems.value" :key="idx">
                                <td style="color: var(--hr-muted)">{{ (rowsPager.page.value - 1) * rowsPager.perPage.value + idx + 1 }}</td>
                                <td
                                    v-for="col in report.columns"
                                    :key="col.key"
                                    :class="{ number: col.type === 'money' || col.type === 'number' || col.type === 'percent' }"
                                >
                                    <span v-if="col.type === 'status'" class="status" :class="statusTone(row[col.key])">
                                        {{ String(row[col.key] || '—').replaceAll('_', ' ') }}
                                    </span>
                                    <strong v-else-if="col.type === 'money'">{{ formatCell(row[col.key], col.type) }}</strong>
                                    <template v-else>{{ formatCell(row[col.key], col.type) }}</template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="rowsPager.page.value" :last-page="rowsPager.lastPage.value" :total="rowsPager.total.value" :per-page="rowsPager.perPage.value" :loading="loading" @page-change="rowsPager.setPage" @per-page-change="rowsPager.setPerPage" />
            </div>
        </section>
    </div>
</template>
