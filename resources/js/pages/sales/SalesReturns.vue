<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Sales Returns &amp; Customer Credit Notes</h1>
        <p>Process returned goods against posted Sales Invoices with atomic inventory restock, balanced Revenue/Tax/AR/COGS GL credit notes, and official Credit Note PDFs.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="loadAll">Refresh</button>
        <button v-if="canCreate" class="hr-btn hr-btn-primary" @click="openCreate">+ New Credit Note / Return</button>
      </div>
    </div>

    <div v-if="notice" class="hr-alert hr-alert-ok">{{ notice }}</div>
    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 4 KPI Cards -->
    <div class="hr-kpi-grid">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Posted Credit Notes</span>
        <strong class="hr-kpi-val">{{ kpis.posted_count }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Total Credits Issued</span>
        <strong class="hr-kpi-val" style="color: #dc2626;">{{ fmtMoney(kpis.total_credit_minor) }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">AR Credit Adjustments</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.ar_credit_minor) }}</strong>
        <span class="hr-kpi-sub">Credited to customer AR</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Cash / Bank Refunds</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.cash_bank_refund_minor) }}</strong>
        <span class="hr-kpi-sub">Direct payout refunds</span>
      </div>
    </div>

    <!-- Filters -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));">
        <div>
          <label>Customer</label>
          <select v-model="filters.customer_id" @change="loadReturns">
            <option value="">All Customers</option>
            <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
        <div>
          <label>Settlement Mode</label>
          <select v-model="filters.refund_mode" @change="loadReturns">
            <option value="">All Modes</option>
            <option value="AR_CREDIT">AR Credit Note</option>
            <option value="CASH_REFUND">Cash Refund</option>
            <option value="BANK_REFUND">Bank Refund</option>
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
          <input v-model="filters.search" type="text" placeholder="Credit Note #, Invoice #, customer..." @keyup.enter="loadReturns" />
        </div>
      </div>
    </div>

    <!-- Returns Register -->
    <div class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Credit Note #</th>
              <th>Date</th>
              <th>Original Invoice</th>
              <th>Customer</th>
              <th>Mode</th>
              <th>Reason</th>
              <th style="text-align: right;">Credit Total</th>
              <th style="text-align: right;">COGS Restocked</th>
              <th>GL Voucher</th>
              <th>Status</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="11" style="text-align: center; padding: 28px;">Loading sales returns...</td>
            </tr>
            <tr v-else-if="!returns.length">
              <td colspan="11" style="text-align: center; padding: 28px; color: var(--hr-muted);">No sales returns recorded yet.</td>
            </tr>
            <tr v-for="r in returnsPager.pagedItems.value" :key="r.id">
              <td><strong>{{ r.return_number }}</strong></td>
              <td>{{ fmtDate(r.return_date) }}</td>
              <td>{{ r.sale?.sale_number || '-' }}</td>
              <td>{{ r.customer?.name || '-' }}</td>
              <td>
                <span :class="r.refund_mode === 'AR_CREDIT' ? 'hr-badge hr-badge-blue' : 'hr-badge hr-badge-amber'">
                  {{ modeLabel(r.refund_mode) }}
                </span>
              </td>
              <td>{{ r.reason }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(r.total_credit_minor) }}</strong></td>
              <td style="text-align: right; color: #059669;">{{ fmtMoney(r.total_cogs_minor) }}</td>
              <td>{{ r.gl_transaction?.journal_number || '-' }}</td>
              <td>
                <span :class="r.status === 'POSTED' ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-red'">{{ r.status }}</span>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="inspectReturn = r">View</button>
                <button class="hr-btn hr-btn-secondary hr-btn-sm" style="margin-left: 4px;" @click="downloadPdf(r)">PDF</button>
                <button
                  v-if="canCreate && r.status === 'POSTED'"
                  class="hr-btn hr-btn-danger hr-btn-sm"
                  style="margin-left: 4px;"
                  @click="openReverse(r)"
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

    <!-- Create Sales Return Modal -->
    <div v-if="showCreate" class="hr-modal-backdrop" @click.self="showCreate = false">
      <div class="hr-modal" style="max-width: 900px;">
        <div class="hr-modal-head">
          <h2>Issue Customer Credit Note / Sales Return</h2>
          <button class="hr-icon-btn" @click="showCreate = false">✕</button>
        </div>
        <form @submit.prevent="submitCreate">
          <div class="hr-form-grid">
            <div style="grid-column: span 2;">
              <label>Select Completed Sales Invoice *</label>
              <select v-model="form.sale_id" required @change="onSalePick">
                <option value="">-- Choose Sales Invoice with returnable items --</option>
                <option v-for="s in sources" :key="s.id" :value="s.id">
                  {{ s.sale_number }} · {{ s.customer_name }} ({{ s.sale_date }}) · Total {{ fmtMoney(s.grand_total_minor) }} · Paid {{ fmtMoney(s.paid_minor) }}
                </option>
              </select>
            </div>
            <div>
              <label>Return Date *</label>
              <input v-model="form.return_date" type="date" required />
            </div>
            <div>
              <label>Settlement Mode *</label>
              <select v-model="form.refund_mode">
                <option value="AR_CREDIT">Customer AR Credit Note (Reduces Receivable)</option>
                <option value="CASH_REFUND">Direct Cash Refund (Paid Invoices Only)</option>
                <option value="BANK_REFUND">Bank Transfer Refund (Paid Invoices Only)</option>
              </select>
            </div>
            <div>
              <label>Return Reason *</label>
              <input v-model="form.reason" type="text" required placeholder="e.g., Defective unit, wrong size, customer cancellation" />
            </div>
            <div>
              <label>Notes (Optional)</label>
              <input v-model="form.notes" type="text" placeholder="QA inspection remarks or RMA #" />
            </div>
          </div>

          <div v-if="form.lines.length" style="margin-top: 16px;">
            <h3 style="margin: 0 0 8px; font-size: 14px;">Returnable Invoice Items</h3>
            <div class="hr-table-wrap">
              <table class="hr-table">
                <thead>
                  <tr>
                    <th>Product</th>
                    <th style="text-align: right;">Sold</th>
                    <th style="text-align: right;">Max Ret.</th>
                    <th style="width: 115px; text-align: right;">Return Qty</th>
                    <th style="text-align: center;">Restock?</th>
                    <th style="text-align: right;">Unit Price</th>
                    <th style="text-align: right;">Line Credit</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(l, idx) in form.lines" :key="idx">
                    <td>
                      <strong>{{ l.product_name }}</strong>
                      <div style="font-size: 12px; color: var(--hr-muted);">{{ l.sku }}</div>
                    </td>
                    <td style="text-align: right;">{{ l.sold_qty }}</td>
                    <td style="text-align: right;">{{ l.max_returnable_qty }}</td>
                    <td>
                      <input
                        v-model.number="l.returned_qty"
                        type="number"
                        step="0.001"
                        min="0"
                        :max="l.max_returnable_qty"
                        style="text-align: right;"
                      />
                    </td>
                    <td style="text-align: center;">
                      <input v-model="l.restock" type="checkbox" style="width: auto;" />
                    </td>
                    <td style="text-align: right;">{{ fmtMoney(l.unit_price_minor) }}</td>
                    <td style="text-align: right;"><strong>{{ fmtMoney(lineNetCreditMinor(l)) }}</strong></td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div class="hr-kpi-grid" style="margin-top: 14px; grid-template-columns: repeat(3, 1fr);">
              <div class="hr-kpi-card">
                <span class="hr-kpi-label">Inventory Restocked (COGS)</span>
                <strong class="hr-kpi-val" style="color: #059669;">{{ fmtMoney(preview.cogsMinor) }}</strong>
              </div>
              <div class="hr-kpi-card">
                <span class="hr-kpi-label">Pro-Rata Tax Reversed</span>
                <strong class="hr-kpi-val">{{ fmtMoney(preview.taxMinor) }}</strong>
              </div>
              <div class="hr-kpi-card">
                <span class="hr-kpi-label">Total Customer Credit Note</span>
                <strong class="hr-kpi-val" style="color: #dc2626;">{{ fmtMoney(preview.creditMinor) }}</strong>
              </div>
            </div>
          </div>

          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="showCreate = false">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving || preview.activeLines === 0">
              {{ saving ? 'Posting...' : 'Post Credit Note & GL' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Inspector Modal -->
    <div v-if="inspectReturn" class="hr-modal-backdrop" @click.self="inspectReturn = null">
      <div class="hr-modal" style="max-width: 760px;">
        <div class="hr-modal-head">
          <h2>Customer Credit Note · {{ inspectReturn.return_number }}</h2>
          <button class="hr-icon-btn" @click="inspectReturn = null">✕</button>
        </div>
        <div class="hr-form-grid" style="margin-bottom: 14px;">
          <div><strong>Customer:</strong> {{ inspectReturn.customer?.name }}</div>
          <div><strong>Original Invoice:</strong> {{ inspectReturn.sale?.sale_number }}</div>
          <div><strong>Mode:</strong> {{ modeLabel(inspectReturn.refund_mode) }}</div>
          <div><strong>GL Voucher:</strong> {{ inspectReturn.gl_transaction?.journal_number || '-' }}</div>
          <div><strong>Reason:</strong> {{ inspectReturn.reason }}</div>
          <div><strong>Credit Note Total:</strong> {{ fmtMoney(inspectReturn.total_credit_minor) }}</div>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Product</th>
                <th style="text-align: right;">Returned Qty</th>
                <th style="text-align: center;">Restocked</th>
                <th style="text-align: right;">Unit Price</th>
                <th style="text-align: right;">Line Credit</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="i in inspectReturn.items" :key="i.id">
                <td>{{ i.product?.name }} ({{ i.product?.sku }})</td>
                <td style="text-align: right;">{{ i.returned_qty }} {{ i.product?.unit }}</td>
                <td style="text-align: center;">{{ i.restock ? 'Yes' : 'Damaged' }}</td>
                <td style="text-align: right;">{{ fmtMoney(i.unit_price_minor) }}</td>
                <td style="text-align: right;"><strong>{{ fmtMoney(i.line_total_minor) }}</strong></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="hr-modal-foot">
          <button class="hr-btn hr-btn-secondary" @click="downloadPdf(inspectReturn)">Download Credit Note PDF</button>
          <button class="hr-btn hr-btn-primary" @click="inspectReturn = null">Close</button>
        </div>
      </div>
    </div>

    <!-- Reverse Modal -->
    <div v-if="reverseTarget" class="hr-modal-backdrop" @click.self="reverseTarget = null">
      <div class="hr-modal" style="max-width: 480px;">
        <div class="hr-modal-head">
          <h2>Reverse {{ reverseTarget.return_number }}</h2>
          <button class="hr-icon-btn" @click="reverseTarget = null">✕</button>
        </div>
        <form @submit.prevent="confirmReverse">
          <p style="margin-top: 0; color: var(--hr-muted);">
            This undoes any restocked inventory, restores the Sales Invoice balance, and posts an immutable mirror GL reversal.
          </p>
          <label>Reversal Reason *</label>
          <input v-model="reverseReason" type="text" required minlength="3" placeholder="e.g., Credit note issued against wrong invoice" />
          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="reverseTarget = null">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-danger" :disabled="saving">{{ saving ? 'Reversing...' : 'Confirm Reversal' }}</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import api from '../../services/api';
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const canCreate = computed(() => can('sales.create'));
const loading = ref(false);
const saving = ref(false);
const notice = ref('');
const error = ref('');
const returns = ref([]);
const returnsPager = useClientPagination(returns, 15);
const kpis = ref({ posted_count: 0, total_credit_minor: 0, ar_credit_minor: 0, cash_bank_refund_minor: 0 });
const lookups = ref({ customers: [] });
const sources = ref([]);
const filters = reactive({ customer_id: '', refund_mode: '', status: '', search: '' });

const showCreate = ref(false);
const inspectReturn = ref(null);
const reverseTarget = ref(null);
const reverseReason = ref('');

const today = localDateString();
const form = reactive({
  sale_id: '',
  return_date: today,
  refund_mode: 'AR_CREDIT',
  reason: '',
  notes: '',
  selectedSale: null,
  lines: [],
});

function lineNetCreditMinor(l) {
  const qty = Number(l.returned_qty || 0);
  if (qty <= 0) return 0;
  const ratio = l.sold_qty > 0 ? qty / l.sold_qty : 0;
  const disc = Math.round((l.line_discount_minor || 0) * ratio);
  return Math.max(0, Math.round(qty * l.unit_price_minor) - disc);
}

const preview = computed(() => {
  let sub = 0;
  let cogs = 0;
  let activeLines = 0;
  for (const l of form.lines) {
    const qty = Number(l.returned_qty || 0);
    if (qty > 0) {
      activeLines++;
      sub += lineNetCreditMinor(l);
      if (l.restock) cogs += Math.round(qty * (l.unit_cost_minor || 0));
    }
  }
  const s = form.selectedSale;
  const share = s && s.subtotal_minor > 0 ? Math.min(1, sub / s.subtotal_minor) : 0;
  const disc = s ? Math.round((s.discount_minor || 0) * share) : 0;
  const tax = s ? Math.round((s.tax_minor || 0) * share) : 0;
  return { cogsMinor: cogs, taxMinor: tax, creditMinor: sub - disc + tax, activeLines };
});

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function fmtDate(v) {
  return v ? String(v).slice(0, 10) : '-';
}
function modeLabel(m) {
  if (m === 'CASH_REFUND') return 'Cash Refund';
  if (m === 'BANK_REFUND') return 'Bank Refund';
  return 'AR Credit Note';
}

async function loadReturns() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get('/sales-workflow/returns', { params: filters });
    returns.value = res.data?.data?.returns || [];
    kpis.value = res.data?.data?.kpis || kpis.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load sales returns.';
  } finally {
    loading.value = false;
  }
}

