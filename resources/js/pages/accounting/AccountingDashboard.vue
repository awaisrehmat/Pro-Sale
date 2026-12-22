<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Finance &amp; Accounting Executive Dashboard</h1>
        <p>Live double-entry liquidity, Balance Sheet equation, YTD profit, controlled sub-ledger balances, and SHA-256 ledger integrity.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="load">Refresh</button>
        <router-link class="hr-btn hr-btn-secondary" to="/accounting/subledgers">Sub-Ledgers</router-link>
        <router-link class="hr-btn hr-btn-primary" to="/accounting/statements">Financial Statements</router-link>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 6 Clickable KPIs -->
    <div class="hr-kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));">
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/accounting/statements?tab=cash-flow')">
        <span class="hr-kpi-label">Cash &amp; Bank Liquidity</span>
        <strong class="hr-kpi-val" style="color: #2563eb;">{{ fmtMoney(kpis.liquidity_minor) }}</strong>
        <span class="hr-kpi-sub">Cash {{ fmtMoney(kpis.cash_minor) }} · Bank {{ fmtMoney(kpis.bank_minor) }}</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/accounting/statements?tab=balance-sheet')">
        <span class="hr-kpi-label">Total Assets</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.total_assets_minor) }}</strong>
        <span class="hr-kpi-sub">Inventory {{ fmtMoney(kpis.inventory_minor) }}</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/accounting/statements?tab=income-statement')">
        <span class="hr-kpi-label">Net Profit (YTD)</span>
        <strong class="hr-kpi-val" :style="{ color: kpis.net_profit_minor >= 0 ? '#059669' : '#dc2626' }">
          {{ fmtMoney(kpis.net_profit_minor) }}
        </strong>
        <span class="hr-kpi-sub">Revenue {{ fmtMoney(kpis.revenue_minor) }}</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/accounting/subledgers?control=CUSTOMER')">
        <span class="hr-kpi-label">Open AR Receivables</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.open_ar_minor) }}</strong>
        <span class="hr-kpi-sub">Customer control ledger</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/accounting/subledgers?control=VENDOR')">
        <span class="hr-kpi-label">Open AP &amp; GRNI</span>
        <strong class="hr-kpi-val" style="color: #d97706;">{{ fmtMoney(kpis.open_ap_grni_minor) }}</strong>
        <span class="hr-kpi-sub">Vendor payables + clearing</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/accounting/subledgers')">
        <span class="hr-kpi-label">GL Chain Integrity</span>
        <strong class="hr-kpi-val" :style="{ color: kpis.gl_healthy ? '#059669' : '#dc2626' }">
          {{ kpis.gl_healthy ? '100% Healthy' : 'Check Alert' }}
        </strong>
        <span class="hr-kpi-sub">{{ kpis.tx_count }} SHA-256 verified journals</span>
      </div>
    </div>

    <!-- Sub-Ledger Controls & Cash Flow Snapshot -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 16px; margin-bottom: 16px;">
      <div class="hr-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <h2 style="margin: 0; font-size: 16px;">Controlled Sub-Ledger Balances</h2>
          <router-link to="/accounting/subledgers" style="font-size: 13px;">Reconcile →</router-link>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Control Account</th>
                <th>System Tag</th>
                <th style="text-align: right;">GL Balance</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="s in data.subledger_controls"
                :key="s.key"
                style="cursor: pointer;"
                @click="$router.push(`/accounting/subledgers?control=${s.key}`)"
              >
                <td><strong>{{ s.label }}</strong></td>
                <td><span class="hr-badge hr-badge-blue">{{ s.tag }}</span></td>
                <td style="text-align: right;"><strong>{{ fmtMoney(s.balance_minor) }}</strong></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="hr-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <h2 style="margin: 0; font-size: 16px;">Balance Sheet &amp; Cash Flow Pulse</h2>
          <span :class="data.balance_sheet_summary.is_balanced ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">
            {{ data.balance_sheet_summary.is_balanced ? 'A = L + E Balanced' : 'Check Balance' }}
          </span>
        </div>
        <div style="display: grid; gap: 10px;">
          <div style="display: flex; justify-content: space-between; padding: 10px 12px; border-radius: 8px; background: var(--hr-surface-alt);">
            <span>Operating Cash Flow ({{ data.period.from }} → {{ data.period.to }})</span>
            <strong>{{ fmtMoney(data.cash_flow_summary.operating_net_minor) }}</strong>
          </div>
          <div style="display: flex; justify-content: space-between; padding: 10px 12px; border-radius: 8px; background: var(--hr-surface-alt);">
            <span>Opening Cash &amp; Bank</span>
            <strong>{{ fmtMoney(data.cash_flow_summary.opening_cash_minor) }}</strong>
          </div>
          <div style="display: flex; justify-content: space-between; padding: 10px 12px; border-radius: 8px; background: var(--hr-surface-alt);">
            <span>Closing Cash &amp; Bank</span>
            <strong style="color: #2563eb;">{{ fmtMoney(data.cash_flow_summary.closing_cash_minor) }}</strong>
          </div>
          <div style="display: flex; justify-content: space-between; padding: 10px 12px; border-radius: 8px; background: var(--hr-surface-alt);">
            <span>Total Liabilities + Equity + Earnings</span>
            <strong>{{ fmtMoney(data.balance_sheet_summary.total_liabilities_and_equity_minor) }}</strong>
          </div>
        </div>
      </div>
    </div>

    <!-- Recent GL Vouchers -->
    <div class="hr-card">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
        <h2 style="margin: 0; font-size: 16px;">Recent Posted General Ledger Vouchers</h2>
        <router-link to="/general-ledger" style="font-size: 13px;">Open General Ledger →</router-link>
      </div>
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Voucher #</th>
              <th>Date</th>
              <th>Event</th>
              <th>Narration</th>
              <th style="text-align: right;">Amount</th>
              <th style="text-align: right;">PDF</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!data.recent_journals.length">
              <td colspan="6" style="text-align: center; padding: 20px; color: var(--hr-muted);">No GL transactions posted yet.</td>
            </tr>
            <tr v-for="j in data.recent_journals" :key="j.id">
              <td><strong>{{ j.journal_number }}</strong></td>
              <td>{{ String(j.posting_date || '').slice(0, 10) }}</td>
              <td><span class="hr-badge hr-badge-blue">{{ j.event_type }}</span></td>
              <td>{{ j.description || '-' }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(j.total_debit_minor) }}</strong></td>
              <td style="text-align: right;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="openVoucherPdf(j)">Voucher PDF</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../../services/api';

const error = ref('');
const data = ref({
  period: { from: '', to: '' },
  kpis: {
    liquidity_minor: 0,
    cash_minor: 0,
    bank_minor: 0,
    total_assets_minor: 0,
    total_liabilities_minor: 0,
    net_profit_minor: 0,
    revenue_minor: 0,
    open_ar_minor: 0,
    open_ap_grni_minor: 0,
    inventory_minor: 0,
    gl_healthy: true,
    tx_count: 0,
  },
  balance_sheet_summary: { is_balanced: true, total_liabilities_and_equity_minor: 0 },
  cash_flow_summary: { operating_net_minor: 0, opening_cash_minor: 0, closing_cash_minor: 0 },
  subledger_controls: [],
  recent_journals: [],
});

const kpis = computed(() => data.value.kpis);

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

async function load() {
  error.value = '';
  try {
    const res = await api.get('/gl/dashboard');
    data.value = res.data?.data || data.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load finance dashboard.';
  }
}

async function openVoucherPdf(j) {
  try {
    const res = await api.get(`/gl/transactions/${j.id}/pdf`, { responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Journal Voucher PDF.';
  }
}

onMounted(load);
</script>
