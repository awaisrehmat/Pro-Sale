<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Sub-Ledgers &amp; GL Integrity Control Center</h1>
        <p>1:1 party reconciliation across Customer AR, Vendor AP, GRNI Clearing, Employee Loans, and Payroll Payables + SHA-256 hash chain audit.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-primary" @click="loadAll">Re-Run Audit</button>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- SHA-256 GL Integrity Audit Strip -->
    <div v-if="recon" class="hr-kpi-grid" style="margin-bottom: 16px;">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Overall Ledger Health</span>
        <strong class="hr-kpi-val" :style="{ color: recon.healthy ? '#059669' : '#dc2626' }">
          {{ recon.healthy ? '100% Healthy' : 'Needs Review' }}
        </strong>
        <span class="hr-kpi-sub">Zero-Sum Δ: {{ fmtMoney(recon.zero_sum?.delta_minor) }}</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">GRNI Clearing Recon</span>
        <strong class="hr-kpi-val" :style="{ color: recon.grni_reconciliation?.is_reconciled ? '#059669' : '#dc2626' }">
          {{ recon.grni_reconciliation?.is_reconciled ? 'Exact Match' : 'Drift' }}
        </strong>
        <span class="hr-kpi-sub">Open GRNI {{ fmtMoney(recon.grni_reconciliation?.gl_grni_minor) }}</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Employee Loans 1:1</span>
        <strong class="hr-kpi-val" :style="{ color: recon.employee_loans_reconciliation?.is_reconciled ? '#059669' : '#dc2626' }">
          {{ recon.employee_loans_reconciliation?.is_reconciled ? 'Exact Match' : 'Drift' }}
        </strong>
        <span class="hr-kpi-sub">Loans GL {{ fmtMoney(recon.employee_loans_reconciliation?.gl_loans_minor) }}</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">SHA-256 Hash Chain</span>
        <strong class="hr-kpi-val" :style="{ color: recon.hash_chain?.is_valid ? '#059669' : '#dc2626' }">
          {{ recon.hash_chain?.is_valid ? 'Tamper-Free' : 'Broken Chain' }}
        </strong>
        <span class="hr-kpi-sub">{{ recon.hash_chain?.transaction_count || 0 }} verified journals</span>
      </div>
    </div>

    <!-- Control Account Tabs -->
    <div class="hr-tabs" style="margin-bottom: 14px;">
      <button
        v-for="tab in controlTabs"
        :key="tab.key"
        :class="['hr-tab', activeControl === tab.key && 'active']"
        @click="selectControl(tab.key)"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- Control Summary Card -->
    <div v-if="summary" class="hr-card">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; flex-wrap: wrap; gap: 10px;">
        <div>
          <h2 style="margin: 0; font-size: 17px;">{{ summary.title }}</h2>
          <div v-if="summary.account" style="font-size: 13px; color: var(--hr-muted);">
            GL Account: <strong>{{ summary.account.account_code }} · {{ summary.account.name }}</strong> (Normal: {{ summary.account.normal_balance }})
          </div>
        </div>
        <div style="display: flex; gap: 10px; align-items: center;">
          <span>GL Control: <strong>{{ fmtMoney(summary.control_balance_minor) }}</strong></span>
          <span>Sub-Ledger Sum: <strong>{{ fmtMoney(summary.subledger_sum_minor) }}</strong></span>
          <span :class="summary.is_reconciled ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">
            {{ summary.is_reconciled ? '1:1 Reconciled' : `Delta ${fmtMoney(summary.delta_minor)}` }}
          </span>
        </div>
      </div>

      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Code</th>
              <th>Party Name</th>
              <th style="text-align: right;">Entries</th>
              <th>Last Activity</th>
              <th style="text-align: right;">Total Debits</th>
              <th style="text-align: right;">Total Credits</th>
              <th style="text-align: right;">Closing Balance</th>
              <th style="text-align: right;">Statement</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="8" style="text-align: center; padding: 24px;">Loading sub-ledger...</td>
            </tr>
            <tr v-else-if="!summary.rows.length">
              <td colspan="8" style="text-align: center; padding: 24px; color: var(--hr-muted);">No sub-ledger postings recorded on this control account yet.</td>
            </tr>
            <tr v-for="r in rowsPager.pagedItems.value" :key="r.party_id">
              <td><strong>{{ r.party_code }}</strong></td>
              <td>{{ r.party_name }}</td>
              <td style="text-align: right;">{{ r.entry_count }}</td>
              <td>{{ r.last_date || '-' }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.debit_minor) }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.credit_minor) }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(r.balance_minor) }}</strong></td>
              <td style="text-align: right;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="openPartyLedger(r)">Drill Down</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="rowsPager.page.value" :last-page="rowsPager.lastPage.value" :total="rowsPager.total.value" :per-page="rowsPager.perPage.value" :loading="loading" @page-change="rowsPager.setPage" @per-page-change="rowsPager.setPerPage" />
    </div>

    <!-- Party Running Ledger Modal -->
    <div v-if="partyLedger" class="hr-modal-backdrop" @click.self="partyLedger = null">
      <div class="hr-modal" style="max-width: 900px;">
        <div class="hr-modal-head">
          <h2>{{ partyLedger.party?.name }} ({{ partyLedger.party?.code }}) · Sub-Ledger Statement</h2>
          <button class="hr-icon-btn" @click="partyLedger = null">✕</button>
        </div>
        <div style="display: flex; gap: 16px; margin-bottom: 12px; font-size: 13px;">
          <div>Account: <strong>{{ partyLedger.account?.account_code }} · {{ partyLedger.account?.name }}</strong></div>
          <div>Closing Balance: <strong>{{ fmtMoney(partyLedger.closing_balance_minor) }}</strong></div>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Date</th>
                <th>Journal #</th>
                <th>Event / Memo</th>
                <th style="text-align: right;">Debit</th>
                <th style="text-align: right;">Credit</th>
                <th style="text-align: right;">Running Balance</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="e in ledgerPager.pagedItems.value" :key="e.id">
                <td>{{ e.posting_date }}</td>
                <td><strong>{{ e.journal_number }}</strong></td>
                <td>
                  <div>{{ e.event_type }}</div>
                  <div style="font-size: 12px; color: var(--hr-muted);">{{ e.memo }}</div>
                </td>
                <td style="text-align: right;">{{ e.debit_minor ? fmtMoney(e.debit_minor) : '-' }}</td>
                <td style="text-align: right;">{{ e.credit_minor ? fmtMoney(e.credit_minor) : '-' }}</td>
                <td style="text-align: right;"><strong>{{ fmtMoney(e.running_balance_minor) }}</strong></td>
              </tr>
            </tbody>
          </table>
        </div>
        <DataPagination :page="ledgerPager.page.value" :last-page="ledgerPager.lastPage.value" :total="ledgerPager.total.value" :per-page="ledgerPager.perPage.value" @page-change="ledgerPager.setPage" @per-page-change="ledgerPager.setPerPage" />
        <div class="hr-modal-foot">
          <button class="hr-btn hr-btn-primary" @click="partyLedger = null">Close</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const route = useRoute();
