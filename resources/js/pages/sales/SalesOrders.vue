<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Sales Orders &amp; Delivery Challans</h1>
        <p>Manage confirmed customer orders, print non-priced Delivery Challans for dispatch, and convert partial or full quantities into GL-posted Sales Invoices.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="loadAll">Refresh</button>
        <button v-if="canCreate" class="hr-btn hr-btn-primary" @click="openCreate">+ New Sales Order</button>
      </div>
    </div>

    <div v-if="notice" class="hr-alert hr-alert-ok">{{ notice }}</div>
    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 4 KPI Cards -->
    <div class="hr-kpi-grid">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Total Orders</span>
        <strong class="hr-kpi-val">{{ kpis.total_orders }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Open / Pending Dispatch</span>
        <strong class="hr-kpi-val">{{ kpis.open_orders }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Fully Invoiced</span>
        <strong class="hr-kpi-val" style="color: #059669;">{{ kpis.invoiced_orders }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Open Order Backlog</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.open_order_value_minor) }}</strong>
      </div>
    </div>

    <!-- Filters -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));">
        <div>
          <label>Customer</label>
          <select v-model="filters.customer_id" @change="loadOrders">
            <option value="">All Customers</option>
            <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
        <div>
          <label>Status</label>
          <select v-model="filters.status" @change="loadOrders">
            <option value="">All Statuses</option>
            <option value="DRAFT">Draft</option>
            <option value="CONFIRMED">Confirmed</option>
            <option value="PARTIALLY_INVOICED">Partially Invoiced</option>
            <option value="INVOICED">Invoiced</option>
            <option value="CANCELLED">Cancelled</option>
          </select>
        </div>
        <div>
          <label>Search</label>
          <input v-model="filters.search" type="text" placeholder="Order #, customer..." @keyup.enter="loadOrders" />
        </div>
      </div>
    </div>

    <!-- Orders Table -->
    <div class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Order #</th>
              <th>Date / Delivery</th>
              <th>Customer</th>
              <th>Origin Quote</th>
              <th style="text-align: right;">Order Value</th>
              <th>Status</th>
              <th>Posted Invoices</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="8" style="text-align: center; padding: 28px;">Loading sales orders...</td>
            </tr>
            <tr v-else-if="!orders.length">
              <td colspan="8" style="text-align: center; padding: 28px; color: var(--hr-muted);">No sales orders yet.</td>
            </tr>
            <tr v-for="o in ordersPager.pagedItems.value" :key="o.id">
              <td><strong>{{ o.order_number }}</strong></td>
              <td>
                <div>{{ fmtDate(o.order_date) }}</div>
                <div v-if="o.expected_delivery_date" style="font-size: 12px; color: var(--hr-muted);">
                  ETA: {{ fmtDate(o.expected_delivery_date) }}
                </div>
              </td>
              <td>{{ o.customer?.name || '-' }}</td>
              <td>{{ o.quotation?.quotation_number || 'Direct' }}</td>
              <td style="text-align: right;"><strong>{{ fmtMoney(o.grand_total_minor) }}</strong></td>
              <td><span :class="badgeFor(o.status)">{{ o.status.replace('_', ' ') }}</span></td>
              <td style="font-size: 12px; color: var(--hr-muted);">
                <span v-if="o.sales && o.sales.length">{{ o.sales.map((s) => s.sale_number).join(', ') }}</span>
                <span v-else>-</span>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="downloadOrderPdf(o)">Order PDF</button>
                <button class="hr-btn hr-btn-secondary hr-btn-sm" style="margin-left: 4px;" @click="downloadChallanPdf(o)">Challan</button>
                <button
                  v-if="canCreate && o.status === 'DRAFT'"
                  class="hr-btn hr-btn-primary hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="confirmOrder(o)"
                >
                  Confirm
                </button>
                <button
                  v-if="canCreate && (o.status === 'CONFIRMED' || o.status === 'PARTIALLY_INVOICED')"
                  class="hr-btn hr-btn-primary hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="openInvoiceModal(o)"
                >
                  Invoice
                </button>
                <button
                  v-if="canCreate && (o.status === 'DRAFT' || o.status === 'CONFIRMED')"
                  class="hr-btn hr-btn-danger hr-btn-sm"
                  style="margin-left: 4px;"
                  :disabled="saving"
                  @click="cancelOrder(o)"
                >
                  Cancel
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="ordersPager.page.value" :last-page="ordersPager.lastPage.value" :total="ordersPager.total.value" :per-page="ordersPager.perPage.value" :loading="loading" @page-change="ordersPager.setPage" @per-page-change="ordersPager.setPerPage" />
    </div>

    <!-- Create Sales Order Modal -->
    <div v-if="showCreate" class="hr-modal-backdrop" @click.self="showCreate = false">
      <div class="hr-modal" style="max-width: 900px;">
        <div class="hr-modal-head">
          <h2>New Sales Order</h2>
          <button class="hr-icon-btn" @click="showCreate = false">✕</button>
        </div>
        <form @submit.prevent="submitCreate">
          <div class="hr-form-grid">
            <div>
              <label>Customer *</label>
              <select v-model="form.customer_id" required @change="onCustomerPick">
                <option value="">-- Select Customer --</option>
                <option v-for="c in lookups.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div>
              <label>Sales Rep</label>
              <select v-model="form.salesperson_employee_id">
                <option value="">-- Unassigned --</option>
                <option v-for="e in lookups.salespeople" :key="e.id" :value="e.id">{{ e.name }} ({{ e.employee_code }})</option>
              </select>
            </div>
            <div>
              <label>Order Date *</label>
              <input v-model="form.order_date" type="date" required />
            </div>
            <div>
              <label>Expected Delivery Date</label>
              <input v-model="form.expected_delivery_date" type="date" />
            </div>
            <div>
              <label>Delivery Address</label>
              <input v-model="form.delivery_address" type="text" placeholder="Customer delivery / site address" />
            </div>
            <div>
              <label>Payment Terms</label>
              <input v-model="form.payment_terms" type="text" placeholder="Net 15 / Cash on Delivery" />
            </div>
          </div>

          <div style="margin-top: 16px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
              <h3 style="margin: 0; font-size: 14px;">Order Line Items</h3>
              <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" @click="addLine">+ Add Product</button>
            </div>
            <div class="hr-table-wrap">
              <table class="hr-table">
                <thead>
                  <tr>
                    <th>Product</th>
                    <th style="width: 100px; text-align: right;">Qty</th>
                    <th style="width: 130px; text-align: right;">Unit Price</th>
                    <th style="width: 110px; text-align: right;">Discount</th>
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
              <input id="autoConfirmChk" v-model="form.auto_confirm" type="checkbox" style="width: auto;" />
              <label for="autoConfirmChk" style="margin: 0;">Confirm order immediately</label>
            </div>
            <div style="text-align: right; padding-top: 18px; font-size: 16px;">
              Order Total: <strong>{{ fmtDecimal(formGrandTotal) }}</strong>
            </div>
          </div>

          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="showCreate = false">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving">{{ saving ? 'Saving...' : 'Create Sales Order' }}</button>
          </div>
        </form>
      </div>
    </div>

    <!-- Invoice Order Modal (Partial or Full) -->
    <div v-if="invoiceTarget" class="hr-modal-backdrop" @click.self="invoiceTarget = null">
      <div class="hr-modal" style="max-width: 780px;">
        <div class="hr-modal-head">
          <h2>Generate Sales Invoice · {{ invoiceTarget.order_number }}</h2>
          <button class="hr-icon-btn" @click="invoiceTarget = null">✕</button>
        </div>
        <form @submit.prevent="submitInvoice">
          <div class="hr-form-grid">
            <div>
              <label>Invoice Date *</label>
              <input v-model="invForm.sale_date" type="date" required />
            </div>
            <div>
              <label>Upfront Receipt Amount (PKR)</label>
              <input v-model.number="invForm.paid_amount" type="number" step="0.01" min="0" />
            </div>
            <div>
              <label>Payment Method</label>
              <select v-model="invForm.payment_method">
                <option value="bank_transfer">Bank Transfer</option>
                <option value="cash">Cash</option>
                <option value="card">Card</option>
              </select>
            </div>
          </div>

          <div class="hr-table-wrap" style="margin-top: 14px;">
            <table class="hr-table">
              <thead>
                <tr>
                  <th>Product</th>
                  <th style="text-align: right;">Ordered</th>
                  <th style="text-align: right;">Invoiced</th>
                  <th style="text-align: right;">In Stock</th>
                  <th style="text-align: right; width: 130px;">Invoice Now</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(l, idx) in invForm.items" :key="idx">
                  <td>{{ l.product_name }} ({{ l.sku }})</td>
                  <td style="text-align: right;">{{ l.ordered_qty }}</td>
                  <td style="text-align: right;">{{ l.invoiced_qty }}</td>
                  <td style="text-align: right;">{{ l.current_stock }}</td>
                  <td>
                    <input
                      v-model.number="l.invoice_qty"
                      type="number"
                      step="0.001"
                      min="0"
                      :max="l.remaining"
                      style="text-align: right;"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="invoiceTarget = null">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving">
              {{ saving ? 'Posting...' : 'Post Sales Invoice & GL' }}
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
import { can } from '../../services/auth';
import { localDateString } from '../../services/format';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const canCreate = computed(() => can('sales.create'));
const loading = ref(false);
const saving = ref(false);
const notice = ref('');
const error = ref('');
const orders = ref([]);
const ordersPager = useClientPagination(orders, 15);
const kpis = ref({ total_orders: 0, open_orders: 0, invoiced_orders: 0, open_order_value_minor: 0 });
const lookups = ref({ customers: [], salespeople: [], products: [] });
const filters = reactive({ customer_id: '', status: '', search: '' });

