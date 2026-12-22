<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Bank &amp; Cash Reconciliation</h1>
        <p>Match immutable GL Bank &amp; Cash ledger entries against external bank statements, verify exact zero difference, and print official Reconciliation Statements.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="loadWorkspace">Refresh</button>
        <button v-if="canReconcile" class="hr-btn hr-btn-secondary" :disabled="saving || !selectedAccountId" @click="saveDraft">
          {{ saving ? 'Saving...' : 'Save Draft' }}
        </button>
        <button
          v-if="canReconcile"
          class="hr-btn hr-btn-primary"
          :disabled="saving || !workspace?.draft || liveBridge.differenceMinor !== 0"
          @click="finalizeCurrent"
        >
          Finalize Reconciliation
        </button>
      </div>
    </div>

    <div v-if="notice" class="hr-alert hr-alert-ok">{{ notice }}</div>
    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- Account & Statement Controls -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); align-items: end;">
        <div>
          <label>Bank / Cash Account *</label>
          <select v-model="selectedAccountId" @change="loadWorkspace">
            <option value="">-- Select Account --</option>
            <option v-for="a in accounts" :key="a.id" :value="a.id">
              {{ a.account_code }} · {{ a.name }} (Book: {{ fmtMoney(a.book_balance_minor) }})
            </option>
          </select>
        </div>
        <div>
          <label>Statement Closing Date *</label>
          <input v-model="statementDate" type="date" @change="loadWorkspace" />
        </div>
        <div>
          <label>External Bank Statement Closing Balance (PKR) *</label>
          <input v-model.number="statementClosing" type="number" step="0.01" />
        </div>
        <div>
          <label>Notes / Statement Reference</label>
          <input v-model="notes" type="text" placeholder="e.g., HBL Statement Dec 2026" />
        </div>
      </div>
    </div>

    <!-- Live Book-to-Bank Reconciliation Bridge -->
    <div v-if="workspace" class="hr-kpi-grid" style="margin-bottom: 16px;">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">GL Book Balance</span>
        <strong class="hr-kpi-val">{{ fmtMoney(workspace.book_balance_minor) }}</strong>
        <span class="hr-kpi-sub">As of {{ workspace.statement_date }}</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Cleared GL Balance</span>
        <strong class="hr-kpi-val" style="color: #2563eb;">{{ fmtMoney(liveBridge.clearedMinor) }}</strong>
        <span class="hr-kpi-sub">Prior {{ fmtMoney(workspace.prior_cleared_balance_minor) }} + Checked</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Statement Closing Balance</span>
        <strong class="hr-kpi-val">{{ fmtMoney(liveBridge.statementMinor) }}</strong>
        <span class="hr-kpi-sub">External bank balance</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Reconciliation Difference</span>
        <strong class="hr-kpi-val" :style="{ color: liveBridge.differenceMinor === 0 ? '#059669' : '#dc2626' }">
          {{ fmtMoney(liveBridge.differenceMinor) }}
        </strong>
        <span class="hr-kpi-sub">{{ liveBridge.differenceMinor === 0 ? 'Ready to finalize' : 'Must equal 0.00 to finalize' }}</span>
      </div>
    </div>

    <!-- Unreconciled Entries Checklist -->
    <div v-if="workspace" class="hr-card" style="margin-bottom: 16px;">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
        <h2 style="margin: 0; font-size: 16px;">Unreconciled Bank / Cash Ledger Entries ({{ entries.length }})</h2>
        <div v-if="canReconcile" style="display: flex; gap: 8px;">
          <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="toggleAll(true)">Check All</button>
          <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="toggleAll(false)">Uncheck All</button>
        </div>
      </div>
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th style="width: 44px; text-align: center;">Clear</th>
              <th>Date</th>
              <th>Journal #</th>
              <th>Event</th>
              <th>Description</th>
              <th style="text-align: right;">Deposit (DR)</th>
              <th style="text-align: right;">Payment (CR)</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!entries.length">
              <td colspan="7" style="text-align: center; padding: 24px; color: var(--hr-muted);">
                All ledger entries up to {{ workspace.statement_date }} are already reconciled!
              </td>
            </tr>
            <tr v-for="e in entriesPager.pagedItems.value" :key="e.ledger_entry_id">
              <td style="text-align: center;">
                <input v-model="e.is_cleared" type="checkbox" style="width: auto;" />
              </td>
              <td>{{ e.posting_date }}</td>
              <td><strong>{{ e.journal_number }}</strong></td>
              <td><span class="hr-badge hr-badge-blue">{{ e.event_type }}</span></td>
              <td>{{ e.description }}</td>
              <td style="text-align: right; color: #059669;">{{ e.debit_minor ? fmtMoney(e.debit_minor) : '-' }}</td>
              <td style="text-align: right; color: #dc2626;">{{ e.credit_minor ? fmtMoney(e.credit_minor) : '-' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="entriesPager.page.value" :last-page="entriesPager.lastPage.value" :total="entriesPager.total.value" :per-page="entriesPager.perPage.value" @page-change="entriesPager.setPage" @per-page-change="entriesPager.setPerPage" />
    </div>

    <!-- Reconciliation History -->
    <div v-if="workspace" class="hr-card">
      <h2 style="margin: 0 0 10px; font-size: 16px;">Reconciliation Statements History</h2>
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Ref #</th>
              <th>Statement Date</th>
              <th style="text-align: right;">Book Balance</th>
              <th style="text-align: right;">Statement Balance</th>
              <th style="text-align: right;">Difference</th>
              <th>Status</th>
              <th style="text-align: right;">PDF</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!workspace.history.length">
              <td colspan="7" style="text-align: center; padding: 20px; color: var(--hr-muted);">No reconciliation statements saved yet.</td>
            </tr>
            <tr v-for="h in historyPager.pagedItems.value" :key="h.id">
              <td><strong>{{ h.reconciliation_number }}</strong></td>
              <td>{{ String(h.statement_date || '').slice(0, 10) }}</td>
              <td style="text-align: right;">{{ fmtMoney(h.book_balance_minor) }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(h.statement_closing_minor) }}</strong></td>
              <td style="text-align: right;">{{ fmtMoney(h.difference_minor) }}</td>
              <td><span :class="h.status === 'FINALIZED' ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-amber'">{{ h.status }}</span></td>
              <td style="text-align: right;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="downloadPdf(h)">Statement PDF</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="historyPager.page.value" :last-page="historyPager.lastPage.value" :total="historyPager.total.value" :per-page="historyPager.perPage.value" @page-change="historyPager.setPage" @per-page-change="historyPager.setPerPage" />
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const canReconcile = computed(() => can('gl.manual_journal'));
const today = localDateString();
const accounts = ref([]);
const selectedAccountId = ref('');
const statementDate = ref(today);
const statementClosing = ref(0);
const notes = ref('');

const workspace = ref(null);
const entries = ref([]);
const entriesPager = useClientPagination(entries, 15);
const historyPager = useClientPagination(() => workspace.value?.history || [], 10);
const saving = ref(false);
const notice = ref('');
const error = ref('');

const liveBridge = computed(() => {
  const prior = Number(workspace.value?.prior_cleared_balance_minor || 0);
  const checkedNet = entries.value.filter((e) => e.is_cleared).reduce((sum, e) => sum + Number(e.net_minor || 0), 0);
  const clearedMinor = prior + checkedNet;
  const statementMinor = Math.round(Number(statementClosing.value || 0) * 100);
  return { clearedMinor, statementMinor, differenceMinor: statementMinor - clearedMinor };
});

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function toggleAll(val) {
  entries.value.forEach((e) => {
    e.is_cleared = val;
  });
}

async function loadAccounts() {
  try {
    const res = await api.get('/gl/bank-reconciliations/accounts');
    accounts.value = res.data?.data || [];
    if (!selectedAccountId.value && accounts.value.length) {
      selectedAccountId.value = accounts.value[0].id;
    }
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load bank/cash accounts.';
  }
}

async function loadWorkspace() {
  if (!selectedAccountId.value) return;
  error.value = '';
  try {
    const res = await api.get('/gl/bank-reconciliations/workspace', {
      params: { account_id: selectedAccountId.value, statement_date: statementDate.value },
    });
    const d = res.data?.data;
    workspace.value = d;
    entries.value = (d?.unreconciled_entries || []).map((e) => ({ ...e }));
    if (d?.draft) {
      statementClosing.value = Number((d.draft.statement_closing_minor || 0) / 100);
      notes.value = d.draft.notes || '';
    } else {
      statementClosing.value = Number((d?.book_balance_minor || 0) / 100);
      notes.value = '';
    }
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load reconciliation workspace.';
  }
}

async function saveDraft() {
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const clearedIds = entries.value.filter((e) => e.is_cleared).map((e) => e.ledger_entry_id);
    const res = await api.post('/gl/bank-reconciliations/draft', {
      account_id: Number(selectedAccountId.value),
      statement_date: statementDate.value,
      statement_closing: Number(statementClosing.value || 0),
      notes: notes.value || null,
      cleared_entry_ids: clearedIds,
    });
    notice.value = res.data?.message || 'Draft saved.';
    await loadWorkspace();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to save draft.');
  } finally {
    saving.value = false;
  }
}