const router = useRouter();

const controlTabs = [
  { key: 'CUSTOMER', label: 'Customer AR' },
  { key: 'VENDOR', label: 'Vendor AP' },
  { key: 'GRNI', label: 'GRNI Clearing' },
  { key: 'EMPLOYEE_LOANS', label: 'Employee Loans' },
  { key: 'NET_SALARY', label: 'Net Salary Payable' },
];

const activeControl = ref(controlTabs.some((t) => t.key === route.query.control) ? route.query.control : 'CUSTOMER');
const loading = ref(false);
const error = ref('');
const recon = ref(null);
const summary = ref(null);
const partyLedger = ref(null);
const rowsPager = useClientPagination(() => summary.value?.rows || [], 15);
const ledgerPager = useClientPagination(() => partyLedger.value?.entries || [], 15);

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

async function loadControl() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get(`/gl/subledgers/${activeControl.value}`);
    summary.value = res.data?.data || null;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load sub-ledger summary.';
  } finally {
    loading.value = false;
  }
}

async function loadAll() {
  error.value = '';
  try {
    const [rRes] = await Promise.all([api.get('/gl/reconciliation'), loadControl()]);
    recon.value = rRes.data?.data || null;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to run GL reconciliation audit.';
  }
}

function selectControl(key) {
  activeControl.value = key;
  router.replace({ query: { control: key } });
  loadControl();
}

watch(
  () => route.query.control,
  (val) => {
    const next = controlTabs.some((t) => t.key === val) ? val : 'CUSTOMER';
    if (next !== activeControl.value) {
      activeControl.value = next;
      partyLedger.value = null;
      loadControl();
    }
  }
);

async function openPartyLedger(row) {
  try {
    const res = await api.get(`/gl/subledgers/${activeControl.value}/${row.party_id}`);
    partyLedger.value = res.data?.data || null;
  } catch {
    error.value = 'Failed to load party sub-ledger statement.';
  }
}

onMounted(loadAll);
</script>