const showCreate = ref(false);
const invoiceTarget = ref(null);
const today = localDateString();

const form = reactive({
  customer_id: '',
  salesperson_employee_id: '',
  order_date: today,
  expected_delivery_date: '',
  delivery_address: '',
  payment_terms: 'Net 15',
  discount: 0,
  tax: 0,
  auto_confirm: true,
  items: [{ product_id: '', quantity: 1, unit_price: 0, discount: 0 }],
});

const invForm = reactive({
  sale_date: today,
  paid_amount: 0,
  payment_method: 'bank_transfer',
  items: [],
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
  if (s === 'INVOICED') return 'hr-badge hr-badge-green';
  if (s === 'CANCELLED') return 'hr-badge hr-badge-red';
  if (s === 'CONFIRMED') return 'hr-badge hr-badge-blue';
  return 'hr-badge hr-badge-amber';
}

async function loadOrders() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get('/sales-workflow/orders', { params: filters });
    orders.value = res.data?.data?.orders || [];
    kpis.value = res.data?.data?.kpis || kpis.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load sales orders.';
  } finally {
    loading.value = false;
  }
}

async function loadLookups() {
  const res = await api.get('/sales-workflow/lookups');
  lookups.value = res.data?.data || { customers: [], salespeople: [], products: [] };
}

