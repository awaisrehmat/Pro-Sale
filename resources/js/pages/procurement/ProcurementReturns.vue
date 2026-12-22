<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Purchase Returns &amp; Vendor Debit Notes</h1>
        <p>Return damaged or rejected stock against uninvoiced GRNs (GRNI reversal) or posted Vendor Invoices (AP Debit Note + PPV adjustment).</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="loadAll">Refresh</button>
        <button class="hr-btn hr-btn-primary" @click="openCreateModal">+ New Purchase Return</button>
      </div>
    </div>

    <div v-if="notice" class="hr-alert hr-alert-ok">{{ notice }}</div>
    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 4 KPI Cards -->
    <div class="hr-kpi-grid">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Posted Returns</span>
        <strong class="hr-kpi-val">{{ kpis.posted_count }}</strong>
        <span class="hr-kpi-sub">Active vendor debit notes</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Total Debit Notes</span>
        <strong class="hr-kpi-val" style="color: #dc2626;">{{ fmtMoney(kpis.total_debit_note_minor) }}</strong>
        <span class="hr-kpi-sub">Reversed from vendor balances</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">GRN Clearing Returns</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.grn_returns_minor) }}</strong>
        <span class="hr-kpi-sub">DR GRNI / CR Inventory</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Vendor AP Debit Notes</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.invoice_returns_minor) }}</strong>
        <span class="hr-kpi-sub">DR AP Control / CR Inventory</span>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));">
        <div>
          <label>Return Type</label>
          <select v-model="filters.return_type" @change="loadReturns">
            <option value="">All Types</option>
            <option value="GRN_RETURN">GRN Clearing Return</option>
            <option value="INVOICE_RETURN">Vendor Invoice Debit Note</option>
          </select>
        </div>
        <div>
          <label>Supplier</label>
          <select v-model="filters.supplier_id" @change="loadReturns">
            <option value="">All Suppliers</option>
            <option v-for="s in lookups.suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
        </div>
        <div>
          <label>Status</label>
          <select v-model="filters.status" @change="loadReturns">
            <option value="">All Statuses</option>
            <option value="POSTED">Posted</option>
            <option value="REVERSED">Reversed</option>
          </select>
        </div>
        <div>
          <label>Search</label>
          <input v-model="filters.search" type="text" placeholder="Return #, supplier, reason..." @keyup.enter="loadReturns" />
        </div>
      </div>
    </div>

    <!-- Returns Register -->
    <div class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Return #</th>
              <th>Date</th>
              <th>Type &amp; Source</th>
              <th>Supplier</th>
              <th>Reason</th>
              <th style="text-align: right;">Inventory Value</th>
              <th style="text-align: right;">Debit Note Total</th>
              <th>GL Voucher</th>
              <th>Status</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="10" style="text-align: center; padding: 28px;">Loading purchase returns...</td>
            </tr>
            <tr v-else-if="!returns.length">
              <td colspan="10" style="text-align: center; padding: 28px; color: var(--hr-muted);">
                No purchase returns recorded yet. Click <strong>+ New Purchase Return</strong> to issue a Vendor Debit Note.
              </td>
            </tr>
            <tr v-for="r in returnsPager.pagedItems.value" :key="r.id">
              <td><strong>{{ r.return_number }}</strong></td>
              <td>{{ fmtDate(r.return_date) }}</td>
              <td>
                <span :class="r.return_type === 'INVOICE_RETURN' ? 'hr-badge hr-badge-blue' : 'hr-badge hr-badge-amber'">
                  {{ r.return_type === 'INVOICE_RETURN' ? 'Invoice Debit Note' : 'GRN Return' }}
                </span>
                <div style="font-size: 12px; color: var(--hr-muted); margin-top: 2px;">
                  {{ r.return_type === 'INVOICE_RETURN' ? r.vendor_invoice?.document_number : r.receiving_order?.grn_number }}
                </div>
              </td>
              <td>{{ r.supplier?.name || '-' }}</td>
              <td>{{ r.reason }}</td>
              <td style="text-align: right;">{{ fmtMoney(r.total_inventory_minor) }}</td>
              <td style="text-align: right;">
                <strong>{{ fmtMoney(r.total_return_minor) }}</strong>
                <div v-if="r.total_variance_minor" style="font-size: 12px; color: #b45309;">
                  PPV {{ r.total_variance_minor > 0 ? '+' : '' }}{{ fmtMoney(r.total_variance_minor) }}
                </div>
              </td>
              <td>{{ r.gl_transaction?.journal_number || '-' }}</td>
              <td>
                <span :class="r.status === 'POSTED' ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">
                  {{ r.status }}
                </span>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="inspectReturn = r">View</button>
                <button class="hr-btn hr-btn-secondary hr-btn-sm" style="margin-left: 4px;" @click="downloadPdf(r)">PDF</button>
                <button
                  v-if="r.status === 'POSTED'"
                  class="hr-btn hr-btn-danger hr-btn-sm"
                  style="margin-left: 4px;"
                  @click="openReverseModal(r)"
                >
                  Reverse
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="returnsPager.page.value" :last-page="returnsPager.lastPage.value" :total="returnsPager.total.value" :per-page="returnsPager.perPage.value" :loading="loading" @page-change="returnsPager.setPage" @per-page-change="returnsPager.setPerPage" />
    </div>

    <!-- Create Purchase Return Modal -->
    <div v-if="showCreate" class="hr-modal-backdrop" @click.self="showCreate = false">
      <div class="hr-modal" style="max-width: 880px;">
        <div class="hr-modal-head">
          <h2>Issue Purchase Return / Vendor Debit Note</h2>
          <button class="hr-icon-btn" @click="showCreate = false">✕</button>
        </div>

        <form @submit.prevent="submitReturn">
          <div class="hr-form-grid">
            <div>
              <label>Return Source Mode *</label>
              <select v-model="form.return_type" @change="onTypeChange">
                <option value="GRN_RETURN">Against Uninvoiced GRN (Clears GRNI)</option>
                <option value="INVOICE_RETURN">Against Posted Vendor Invoice (AP Debit Note)</option>
              </select>
            </div>
            <div v-if="form.return_type === 'GRN_RETURN'">
              <label>Select Posted GRN *</label>
              <select v-model="form.receiving_order_id" required @change="onSourceChange">
                <option value="">-- Choose GRN with uninvoiced qty --</option>
                <option v-for="g in sources.grns" :key="g.id" :value="g.id">
                  {{ g.grn_number }} · {{ g.supplier_name }} ({{ g.received_date }})
                </option>
              </select>
            </div>
            <div v-else>
              <label>Select Posted Vendor Invoice *</label>
              <select v-model="form.vendor_invoice_id" required @change="onSourceChange">
                <option value="">-- Choose Posted Vendor Invoice --</option>
                <option v-for="inv in sources.invoices" :key="inv.id" :value="inv.id">
                  {{ inv.document_number }} ({{ inv.supplier_invoice_number }}) · {{ inv.supplier_name }}
                </option>
              </select>
            </div>
            <div>
              <label>Return Date *</label>
              <input v-model="form.return_date" type="date" required />
            </div>
            <div>
              <label>Return Reason *</label>
              <input v-model="form.reason" type="text" required placeholder="e.g., Damaged cartons, QA rejection, wrong specs" />
            </div>
          </div>

          <div style="margin-top: 12px;">
            <label>Inspection Notes (Optional)</label>
            <input v-model="form.notes" type="text" placeholder="Gate pass / carrier / vendor RMA reference" />
          </div>

          <!-- Returnable Lines Table -->
          <div v-if="form.lines.length" style="margin-top: 16px;">
            <h3 style="margin: 0 0 8px; font-size: 14px;">Returnable Line Items</h3>
            <div class="hr-table-wrap">
              <table class="hr-table">
                <thead>
                  <tr>
                    <th>Product</th>
                    <th style="text-align: right;">Max Returnable</th>
                    <th style="text-align: right;">In Stock</th>
                    <th style="text-align: right;">Return Qty</th>
                    <th style="text-align: right;">Inv. Cost</th>
                    <th style="text-align: right;">Vendor Rate</th>
                    <th style="text-align: right;">Debit Line</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(line, idx) in form.lines" :key="idx">
                    <td>
                      <strong>{{ line.product_name }}</strong>
                      <div style="font-size: 12px; color: var(--hr-muted);">{{ line.sku }}</div>
                    </td>
                    <td style="text-align: right;">{{ line.max_returnable_qty }} {{ line.unit }}</td>
                    <td style="text-align: right;">{{ line.current_stock }}</td>
                    <td style="text-align: right; width: 120px;">
                      <input
                        v-model.number="line.returned_qty"
                        type="number"
                        step="0.001"
                        min="0"
                        :max="line.max_returnable_qty"
                        style="text-align: right;"
                      />
                    </td>
                    <td style="text-align: right;">{{ fmtMoney(line.inventory_unit_cost_minor) }}</td>
                    <td style="text-align: right;">{{ fmtMoney(line.vendor_unit_price_minor) }}</td>
                    <td style="text-align: right;">
                      <strong>{{ fmtMoney(Math.round((line.returned_qty || 0) * line.vendor_unit_price_minor)) }}</strong>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div class="hr-kpi-grid" style="margin-top: 14px; grid-template-columns: repeat(3, 1fr);">
              <div class="hr-kpi-card">
                <span class="hr-kpi-label">Inventory Credit</span>
                <strong class="hr-kpi-val">{{ fmtMoney(previewTotals.inventoryMinor) }}</strong>
              </div>
              <div class="hr-kpi-card">
                <span class="hr-kpi-label">PPV Adjustment</span>
                <strong class="hr-kpi-val">{{ fmtMoney(previewTotals.varianceMinor) }}</strong>
              </div>
              <div class="hr-kpi-card">
                <span class="hr-kpi-label">Total Vendor Debit Note</span>
                <strong class="hr-kpi-val" style="color: #dc2626;">{{ fmtMoney(previewTotals.vendorMinor) }}</strong>
              </div>
            </div>
          </div>
          <div v-else style="margin-top: 14px; padding: 16px; border-radius: 10px; background: var(--hr-surface-alt); color: var(--hr-muted);">
            Select a posted GRN or Vendor Invoice above to load returnable items.
          </div>

          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="showCreate = false">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving || previewTotals.activeLines === 0">
              {{ saving ? 'Posting...' : 'Post Purchase Return & GL' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Inspector Modal -->
    <div v-if="inspectReturn" class="hr-modal-backdrop" @click.self="inspectReturn = null">
      <div class="hr-modal" style="max-width: 760px;">
        <div class="hr-modal-head">
          <h2>Vendor Debit Note · {{ inspectReturn.return_number }}</h2>
          <button class="hr-icon-btn" @click="inspectReturn = null">✕</button>
        </div>
        <div class="hr-form-grid" style="margin-bottom: 14px;">
          <div><strong>Supplier:</strong> {{ inspectReturn.supplier?.name }}</div>
          <div><strong>Return Type:</strong> {{ inspectReturn.return_type }}</div>
          <div><strong>Date:</strong> {{ fmtDate(inspectReturn.return_date) }}</div>
          <div><strong>GL Voucher:</strong> {{ inspectReturn.gl_transaction?.journal_number || '-' }}</div>
          <div><strong>Reason:</strong> {{ inspectReturn.reason }}</div>
          <div><strong>Debit Note Total:</strong> {{ fmtMoney(inspectReturn.total_return_minor) }}</div>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Product</th>
                <th style="text-align: right;">Returned Qty</th>
                <th style="text-align: right;">Inv. Cost</th>
                <th style="text-align: right;">Vendor Rate</th>
                <th style="text-align: right;">Line Debit</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="i in inspectReturn.items" :key="i.id">
                <td>{{ i.product?.name }} ({{ i.product?.sku }})</td>
                <td style="text-align: right;">{{ i.returned_qty }} {{ i.product?.unit }}</td>
                <td style="text-align: right;">{{ fmtMoney(i.inventory_unit_cost_minor) }}</td>
                <td style="text-align: right;">{{ fmtMoney(i.vendor_unit_price_minor) }}</td>
                <td style="text-align: right;"><strong>{{ fmtMoney(i.vendor_line_minor) }}</strong></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="hr-modal-foot">
          <button class="hr-btn hr-btn-secondary" @click="downloadPdf(inspectReturn)">Download Debit Note PDF</button>
          <button class="hr-btn hr-btn-primary" @click="inspectReturn = null">Close</button>
        </div>
      </div>
    </div>

    <!-- Reverse Modal -->
    <div v-if="reversingTarget" class="hr-modal-backdrop" @click.self="reversingTarget = null">
      <div class="hr-modal" style="max-width: 480px;">
        <div class="hr-modal-head">
          <h2>Reverse {{ reversingTarget.return_number }}</h2>
          <button class="hr-icon-btn" @click="reversingTarget = null">✕</button>
        </div>
        <form @submit.prevent="confirmReverse">
          <p style="margin-top: 0; color: var(--hr-muted);">
            This will restore returned inventory to stock, restore GRN/Invoice counters, and post an immutable mirror GL reversal.
          </p>
          <label>Reversal Reason *</label>
          <input v-model="reverseReason" type="text" required minlength="3" placeholder="e.g., Vendor rejected return / entered in error" />
          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="reversingTarget = null">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-danger" :disabled="saving">
              {{ saving ? 'Reversing...' : 'Confirm Reversal' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import api from '../../services/api';
import { localDateString } from '../../services/format';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const loading = ref(false);
const saving = ref(false);
const notice = ref('');
const error = ref('');
const returns = ref([]);
const returnsPager = useClientPagination(returns, 15);
const kpis = ref({ posted_count: 0, total_debit_note_minor: 0, grn_returns_minor: 0, invoice_returns_minor: 0 });
const lookups = ref({ suppliers: [] });
const sources = ref({ grns: [], invoices: [] });

const filters = reactive({ return_type: '', supplier_id: '', status: '', search: '' });

const showCreate = ref(false);
const inspectReturn = ref(null);
const reversingTarget = ref(null);
const reverseReason = ref('');

const today = localDateString();
const form = reactive({
  return_type: 'GRN_RETURN',
  receiving_order_id: '',
  vendor_invoice_id: '',
  return_date: today,
  reason: '',
  notes: '',
  lines: [],
});

const previewTotals = computed(() => {
  let inventoryMinor = 0;
  let vendorMinor = 0;
  let activeLines = 0;
  for (const l of form.lines) {
    const qty = Number(l.returned_qty || 0);
    if (qty > 0) {
      activeLines++;
      inventoryMinor += Math.round(qty * l.inventory_unit_cost_minor);
      vendorMinor += Math.round(qty * l.vendor_unit_price_minor);
    }
  }
  return { inventoryMinor, vendorMinor, varianceMinor: vendorMinor - inventoryMinor, activeLines };
});

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fmtDate(v) {
  if (!v) return '-';
  return String(v).slice(0, 10);
}

async function loadReturns() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get('/procurement/returns', { params: filters });
    returns.value = res.data?.data?.returns || [];
    kpis.value = res.data?.data?.kpis || kpis.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load purchase returns.';
  } finally {
    loading.value = false;
  }
}

async function loadLookupsAndSources() {
  const [lRes, sRes] = await Promise.all([
    api.get('/procurement/lookups'),
    api.get('/procurement/returns/sources'),
  ]);
  lookups.value = lRes.data?.data || { suppliers: [] };
  sources.value = sRes.data?.data || { grns: [], invoices: [] };
}

async function loadAll() {
  await Promise.all([loadReturns(), loadLookupsAndSources()]);
}

async function openCreateModal() {
  error.value = '';
  await loadLookupsAndSources();
  form.return_type = sources.value.grns.length ? 'GRN_RETURN' : 'INVOICE_RETURN';
  form.receiving_order_id = '';
  form.vendor_invoice_id = '';
  form.return_date = today;
  form.reason = '';
  form.notes = '';
  form.lines = [];
  showCreate.value = true;
}

function onTypeChange() {
  form.receiving_order_id = '';
  form.vendor_invoice_id = '';
  form.lines = [];
}

function onSourceChange() {
  form.lines = [];
  if (form.return_type === 'GRN_RETURN') {
    const grn = sources.value.grns.find((g) => String(g.id) === String(form.receiving_order_id));
    if (grn) {
      form.lines = grn.items.map((i) => ({ ...i, returned_qty: 0 }));
    }
  } else {
    const inv = sources.value.invoices.find((v) => String(v.id) === String(form.vendor_invoice_id));
    if (inv) {
      form.lines = inv.items.map((i) => ({ ...i, returned_qty: 0 }));
    }
  }
}

async function submitReturn() {
  const items = form.lines
    .filter((l) => Number(l.returned_qty) > 0)
    .map((l) =>
      form.return_type === 'GRN_RETURN'
        ? { receiving_order_item_id: l.receiving_order_item_id, returned_qty: Number(l.returned_qty) }
        : { vendor_invoice_item_id: l.vendor_invoice_item_id, returned_qty: Number(l.returned_qty) }
    );

  if (!items.length) {
    error.value = 'Enter a return quantity greater than zero for at least one line item.';
    return;
  }

  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const payload = {
      return_type: form.return_type,
      receiving_order_id: form.return_type === 'GRN_RETURN' ? Number(form.receiving_order_id) : null,
      vendor_invoice_id: form.return_type === 'INVOICE_RETURN' ? Number(form.vendor_invoice_id) : null,
      return_date: form.return_date,
      reason: form.reason,
      notes: form.notes || null,
      items,
    };
    const res = await api.post('/procurement/returns', payload);
    notice.value = res.data?.message || 'Purchase return posted.';
    showCreate.value = false;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to post purchase return.');
  } finally {
    saving.value = false;
  }
}

function openReverseModal(r) {
  reversingTarget.value = r;
  reverseReason.value = '';
}

async function confirmReverse() {
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/procurement/returns/${reversingTarget.value.id}/reverse`, {
      reason: reverseReason.value,
    });
    notice.value = res.data?.message || 'Purchase return reversed.';
    reversingTarget.value = null;
    await loadAll();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to reverse purchase return.';
  } finally {
    saving.value = false;
  }
}

async function downloadPdf(r) {
  try {
    const res = await api.get(`/procurement/returns/${r.id}/pdf`, { responseType: 'blob' });
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
    window.open(url, '_blank');
  } catch {
    error.value = 'Failed to generate Vendor Debit Note PDF.';
  }
}

onMounted(loadAll);
</script>
