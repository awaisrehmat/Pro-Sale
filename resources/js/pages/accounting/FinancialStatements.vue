<template>
  <div class="hr-page">
    <div class="hr-header no-print">
      <div>
        <h1>Statutory Financial Statements</h1>
        <p>Live double-entry Trial Balance, Statement of Profit or Loss, Balance Sheet, and Direct Cash Flow Statement with official FPDF &amp; CSV export.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="printPage">Print</button>
        <button class="hr-btn hr-btn-secondary" @click="exportCsv">Export CSV</button>
        <button class="hr-btn hr-btn-primary" @click="downloadPdf">Official PDF</button>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err no-print">{{ error }}</div>

    <!-- Statement Tabs -->
    <div class="hr-tabs no-print" style="margin-bottom: 14px;">
      <button :class="['hr-tab', activeTab === 'trial-balance' && 'active']" @click="setTab('trial-balance')">Trial Balance</button>
      <button :class="['hr-tab', activeTab === 'income-statement' && 'active']" @click="setTab('income-statement')">Income Statement (P&amp;L)</button>
      <button :class="['hr-tab', activeTab === 'balance-sheet' && 'active']" @click="setTab('balance-sheet')">Balance Sheet</button>
      <button :class="['hr-tab', activeTab === 'cash-flow' && 'active']" @click="setTab('cash-flow')">Cash Flow Statement</button>
    </div>

    <!-- Period Controls -->
    <div class="hr-card no-print" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); align-items: end;">
        <div v-if="activeTab !== 'balance-sheet'">
          <label>Date From</label>
          <input v-model="dateFrom" type="date" @change="loadStatement" />
        </div>
        <div v-if="activeTab !== 'balance-sheet'">
          <label>Date To</label>
          <input v-model="dateTo" type="date" @change="loadStatement" />
        </div>
        <div v-if="activeTab === 'balance-sheet'">
          <label>As Of Date</label>
          <input v-model="asOf" type="date" @change="loadStatement" />
        </div>
        <div>
          <button class="hr-btn hr-btn-primary" :disabled="loading" @click="loadStatement">
            {{ loading ? 'Loading...' : 'Generate Statement' }}
          </button>
        </div>
      </div>
    </div>

    <!-- 1. Trial Balance -->
    <div v-if="activeTab === 'trial-balance' && tb" class="hr-card">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
        <h2 style="margin: 0;">Trial Balance ({{ dateFrom }} → {{ dateTo }})</h2>
        <span :class="tb.summary.is_balanced ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">
          {{ tb.summary.is_balanced ? 'Balanced (Δ = 0.00)' : 'Unbalanced' }}
        </span>
      </div>
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Account</th>
              <th>Class</th>
              <th style="text-align: right;">Debit</th>
              <th style="text-align: right;">Credit</th>
              <th style="text-align: right;">Net Balance</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!tb.rows.length">
              <td colspan="6" style="text-align: center; padding: 24px; color: var(--hr-muted);">No posted ledger activity in this range.</td>
            </tr>
            <tr v-for="r in tb.rows" :key="r.account_id">
              <td><strong>{{ r.account_code }}</strong></td>
              <td>{{ r.name }}</td>
              <td><span class="hr-badge hr-badge-blue">{{ r.account_class }}</span></td>
              <td style="text-align: right;">{{ fmtMoney(r.debit_minor) }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.credit_minor) }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(r.net_minor) }}</strong></td>
            </tr>
          </tbody>
          <tfoot>
            <tr style="font-weight: 800; background: var(--hr-surface-alt);">
              <td colspan="3">TOTAL TRIAL BALANCE</td>
              <td style="text-align: right;">{{ fmtMoney(tb.summary.total_debit_minor) }}</td>
              <td style="text-align: right;">{{ fmtMoney(tb.summary.total_credit_minor) }}</td>
              <td style="text-align: right;">{{ fmtMoney(tb.summary.delta_minor) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

    <!-- 2. Income Statement -->
    <div v-if="activeTab === 'income-statement' && isData" class="hr-card">
      <h2 style="margin: 0 0 12px;">Statement of Profit or Loss ({{ dateFrom }} → {{ dateTo }})</h2>
      <div class="hr-kpi-grid" style="margin-bottom: 16px;">
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Revenue</span>
          <strong class="hr-kpi-val">{{ fmtMoney(isData.summary.revenue_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">COGS</span>
          <strong class="hr-kpi-val">{{ fmtMoney(isData.summary.cogs_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Gross Profit</span>
          <strong class="hr-kpi-val" style="color: #2563eb;">{{ fmtMoney(isData.summary.gross_profit_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Net Profit / (Loss)</span>
          <strong class="hr-kpi-val" :style="{ color: isData.summary.net_profit_minor >= 0 ? '#059669' : '#dc2626' }">
            {{ fmtMoney(isData.summary.net_profit_minor) }}
          </strong>
        </div>
      </div>

      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Account</th>
              <th style="text-align: right;">Amount</th>
            </tr>
          </thead>
          <tbody>
            <tr style="background: var(--hr-surface-alt); font-weight: 700;"><td colspan="3">REVENUE</td></tr>
            <tr v-for="r in isData.revenue_accounts" :key="'rev-'+r.account_id">
              <td>{{ r.account_code }}</td>
              <td>{{ r.name }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.net_minor) }}</td>
            </tr>
            <tr style="background: var(--hr-surface-alt); font-weight: 700;"><td colspan="3">COST OF GOODS SOLD</td></tr>
            <tr v-for="r in isData.cogs_accounts" :key="'cogs-'+r.account_id">
              <td>{{ r.account_code }}</td>
              <td>{{ r.name }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.net_minor) }}</td>
            </tr>
            <tr style="font-weight: 800;">
              <td colspan="2">GROSS PROFIT</td>
              <td style="text-align: right;">{{ fmtMoney(isData.summary.gross_profit_minor) }}</td>
            </tr>
            <tr style="background: var(--hr-surface-alt); font-weight: 700;"><td colspan="3">OPERATING EXPENSES</td></tr>
            <tr v-for="r in isData.expense_accounts" :key="'exp-'+r.account_id">
              <td>{{ r.account_code }}</td>
              <td>{{ r.name }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.net_minor) }}</td>
            </tr>
            <tr style="font-weight: 800; background: var(--hr-surface-alt);">
              <td colspan="2">NET PROFIT / (LOSS)</td>
              <td style="text-align: right;">{{ fmtMoney(isData.summary.net_profit_minor) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- 3. Balance Sheet -->
    <div v-if="activeTab === 'balance-sheet' && bsData" class="hr-card">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
        <h2 style="margin: 0;">Balance Sheet (As Of {{ bsData.as_of }})</h2>
        <span :class="bsData.summary.is_balanced ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">
          {{ bsData.summary.is_balanced ? 'Assets = Liabilities + Equity' : 'Imbalance Detected' }}
        </span>
      </div>
      <div class="hr-kpi-grid" style="margin-bottom: 16px;">
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Total Assets</span>
          <strong class="hr-kpi-val">{{ fmtMoney(bsData.summary.total_assets_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Total Liabilities</span>
          <strong class="hr-kpi-val">{{ fmtMoney(bsData.summary.total_liabilities_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Equity + Current Earnings</span>
          <strong class="hr-kpi-val">{{ fmtMoney(bsData.summary.total_equity_minor + bsData.summary.current_earnings_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Liabilities + Equity</span>
          <strong class="hr-kpi-val" style="color: #059669;">{{ fmtMoney(bsData.summary.total_liabilities_and_equity_minor) }}</strong>
        </div>
      </div>

      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Account</th>
              <th style="text-align: right;">Balance</th>
            </tr>
          </thead>
          <tbody>
            <tr style="background: var(--hr-surface-alt); font-weight: 700;"><td colspan="3">ASSETS</td></tr>
            <tr v-for="r in bsData.assets" :key="'a-'+r.account_id">
              <td>{{ r.account_code }}</td>
              <td>{{ r.name }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.net_minor) }}</td>
            </tr>
            <tr style="font-weight: 800;"><td colspan="2">TOTAL ASSETS</td><td style="text-align: right;">{{ fmtMoney(bsData.summary.total_assets_minor) }}</td></tr>

            <tr style="background: var(--hr-surface-alt); font-weight: 700;"><td colspan="3">LIABILITIES</td></tr>
            <tr v-for="r in bsData.liabilities" :key="'l-'+r.account_id">
              <td>{{ r.account_code }}</td>
              <td>{{ r.name }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.net_minor) }}</td>
            </tr>
            <tr style="font-weight: 800;"><td colspan="2">TOTAL LIABILITIES</td><td style="text-align: right;">{{ fmtMoney(bsData.summary.total_liabilities_minor) }}</td></tr>

            <tr style="background: var(--hr-surface-alt); font-weight: 700;"><td colspan="3">EQUITY &amp; RETAINED EARNINGS</td></tr>
            <tr v-for="r in bsData.equity" :key="'e-'+r.account_id">
              <td>{{ r.account_code }}</td>
              <td>{{ r.name }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.net_minor) }}</td>
            </tr>
            <tr>
              <td>CURRENT</td>
              <td>Current Period Earnings</td>
              <td style="text-align: right;">{{ fmtMoney(bsData.summary.current_earnings_minor) }}</td>
            </tr>
            <tr style="font-weight: 800; background: var(--hr-surface-alt);">
              <td colspan="2">TOTAL LIABILITIES &amp; EQUITY</td>
              <td style="text-align: right;">{{ fmtMoney(bsData.summary.total_liabilities_and_equity_minor) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- 4. Cash Flow Statement -->
    <div v-if="activeTab === 'cash-flow' && cfData" class="hr-card">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
        <h2 style="margin: 0;">Direct Cash Flow Statement ({{ dateFrom }} → {{ dateTo }})</h2>
        <span :class="cfData.summary.is_reconciled ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">
          {{ cfData.summary.is_reconciled ? 'Reconciled with Cash/Bank GL' : 'Check Cash Reconciliation' }}
        </span>
      </div>
      <div class="hr-kpi-grid" style="margin-bottom: 16px;">
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Opening Cash &amp; Bank</span>
          <strong class="hr-kpi-val">{{ fmtMoney(cfData.summary.opening_cash_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Operating Cash Flow</span>
          <strong class="hr-kpi-val">{{ fmtMoney(cfData.summary.operating_net_minor) }}</strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Net Cash Change</span>
          <strong class="hr-kpi-val" :style="{ color: cfData.summary.net_change_minor >= 0 ? '#059669' : '#dc2626' }">
            {{ fmtMoney(cfData.summary.net_change_minor) }}
          </strong>
        </div>
        <div class="hr-kpi-card">
          <span class="hr-kpi-label">Closing Cash &amp; Bank</span>
          <strong class="hr-kpi-val" style="color: #2563eb;">{{ fmtMoney(cfData.summary.closing_cash_minor) }}</strong>
        </div>
      </div>

      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Cash Flow Activity</th>
              <th style="text-align: right;">Inflow</th>
              <th style="text-align: right;">Outflow</th>
              <th style="text-align: right;">Net Movement</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="sec in cfSections" :key="sec.key">
              <tr style="background: var(--hr-surface-alt); font-weight: 700;">
                <td colspan="4">{{ sec.title }}</td>
              </tr>
              <tr v-if="!cfData[sec.key].length">
                <td colspan="4" style="color: var(--hr-muted);">No movements recorded in this section.</td>
              </tr>
              <tr v-for="row in cfData[sec.key]" :key="sec.key + row.label">
                <td>{{ row.label }}</td>
                <td style="text-align: right; color: #059669;">{{ fmtMoney(row.inflow_minor) }}</td>
                <td style="text-align: right; color: #dc2626;">{{ fmtMoney(row.outflow_minor) }}</td>
                <td style="text-align: right;"><strong>{{ fmtMoney(row.net_minor) }}</strong></td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import { localDateString } from '../../services/format';

const route = useRoute();
const router = useRouter();

const today = localDateString();
const yearStart = `${new Date().getFullYear()}-01-01`;

const validTabs = ['trial-balance', 'income-statement', 'balance-sheet', 'cash-flow'];
const activeTab = ref(validTabs.includes(route.query.tab) ? route.query.tab : 'trial-balance');
const dateFrom = ref(yearStart);
const dateTo = ref(today);
const asOf = ref(today);

const loading = ref(false);
const error = ref('');

const tb = ref(null);
const isData = ref(null);
const bsData = ref(null);
const cfData = ref(null);

const cfSections = [
  { key: 'operating', title: 'OPERATING ACTIVITIES' },
  { key: 'investing', title: 'INVESTING ACTIVITIES' },
  { key: 'financing', title: 'FINANCING ACTIVITIES' },
];

watch(
  () => route.query.tab,
  (t) => {
    if (validTabs.includes(t) && t !== activeTab.value) {
      activeTab.value = t;
      loadStatement();
    }
  }
);

function setTab(t) {
  activeTab.value = t;
  router.replace({ query: { tab: t } });
  loadStatement();
}

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function queryParams() {
  if (activeTab.value === 'balance-sheet') return { as_of: asOf.value };
  return { date_from: dateFrom.value, date_to: dateTo.value };
}

async function loadStatement() {
  loading.value = true;
  error.value = '';
  try {
    if (activeTab.value === 'trial-balance') {
      const res = await api.get('/gl/trial-balance', { params: queryParams() });
      tb.value = res.data?.data || null;
    } else if (activeTab.value === 'income-statement') {
      const res = await api.get('/gl/income-statement', { params: queryParams() });
      isData.value = res.data?.data || null;
    } else if (activeTab.value === 'balance-sheet') {
      const res = await api.get('/gl/balance-sheet', { params: queryParams() });
      bsData.value = res.data?.data || null;
    } else {
      const res = await api.get('/gl/cash-flow', { params: queryParams() });
      cfData.value = res.data?.data || null;
    }
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load financial statement.';
  } finally {
    loading.value = false;
  }
}

async function downloadPdf() {
  try {
    const res = await api.get(`/gl/statements/${activeTab.value}/pdf`, { params: queryParams(), responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Financial Statement PDF.';
  }
}

async function exportCsv() {
  try {
    const res = await api.get(`/gl/statements/${activeTab.value}/csv`, { params: queryParams(), responseType: 'blob' });
    const url = URL.createObjectURL(new Blob([res.data], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = `${activeTab.value}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  } catch {
    error.value = 'Failed to export CSV.';
  }
}

function printPage() {
  window.print();
}

onMounted(loadStatement);
</script>

<style scoped>
@media print {
  .no-print {
    display: none !important;
  }
}
</style>
