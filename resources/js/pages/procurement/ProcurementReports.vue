<template>
  <div class="hr-page proc-reports-page">
    <div class="hr-header no-print">
      <div>
        <h1>Procurement &amp; Inventory Reports Hub</h1>
        <p>12 executive supply-chain, AP aging, GRNI clearing, PPV variance, and store consumption reports with print &amp; formula-safe CSV export.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="printReport">Print View</button>
        <button class="hr-btn hr-btn-primary" :disabled="exporting || loading" @click="exportCsv">
          {{ exporting ? 'Exporting...' : 'Export CSV' }}
        </button>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err no-print">{{ error }}</div>

    <!-- Category Tabs -->
    <div class="hr-tabs no-print" style="margin-bottom: 12px;">
      <button
        v-for="cat in categories"
        :key="cat"
        :class="['hr-tab', activeCategory === cat && 'active']"
        @click="selectCategory(cat)"
      >
        {{ cat }} ({{ catalog.filter((r) => r.category === cat).length }})
      </button>
    </div>

    <!-- Report Picker Pills -->
    <div class="hr-card no-print" style="margin-bottom: 14px; padding: 12px 14px;">
      <div style="display: flex; flex-wrap: wrap; gap: 8px;">
        <button
          v-for="r in categoryReports"
          :key="r.key"
          :class="['hr-btn hr-btn-sm', activeKey === r.key ? 'hr-btn-primary' : 'hr-btn-secondary']"
          @click="selectReport(r.key)"
        >
          {{ r.title }}
        </button>
      </div>
    </div>

    <!-- Dynamic Filter Bar -->
    <div class="hr-card no-print" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); align-items: end;">
        <div v-if="hasFilter('date_from')">
          <label>Date From</label>
          <input v-model="filters.date_from" type="date" @change="runReport" />
        </div>
        <div v-if="hasFilter('date_to')">
          <label>Date To</label>
          <input v-model="filters.date_to" type="date" @change="runReport" />
        </div>
        <div v-if="hasFilter('supplier_id')">
          <label>Supplier</label>
          <select v-model="filters.supplier_id" @change="runReport">
            <option value="">All Suppliers</option>
            <option v-for="s in meta.suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
        </div>
        <div v-if="hasFilter('department_id')">
          <label>Department</label>
          <select v-model="filters.department_id" @change="runReport">
            <option value="">All Departments</option>
            <option v-for="d in meta.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
          </select>
        </div>
        <div v-if="hasFilter('product_id')">
          <label>Product</label>
          <select v-model="filters.product_id" @change="runReport">
            <option value="">All Products</option>
            <option v-for="p in meta.products" :key="p.id" :value="p.id">{{ p.name }} ({{ p.sku }})</option>
          </select>
        </div>
        <div v-if="hasFilter('category_id')">
          <label>Product Category</label>
          <select v-model="filters.category_id" @change="runReport">
            <option value="">All Categories</option>
            <option v-for="c in meta.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
        <div v-if="hasFilter('status')">
          <label>Status</label>
          <select v-model="filters.status" @change="runReport">
            <option value="">All</option>
            <option v-for="st in statusOptions" :key="st.value" :value="st.value">{{ st.label }}</option>
          </select>
        </div>
        <div v-if="hasFilter('search')">
          <label>Search</label>
          <input v-model="filters.search" type="text" placeholder="Ref #, supplier, SKU..." @keyup.enter="runReport" />
        </div>
        <div style="display: flex; gap: 8px;">
          <button class="hr-btn hr-btn-primary" @click="runReport">Apply</button>
          <button class="hr-btn hr-btn-secondary" @click="resetFilters">Reset</button>
        </div>
      </div>
    </div>

    <!-- Printable Report Header -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap;">
        <div>
          <span class="hr-badge hr-badge-blue">{{ report.report.category || activeCategory }}</span>
          <h2 style="margin: 6px 0 4px; font-size: 18px;">{{ report.report.title }}</h2>
          <p style="margin: 0; color: var(--hr-muted); font-size: 13px;">{{ report.report.subtitle }}</p>
        </div>
        <div style="text-align: right; font-size: 12px; color: var(--hr-muted);">
          <div>Generated: {{ report.report.generated_at || '-' }}</div>
          <div>Rows: <strong>{{ report.rows.length }}</strong></div>
        </div>
      </div>

      <!-- Summary KPI Strip -->
      <div v-if="report.summary.length" class="hr-kpi-grid" style="margin-top: 16px;">
        <div v-for="(card, idx) in report.summary" :key="idx" class="hr-kpi-card">
          <span class="hr-kpi-label">{{ card.label }}</span>
          <strong class="hr-kpi-val">{{ formatSummary(card) }}</strong>
        </div>
      </div>
    </div>

    <!-- Data Table -->
    <div class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th
                v-for="col in report.columns"
                :key="col.key"
                :style="col.align === 'right' ? 'text-align: right;' : ''"
              >
                {{ col.label }}
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td :colspan="Math.max(1, report.columns.length)" style="text-align: center; padding: 30px;">
                Generating report...
              </td>
            </tr>
            <tr v-else-if="!report.rows.length">
              <td :colspan="Math.max(1, report.columns.length)" style="text-align: center; padding: 30px; color: var(--hr-muted);">
                No records match the current filters for this report.
              </td>
            </tr>
            <tr v-for="(row, rIdx) in rowsPager.pagedItems.value" :key="rIdx">
              <td
                v-for="col in report.columns"
                :key="col.key"
                :style="col.align === 'right' ? 'text-align: right; white-space: nowrap;' : ''"
              >
                <span v-if="isStatusCol(col.key)" :class="badgeFor(row[col.key])">
                  {{ row[col.key] }}
                </span>
                <strong v-else-if="col.format === 'money'">{{ fmtMoney(row[col.key]) }}</strong>
                <span v-else>{{ row[col.key] ?? '-' }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination class="no-print" :page="rowsPager.page.value" :last-page="rowsPager.lastPage.value" :total="rowsPager.total.value" :per-page="rowsPager.perPage.value" :loading="loading" @page-change="rowsPager.setPage" @per-page-change="rowsPager.setPerPage" />
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import api from '../../services/api';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const categories = ['Sourcing', 'Purchasing', 'Payables', 'Inventory'];
const activeCategory = ref('Sourcing');
const activeKey = ref('requisition-tracking');

const loading = ref(false);
const exporting = ref(false);
const error = ref('');

const catalog = ref([]);
const meta = ref({ suppliers: [], departments: [], products: [], categories: [] });

const filters = reactive({
  date_from: '',
  date_to: '',
  supplier_id: '',
  department_id: '',
  product_id: '',
  category_id: '',
  status: '',
  search: '',
});

const report = ref({
  report: { key: '', category: '', title: 'Procurement & Inventory Reports', subtitle: '', generated_at: '' },
  summary: [],
  columns: [],
  rows: [],
});
const rowsPager = useClientPagination(() => report.value.rows || [], 25);

const categoryReports = computed(() => catalog.value.filter((r) => r.category === activeCategory.value));
const activeDef = computed(() => catalog.value.find((r) => r.key === activeKey.value) || null);
const activeFilterSet = computed(() => new Set(activeDef.value?.filters || []));

const statusOptions = computed(() => {
  switch (activeKey.value) {
    case 'requisition-tracking':
      return [
        { value: 'DRAFT', label: 'Draft' },
        { value: 'SUBMITTED', label: 'Submitted' },
        { value: 'HOD_APPROVED', label: 'HOD Approved' },
        { value: 'APPROVED', label: 'Approved' },
        { value: 'CONVERTED', label: 'Converted' },
        { value: 'REJECTED', label: 'Rejected' },
      ];
    case 'comparative-quotations':
      return [
        { value: 'RECEIVED', label: 'Received' },
        { value: 'SHORTLISTED', label: 'Shortlisted' },
        { value: 'AWARDED', label: 'Awarded' },
        { value: 'REJECTED', label: 'Rejected' },
      ];
    case 'purchase-order-register':
      return [
        { value: 'DRAFT', label: 'Draft' },
        { value: 'APPROVED', label: 'Approved' },
        { value: 'PARTIALLY_RECEIVED', label: 'Partially Received' },
        { value: 'RECEIVED', label: 'Received' },
        { value: 'CANCELLED', label: 'Cancelled' },
      ];
    case 'vendor-ap-aging':
      return [
        { value: 'UNPAID', label: 'Unpaid / Open AP' },
        { value: 'PAID', label: 'Settled / Paid' },
        { value: 'POSTED', label: 'All Posted' },
        { value: 'REVERSED', label: 'Reversed' },
      ];
    case 'inventory-valuation-reorder':
      return [
        { value: 'OUT', label: 'Out of Stock' },
        { value: 'LOW', label: 'Low Stock' },
        { value: 'OK', label: 'Healthy Stock' },
      ];
    default:
      return [
        { value: 'POSTED', label: 'Posted' },
        { value: 'PARTIALLY_RETURNED', label: 'Partially Returned' },
        { value: 'RETURNED', label: 'Returned' },
        { value: 'REVERSED', label: 'Reversed' },
      ];
  }
});

function hasFilter(name) {
  return activeFilterSet.value.has(name);
}

function fmtMoney(val) {
  return 'PKR ' + Number(val || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function formatSummary(card) {
  if (card.format === 'money') return fmtMoney(card.value);
  return Number(card.value || 0).toLocaleString();
}

function isStatusCol(key) {
  return ['status', 'stock_status', 'aging_bucket', 'direction', 'priority'].includes(key);
}

function badgeFor(val) {
  const s = String(val || '').toUpperCase();
  if (['APPROVED', 'CONVERTED', 'AWARDED', 'RECEIVED', 'POSTED', 'OK', 'CLEARED', 'SETTLED', 'EXACT MATCH', 'FAVORABLE'].includes(s)) {
    return 'hr-badge hr-badge-green';
  }
  if (['REJECTED', 'CANCELLED', 'REVERSED', 'OUT', 'CRITICAL', 'UNFAVORABLE', '60+ OVERDUE', '60+ DAYS'].includes(s)) {
    return 'hr-badge hr-badge-red';
  }
  if (['LOW', 'URGENT', 'PARTIALLY_RECEIVED', 'PARTIALLY_RETURNED', '1-30 OVERDUE', '31-60 OVERDUE', '31-60 DAYS'].includes(s)) {
    return 'hr-badge hr-badge-amber';
  }
  return 'hr-badge hr-badge-blue';
}

function buildParams() {
  const out = {};
  for (const [k, v] of Object.entries(filters)) {
    if (v !== '' && v !== null && v !== undefined && hasFilter(k)) {
      out[k] = v;
    }
  }
  return out;
}

async function runReport() {
  if (!activeKey.value) return;
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get(`/procurement/reports/${activeKey.value}`, { params: buildParams() });
    report.value = res.data?.data || report.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to generate procurement report.';
  } finally {
    loading.value = false;
  }
}

function selectCategory(cat) {
  activeCategory.value = cat;
  const first = catalog.value.find((r) => r.category === cat);
  if (first) {
    activeKey.value = first.key;
    filters.status = '';
    runReport();
  }
}

function selectReport(key) {
  activeKey.value = key;
  filters.status = '';
  runReport();
}

function resetFilters() {
  Object.keys(filters).forEach((k) => {
    filters[k] = '';
  });
  runReport();
}

async function exportCsv() {
  exporting.value = true;
  try {
    const res = await api.get(`/procurement/reports/${activeKey.value}/csv`, {
      params: buildParams(),
      responseType: 'blob',
    });
    const blob = new Blob([res.data], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `procurement-${activeKey.value}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  } catch {
    error.value = 'Failed to export CSV.';
  } finally {
    exporting.value = false;
  }
}

function printReport() {
  window.print();
}

onMounted(async () => {
  loading.value = true;
  try {
    const res = await api.get('/procurement/reports/meta');
    const data = res.data?.data || {};
    catalog.value = data.catalog || [];
    meta.value = {
      suppliers: data.suppliers || [],
      departments: data.departments || [],
      products: data.products || [],
      categories: data.categories || [],
    };
    if (catalog.value.length) {
      activeCategory.value = catalog.value[0].category;
      activeKey.value = catalog.value[0].key;
      await runReport();
    }
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to initialize Procurement Reports Hub.';
  } finally {
    loading.value = false;
  }
});
</script>

<style scoped>
@media print {
  .no-print {
    display: none !important;
  }
}
</style>