async function loadAll() {
  await Promise.all([loadOrders(), loadLookups()]);
}

function openCreate() {
  error.value = '';
  form.customer_id = '';
  form.salesperson_employee_id = '';
  form.order_date = today;
  form.expected_delivery_date = '';
  form.delivery_address = '';
  form.payment_terms = 'Net 15';
  form.discount = 0;
  form.tax = 0;
  form.auto_confirm = true;
  form.items = [{ product_id: '', quantity: 1, unit_price: 0, discount: 0 }];
  showCreate.value = true;
}

function addLine() {
  form.items.push({ product_id: '', quantity: 1, unit_price: 0, discount: 0 });
}

function onCustomerPick() {
  const c = (lookups.value.customers || []).find((x) => String(x.id) === String(form.customer_id));
  if (c && c.address) form.delivery_address = c.address;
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
      expected_delivery_date: form.expected_delivery_date || null,
      items: form.items.map((i) => ({
        product_id: Number(i.product_id),
        quantity: Number(i.quantity),
        unit_price: Number(i.unit_price),
        discount: Number(i.discount || 0),
      })),
    };
    const res = await api.post('/sales-workflow/orders', payload);
    notice.value = res.data?.message || 'Sales order created.';
    showCreate.value = false;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to create sales order.');
  } finally {
    saving.value = false;
  }
}

async function confirmOrder(o) {
  if (saving.value) return;
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/orders/${o.id}/confirm`);
    notice.value = res.data?.message || 'Order confirmed.';
    await loadOrders();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to confirm order.';
  } finally {
    saving.value = false;
  }
}

async function cancelOrder(o) {
  if (saving.value || !window.confirm(`Cancel Sales Order ${o.order_number}? This action cannot be undone.`)) return;
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/orders/${o.id}/cancel`);
    notice.value = res.data?.message || 'Order cancelled.';
    await loadOrders();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to cancel order.';
  } finally {
    saving.value = false;
  }
}

function openInvoiceModal(o) {
  invoiceTarget.value = o;
  invForm.sale_date = today;
  invForm.paid_amount = 0;
  invForm.payment_method = 'bank_transfer';
  invForm.items = (o.items || [])
    .map((i) => {
      const rem = Math.max(0, Number(i.ordered_qty) - Number(i.invoiced_qty || 0));
      return {
        sales_order_item_id: i.id,
        product_name: i.product?.name || `Product #${i.product_id}`,
        sku: i.product?.sku || '-',
        ordered_qty: Number(i.ordered_qty),
        invoiced_qty: Number(i.invoiced_qty || 0),
        current_stock: Number(i.product?.current_stock || 0),
        remaining: rem,
        invoice_qty: rem,
      };
    })
    .filter((x) => x.remaining > 0);
}

async function submitInvoice() {
  const items = invForm.items
    .filter((l) => Number(l.invoice_qty) > 0)
    .map((l) => ({ sales_order_item_id: l.sales_order_item_id, invoice_qty: Number(l.invoice_qty) }));
  if (!items.length) {
    error.value = 'Enter an invoice quantity greater than zero for at least one line.';
    return;
  }

  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/sales-workflow/orders/${invoiceTarget.value.id}/invoice`, {
      sale_date: invForm.sale_date,
      paid_amount: Number(invForm.paid_amount || 0),
      payment_method: invForm.payment_method,
      items,
    });
    notice.value = res.data?.message || 'Sales invoice posted.';
    invoiceTarget.value = null;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to post sales invoice.');
  } finally {
    saving.value = false;
  }
}

async function downloadOrderPdf(o) {
  try {
    const res = await api.get(`/sales-workflow/orders/${o.id}/pdf`, { responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Sales Order PDF.';
  }
}

async function downloadChallanPdf(o) {
  try {
    const res = await api.get(`/sales-workflow/orders/${o.id}/delivery-challan/pdf`, { responseType: 'blob' });
    window.open(URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' })), '_blank');
  } catch {
    error.value = 'Failed to generate Delivery Challan PDF.';
  }
}

onMounted(loadAll);
</script>