async function finalizeCurrent() {
  if (!workspace.value?.draft) return;
  if (!window.confirm('Finalize and permanently lock this bank reconciliation? Matched entries will be sealed.')) return;
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    // Save latest selection first so draft reflects current UI checkboxes
    const clearedIds = entries.value.filter((e) => e.is_cleared).map((e) => e.ledger_entry_id);
    const saveRes = await api.post('/gl/bank-reconciliations/draft', {
      account_id: Number(selectedAccountId.value),
      statement_date: statementDate.value,
      statement_closing: Number(statementClosing.value || 0),
      notes: notes.value || null,
      cleared_entry_ids: clearedIds,
    });
    const draftId = saveRes.data?.data?.id || workspace.value.draft.id;
    const finRes = await api.post(`/gl/bank-reconciliations/${draftId}/finalize`);
    notice.value = finRes.data?.message || 'Bank reconciliation finalized.';
    await Promise.all([loadAccounts(), loadWorkspace()]);
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to finalize reconciliation.');
  } finally {
    saving.value = false;
  }
}

async function downloadPdf(h) {
  try {
    const res = await api.get(`/gl/bank-reconciliations/${h.id}/pdf`, { responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Reconciliation PDF.';
  }
}

onMounted(async () => {
  await loadAccounts();
  await loadWorkspace();
});
</script>
