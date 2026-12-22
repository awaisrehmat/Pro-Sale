<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Customer Sales Quotations</h1>
        <p>Prepare commercial price proposals, track customer acceptance, print official Quotation PDFs, and convert directly to Sales Orders or Invoices.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="loadAll">Refresh</button>
        <button v-if="canCreate" class="hr-btn hr-btn-primary" @click="openCreate">+ New Quotation</button>
      </div>
    </div>

    <div v-if="notice" class="hr-alert hr-alert-ok">{{ notice }}</div>
    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 4 KPI Cards -->
    <div class="hr-kpi-grid">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Total Quotations</span>
        <strong class="hr-kpi-val">{{ kpis.total_count }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Active Pipeline</span>
        <strong class="hr-kpi-val">{{ kpis.active_count }}</strong>
        <span class="hr-kpi-sub">Draft · Sent · Accepted</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Converted Deals</span>
        <strong class="hr-kpi-val" style="color: #059669;">{{ kpis.converted_count }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Active Quote Value</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.pipeline_value_minor) }}</strong>
      </div>
    </div>

    <!-- Filters -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));">
        <div>
          <label>Customer</label>
          <select v-model="filters.customer_id" @change="loadQuotations">
            <option value="">All Customers</option>
            <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
        <div>
          <label>Status</label>
          <select v-model="filters.status" @change="loadQuotations">
            <option value="">All Statuses</option>
            <option value="DRAFT">Draft</option>
            <option value="SENT">Sent</option>
            <option value="ACCEPTED">Accepted</option>
            <option value="CONVERTED">Converted</option>
            <option value="REJECTED">Rejected</option>
            <option value="EXPIRED">Expired</option>
          </select>
        </div>
        <div>
          <label>Search</label>
          <input v-model="filters.search" type="text" placeholder="Quote #, customer, ref..." @keyup.enter="loadQuotations" />
        </div>
      </div>
    </div>

    <!-- Quotations Register -->
    <div class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Quote #</th>
              <th>Date / Valid Until</th>
              <th>Customer</th>
              <th>Sales Rep</th>
              <th style="text-align: right;">Grand Total</th>
              <th>Status</th>
              <th>Conversion</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="8" style="text-align: center; padding: 28px;">Loading quotations...</td>
            </tr>
            <tr v-else-if="!quotations.length">
              <td colspan="8" style="text-align: center; padding: 28px; color: var(--hr-muted);">No sales quotations created yet.</td>
            </tr>
            <tr v-for="q in quotesPager.pagedItems.value" :key="q.id">
              <td><strong>{{ q.quotation_number }}</strong></td>
              <td>
                <div>{{ fmtDate(q.quotation_date) }}</div>
                <div v-if="q.valid_until" style="font-size: 12px; color: var(--hr-muted);">Valid: {{ fmtDate(q.valid_until) }}</div>
              </td>
              <td>{{ q.customer?.name || '-' }}</td>
              <td>{{ q.salesperson?.name || '-' }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(q.grand_total_minor) }}</strong></td>
              <td><span :class="badgeFor(q.status)">{{ q.status }}</span></td>
              <td style="font-size: 12px; color: var(--hr-muted);">
                <span v-if="q.converted_sales_order">{{ q.converted_sales_order.order_number }}</span>
                <span v-else-if="q.converted_sale">{{ q.converted_sale.sale_number }}</span>
                <span v-else>-</span>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="downloadPdf(q)">PDF</button>
                <button
                  v-if="canCreate && q.status === 'DRAFT'"
                  class="hr-btn hr-btn-secondary hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="transition(q, 'send')"
                >
                  Send
                </button>
                <button
                  v-if="canCreate && q.status === 'SENT'"
                  class="hr-btn hr-btn-secondary hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="transition(q, 'accept')"
                >
                  Accept
                </button>
                <button
                  v-if="canCreate && ['DRAFT', 'SENT', 'ACCEPTED'].includes(q.status)"
                  class="hr-btn hr-btn-primary hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="convertOrder(q)"
                >
                  → Order
                </button>
                <button
                  v-if="canCreate && ['SENT', 'ACCEPTED'].includes(q.status)"
                  class="hr-btn hr-btn-secondary hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="convertInvoice(q)"
                >
                  → Invoice
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="quotesPager.page.value" :last-page="quotesPager.lastPage.value" :total="quotesPager.total.value" :per-page="quotesPager.perPage.value" :loading="loading" @page-change="quotesPager.setPage" @per-page-change="quotesPager.setPerPage" />
    </div>

    <!-- Create Quotation Modal -->
    <div v-if="showCreate" class="hr-modal-backdrop" @click.self="showCreate = false">
      <div class="hr-modal" style="max-width: 900px;">
        <div class="hr-modal-head">
          <h2>New Customer Sales Quotation</h2>
          <button class="hr-icon-btn" @click="showCreate = false">✕</button>
        </div>
        <form @submit.prevent="submitCreate">
          <div class="hr-form-grid">
            <div>
              <label>Customer *</label>
              <select v-model="form.customer_id" required>
                <option value="">-- Select Customer --</option>
                <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div>
              <label>Sales Representative</label>
              <select v-model="form.salesperson_employee_id">
                <option value="">-- Unassigned --</option>
                <option v-for="e in lookups.salespeople" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
              </select>
            </div>
            <div>
              <label>Quotation Date *</label>
              <input v-model="form.quotation_date" type="date" required />
            </div>
            <div>
              <label>Valid Until</label>
              <input v-model="form.valid_until" type="date" />
            </div>
            <div>
              <label>Payment Terms</label>
              <input v-model="form.payment_terms" type="text" placeholder="e.g., 50% Advance / Net 15" />
            </div>
            <div>
              <label>Customer Inquiry Ref #</label>
              <input v-model="form.reference_no" type="text" placeholder="Optional RFQ reference" />
            </div>
          </div>

          <div style="margin-top: 16px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
              <h3 style="margin: 0; font-size: 14px;">Quoted Products</h3>
              <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" @click="addLine">+ Add Product</button>
            </div>
            <div class="hr-table-wrap">
              <table class="hr-table">
                <thead>
                  <tr>
                    <th>Product</th>
                    <th style="width: 100px; text-align: right;">Qty</th>
                    <th style="width: 130px; text-align: right;">Unit Price</th>
                    <th style="width: 110px; text-align: right;">Line Disc.</th>
                    <th style="text-align: right;">Line Total</th>
                    <th style="width: 48px;"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(l, idx) in form.items" :key="idx">
                    <td>
                      <select v-model="l.product_id" required @change="onProductPick(l)">
                        <option value="">-- Choose Product --</option>
                        <option v-for="p in lookups.products" :key="p.id" :value="p.id">
                          {{ p.name }} ({{ p.sku }}) · Stock {{ p.current_stock }}
                        </option>
                      </select>
                    </td>
                    <td><input v-model.number="l.quantity" type="number" step="0.001" min="0.001" required style="text-align: right;" /></td>
                    <td><input v-model.number="l.unit_price" type="number" step="0.01" min="0" required style="text-align: right;" /></td>
                    <td><input v-model.number="l.discount" type="number" step="0.01" min="0" style="text-align: right;" /></td>
                    <td style="text-align: right;"><strong>{{ fmtDecimal(Math.max(0, (l.quantity || 0) * (l.unit_price || 0) - (l.discount || 0))) }}</strong></td>
                    <td style="text-align: center;">
                      <button v-if="form.items.length > 1" type="button" class="hr-icon-btn" @click="form.items.splice(idx, 1)">✕</button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div class="hr-form-grid" style="margin-top: 14px;">
            <div>
              <label>Header Discount (PKR)</label>
              <input v-model.number="form.discount" type="number" step="0.01" min="0" />
            </div>
            <div>
              <label>Sales Tax / GST (PKR)</label>
              <input v-model.number="form.tax" type="number" step="0.01" min="0" />
            </div>
            <div style="display: flex; align-items: center; gap: 8px; padding-top: 22px;">
              <input id="sendNowChk" v-model="form.send_now" type="checkbox" style="width: auto;" />
              <label for="sendNowChk" style="margin: 0;">Mark as SENT immediately</label>
            </div>
            <div style="text-align: right; padding-top: 18px; font-size: 16px;">
              Grand Total: <strong>{{ fmtDecimal(formGrandTotal) }}</strong>
            </div>
          </div>

          <div style="margin-top: 10px;">
            <label>Notes &amp; Commercial Terms</label>
            <input v-model="form.notes" type="text" placeholder="Delivery schedule, warranty terms, validity conditions..." />
          </div>

          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="showCreate = false">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving">{{ saving ? 'Saving...' : 'Create Quotation' }}</button>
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
const quotations = ref([]);
const quotesPager = useClientPagination(quotations, 15);
const kpis = ref({ total_count: 0, active_count: 0, converted_count: 0, pipeline_value_minor: 0 });
const lookups = ref({ customers: [], salespeople: [], products: [] });
const filters = reactive({ customer_id: '', status: '', search: '' });