async function loadMeta() {
  const [lRes, sRes] = await Promise.all([
    api.get('/sales-workflow/lookups'),
    api.get('/sales-workflow/returns/sources'),
  ]);
  lookups.value = lRes.data?.data || { customers: [] };
  sources.value = sRes.data?.data || [];
}

async function loadAll() {
  await Promise.all([loadReturns(), loadMeta()]);
}

async function openCreate() {
  error.value = '';
  await loadMeta();
  form.sale_id = '';
  form.return_date = today;
  form.refund_mode = 'AR_CREDIT';
  form.reason = '';
  form.notes = '';
  form.selectedSale = null;
  form.lines = [];
  showCreate.value = true;
}

function onSalePick() {
  const sale = sources.value.find((s) => String(s.id) === String(form.sale_id)) || null;
  form.selectedSale = sale;
  form.lines = sale ? sale.items.map((i) => ({ ...i, returned_qty: 0, restock: true })) : [];
}

async function submitCreate() {
  const items = form.lines
    .filter((l) => Number(l.returned_qty) > 0)
    .map((l) => ({
      sale_item_id: l.sale_item_id,
      returned_qty: Number(l.returned_qty),
      restock: Boolean(l.restock),
    }));
  if (!items.length) {
    error.value = 'Enter a return quantity greater than zero for at least one line.';
    return;
  }

  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post('/sales-workflow/returns', {
      sale_id: Number(form.sale_id),
      return_date: form.return_date,
      refund_mode: form.refund_mode,
      reason: form.reason,
      notes: form.notes || null,
      items,
    });
    notice.value = res.data?.message || 'Sales return posted.';
    showCreate.value = false;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to post sales return.');
  } finally {
    saving.value = false;
  }
}

function openReverse(r) {
  reverseTarget.value = r;
  reverseReason.value = '';
}

async function confirmReverse() {
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/returns/${reverseTarget.value.id}/reverse`, { reason: reverseReason.value });
    notice.value = res.data?.message || 'Sales return reversed.';
    reverseTarget.value = null;
    await loadAll();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to reverse sales return.';
  } finally {
    saving.value = false;
  }
}

async function downloadPdf(r) {
  try {
    const res = await api.get(`/sales-workflow/returns/${r.id}/pdf`, { responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Customer Credit Note PDF.';
  }
}

onMounted(loadAll);
</script>
