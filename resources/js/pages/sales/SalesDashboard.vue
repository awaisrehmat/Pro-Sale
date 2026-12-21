<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Sales &amp; Receivables Executive Dashboard</h1>
        <p>Live Order-to-Cash revenue, gross profit margin, open AR exposure, quotations pipeline, and customer performance.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="load">Refresh</button>
        <router-link class="hr-btn hr-btn-secondary" to="/sales/quotations">Quotations</router-link>
        <router-link class="hr-btn hr-btn-primary" to="/sales/orders">+ Sales Orders</router-link>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 6 Clickable Executive KPIs -->
    <div class="hr-kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));">
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/sales')">
        <span class="hr-kpi-label">Total Sales Revenue</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.total_revenue_minor) }}</strong>
        <span class="hr-kpi-sub">Completed sales invoices</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Gross Profit &amp; Margin</span>
        <strong class="hr-kpi-val" style="color: #059669;">{{ fmtMoney(kpis.gross_profit_minor) }}</strong>
        <span class="hr-kpi-sub">{{ kpis.gross_margin_pct }}% weighted-avg margin</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/receipt-vouchers')">
        <span class="hr-kpi-label">Open AR Receivables</span>
        <strong class="hr-kpi-val" style="color: #d97706;">{{ fmtMoney(kpis.open_ar_minor) }}</strong>
        <span class="hr-kpi-sub">{{ kpis.open_ar_count }} unpaid / partial invoices</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/sales/quotations')">
        <span class="hr-kpi-label">Active Quotations</span>
        <strong class="hr-kpi-val">{{ kpis.active_quotes_count }}</strong>
        <span class="hr-kpi-sub">{{ fmtMoney(kpis.active_quotes_minor) }} pipeline</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/sales/orders')">
        <span class="hr-kpi-label">Open Sales Orders</span>
        <strong class="hr-kpi-val">{{ kpis.open_orders_count }}</strong>
        <span class="hr-kpi-sub">{{ fmtMoney(kpis.open_orders_minor) }} pending dispatch</span>
      </div>
      <div class="hr-kpi-card" style="cursor: pointer;" @click="$router.push('/receipt-vouchers')">
        <span class="hr-kpi-label">Customer Collections</span>
        <strong class="hr-kpi-val" style="color: #2563eb;">{{ fmtMoney(kpis.collections_minor) }}</strong>
        <span class="hr-kpi-sub">Verified customer receipts</span>
      </div>
    </div>

    <!-- 5-Stage Order-to-Cash Pipeline -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <h2 style="margin: 0 0 12px; font-size: 16px;">Order-to-Cash Pipeline</h2>
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px;">
        <div
          v-for="p in data.pipeline"
          :key="p.stage"
          style="padding: 12px 14px; border-radius: 10px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt);"
        >
          <div style="font-size: 12px; color: var(--hr-muted); font-weight: 600;">{{ p.stage }}</div>
          <div style="font-size: 22px; font-weight: 800; margin-top: 4px;">{{ p.count }}</div>
          <div style="font-size: 12px; color: var(--hr-primary);">{{ p.open }} open / active</div>
        </div>
      </div>
    </div>

    <!-- Top Customers & Top Products -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 16px; margin-bottom: 16px;">
      <div class="hr-card">
        <h2 style="margin: 0 0 10px; font-size: 16px;">Top Customers by Revenue</h2>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Customer</th>
                <th style="text-align: right;">Invoices</th>
                <th style="text-align: right;">Revenue</th>
                <th style="text-align: right;">Open AR</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!data.top_customers.length">
                <td colspan="4" style="text-align: center; padding: 18px; color: var(--hr-muted);">No sales revenue recorded yet.</td>
              </tr>
              <tr v-for="c in data.top_customers" :key="c.customer_id">
                <td><strong>{{ c.customer_name }}</strong></td>
                <td style="text-align: right;">{{ c.invoice_count }}</td>
                <td style="text-align: right;"><strong>{{ fmtMoney(c.revenue_minor) }}</strong></td>
                <td style="text-align: right; color: #d97706;">{{ fmtMoney(c.open_ar_minor) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="hr-card">
        <h2 style="margin: 0 0 10px; font-size: 16px;">Top Selling Products by Margin</h2>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Product</th>
                <th style="text-align: right;">Qty Sold</th>
                <th style="text-align: right;">Revenue</th>
                <th style="text-align: right;">Gross Profit</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!data.top_products.length">
                <td colspan="4" style="text-align: center; padding: 18px; color: var(--hr-muted);">No product sales recorded yet.</td>
              </tr>
              <tr v-for="p in data.top_products" :key="p.product_id">
                <td>
                  <strong>{{ p.name }}</strong>
                  <div style="font-size: 12px; color: var(--hr-muted);">{{ p.sku }}</div>
                </td>
                <td style="text-align: right;">{{ p.qty_sold }} {{ p.unit }}</td>
                <td style="text-align: right;">{{ fmtMoney(p.revenue_minor) }}</td>
                <td style="text-align: right; color: #059669;"><strong>{{ fmtMoney(p.profit_minor) }}</strong></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Recent Orders & Recent Invoices -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 16px;">
      <div class="hr-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <h2 style="margin: 0; font-size: 16px;">Recent Sales Orders</h2>
          <router-link to="/sales/orders" style="font-size: 13px;">View all →</router-link>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Order #</th>
                <th>Customer</th>
                <th style="text-align: right;">Total</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!data.recent_orders.length">
                <td colspan="4" style="text-align: center; padding: 18px; color: var(--hr-muted);">No sales orders yet.</td>
              </tr>
              <tr v-for="o in data.recent_orders" :key="o.id">
                <td><strong>{{ o.order_number }}</strong></td>
                <td>{{ o.customer?.name || '-' }}</td>
                <td style="text-align: right;">{{ fmtMoney(o.grand_total_minor) }}</td>
                <td><span class="hr-badge hr-badge-blue">{{ o.status }}</span></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="hr-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <h2 style="margin: 0; font-size: 16px;">Recent Sales Invoices</h2>
          <router-link to="/sales" style="font-size: 13px;">View all →</router-link>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Invoice #</th>
                <th>Customer</th>
                <th style="text-align: right;">Total</th>
                <th>Payment</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!data.recent_invoices.length">
                <td colspan="4" style="text-align: center; padding: 18px; color: var(--hr-muted);">No sales invoices yet.</td>
              </tr>
              <tr v-for="s in data.recent_invoices" :key="s.id">
                <td><strong>{{ s.sale_number }}</strong></td>
                <td>{{ s.customer?.name || '-' }}</td>
                <td style="text-align: right;">{{ fmtDecimal(s.grand_total) }}</td>
                <td>
                  <span :class="s.payment_status === 'paid' ? 'hr-badge hr-badge-green' : 'hr-badge hr-badge-amber'">
                    {{ s.payment_status }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../../services/api';

const error = ref('');
const data = ref({
  kpis: {
    total_revenue_minor: 0,
    gross_profit_minor: 0,
    gross_margin_pct: 0,
    open_ar_minor: 0,
    open_ar_count: 0,
    active_quotes_count: 0,
    active_quotes_minor: 0,
    open_orders_count: 0,
    open_orders_minor: 0,
    collections_minor: 0,
  },
  pipeline: [],
  top_customers: [],
  top_products: [],
  recent_orders: [],
  recent_invoices: [],
});

const kpis = computed(() => data.value.kpis);

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fmtDecimal(val) {
  return 'PKR ' + Number(val || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

async function load() {
  error.value = '';
  try {
    const res = await api.get('/sales-workflow/dashboard');
    data.value = res.data?.data || data.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load sales dashboard.';
  }
}

onMounted(load);
</script>