const showCreate = ref(false);
const today = localDateString();
const form = reactive({
  customer_id: '',
  salesperson_employee_id: '',
  quotation_date: today,
  valid_until: '',
  payment_terms: 'Net 15',
  reference_no: '',
  discount: 0,
  tax: 0,
  notes: '',
  send_now: true,
  items: [{ product_id: '', quantity: 1, unit_price: 0, discount: 0 }],
});

const formGrandTotal = computed(() => {
  const sub = form.items.reduce((s, l) => s + Math.max(0, Number(l.quantity || 0) * Number(l.unit_price || 0) - Number(l.discount || 0)), 0);
  return Math.max(0, sub - Number(form.discount || 0) + Number(form.tax || 0));
});

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function fmtDecimal(val) {
  return 'PKR ' + Number(val || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
function fmtDate(v) {
  return v ? String(v).slice(0, 10) : '-';
}
function badgeFor(s) {
  if (['ACCEPTED', 'CONVERTED'].includes(s)) return 'hr-badge hr-badge-green';
  if (['REJECTED', 'EXPIRED'].includes(s)) return 'hr-badge hr-badge-red';
  if (s === 'SENT') return 'hr-badge hr-badge-blue';
  return 'hr-badge hr-badge-amber';
}

async function loadQuotations() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get('/sales-workflow/quotations', { params: filters });
    quotations.value = res.data?.data?.quotations || [];
    kpis.value = res.data?.data?.kpis || kpis.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load sales quotations.';
  } finally {
    loading.value = false;
  }
}

async function loadLookups() {
  const res = await api.get('/sales-workflow/lookups');
  lookups.value = res.data?.data || { customers: [], salespeople: [], products: [] };
}

async function loadAll() {
  await Promise.all([loadQuotations(), loadLookups()]);
}

function openCreate() {
  error.value = '';
  form.customer_id = '';
  form.salesperson_employee_id = '';
  form.quotation_date = today;
  form.valid_until = '';
  form.payment_terms = 'Net 15';
  form.reference_no = '';
  form.discount = 0;
  form.tax = 0;
  form.notes = '';
  form.send_now = true;
  form.items = [{ product_id: '', quantity: 1, unit_price: 0, discount: 0 }];
  showCreate.value = true;
}

function addLine() {
  form.items.push({ product_id: '', quantity: 1, unit_price: 0, discount: 0 });
}

function onProductPick(line) {
  const p = (lookups.value.products || []).find((x) => String(x.id) === String(line.product_id));
  if (p) line.unit_price = Number(p.sale_price || 0);
}

async function submitCreate() {
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const payload = {
      ...form,
      customer_id: Number(form.customer_id),
      salesperson_employee_id: form.salesperson_employee_id ? Number(form.salesperson_employee_id) : null,
      valid_until: form.valid_until || null,
      items: form.items.map((i) => ({
        product_id: Number(i.product_id),
        quantity: Number(i.quantity),
        unit_price: Number(i.unit_price),
        discount: Number(i.discount || 0),
      })),
    };
    const res = await api.post('/sales-workflow/quotations', payload);
    notice.value = res.data?.message || 'Quotation created.';
    showCreate.value = false;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to create quotation.');
  } finally {
    saving.value = false;
  }
}

async function transition(q, action) {
  if (saving.value) return;
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/quotations/${q.id}/transition`, { action });
    notice.value = res.data?.message || 'Updated.';
    await loadQuotations();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to update quotation status.';
  } finally {
    saving.value = false;
  }
}

async function convertOrder(q) {
  if (saving.value || !window.confirm(`Convert quotation ${q.quotation_number} into a confirmed Sales Order?`)) return;
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/quotations/${q.id}/convert-order`, { order_date: today, auto_confirm: true });
    notice.value = res.data?.message || 'Converted to Sales Order.';
    await loadQuotations();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to convert quotation to order.';
  } finally {
    saving.value = false;
  }
}

async function convertInvoice(q) {
  if (saving.value || !window.confirm(`Directly convert quotation ${q.quotation_number} into a posted Sales Invoice? This will immediately deduct inventory and post AR/Revenue/COGS to the General Ledger.`)) return;
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/quotations/${q.id}/convert-invoice`, { sale_date: today });
    notice.value = res.data?.message || 'Converted directly to Sales Invoice.';
    await loadQuotations();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to invoice quotation.');
  } finally {
    saving.value = false;
  }
}

async function downloadPdf(q) {
  try {
    const res = await api.get(`/sales-workflow/quotations/${q.id}/pdf`, { responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Quotation PDF.';
  }
}

onMounted(loadAll);
</script>
