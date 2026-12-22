<script setup>
import { onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';

const loading = ref(true);
const error = ref('');
const data = ref({
    kpis: {
        open_requisitions: 0,
        pending_approval_requisitions: 0,
        active_quotations: 0,
        open_pos_count: 0,
        open_pos_value_minor: 0,
        uninvoiced_grns_count: 0,
        open_grni_minor: 0,
        unpaid_ap_count: 0,
        unpaid_ap_minor: 0,
        low_stock_count: 0,
    },
    pipeline: [],
    top_suppliers: [],
    low_stock_watchlist: [],
    recent_requisitions: [],
    recent_pos: [],
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const statusTone = (st) => {
    if (['APPROVED', 'CONVERTED', 'RECEIVED', 'POSTED', 'PAID'].includes(st)) return 'success';
    if (['SUBMITTED', 'HOD_APPROVED', 'PARTIALLY_RECEIVED'].includes(st)) return 'info';
    if (['DRAFT', 'PENDING'].includes(st)) return 'warning';
    return 'danger';
};

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/procurement/dashboard');
        data.value = res.data.data || data.value;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load Procurement Dashboard.';
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="hrms-page">
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="purchase" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Procurement Executive Dashboard</h1>
                    <p class="hrd-toolbar__sub">
                        Live Requisition-to-Pay command center: demands, L1 vendor quotes, open PO commitments, GRNI clearing &amp; low-stock alerts
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/procurement/requisitions" class="hrd-btn-ghost">
                    <AppIcon name="file" :size="14" /> Requisitions
                </RouterLink>
                <RouterLink to="/procurement/quotations" class="hrd-btn-ghost">
                    <AppIcon name="ledger" :size="14" /> Quotations &amp; L1
                </RouterLink>
                <RouterLink to="/procurement" class="hrd-btn-primary">
                    <AppIcon name="purchase" :size="14" /> PO, GRN &amp; Invoices
                </RouterLink>
            </div>
        </div>

        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading hrd-card">
            <span class="spinner dark"></span>
            <span>Loading procurement intelligence...</span>
        </div>

        <template v-else>
            <!-- 6 Executive KPI Cards -->
            <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))">
                <RouterLink to="/procurement/requisitions" class="hrd-kpi hrd-kpi--primary" style="text-decoration: none">
                    <span class="hrd-kpi__icon"><AppIcon name="file" :size="19" /></span>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.kpis.open_requisitions }}</span>
                        <span class="hrd-kpi__label">Open Requisitions</span>
                        <span class="hrd-kpi__hint">{{ data.kpis.pending_approval_requisitions }} awaiting approval</span>
                    </div>
                </RouterLink>

                <RouterLink to="/procurement/quotations" class="hrd-kpi hrd-kpi--indigo" style="text-decoration: none">
                    <span class="hrd-kpi__icon"><AppIcon name="ledger" :size="19" /></span>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.kpis.active_quotations }}</span>
                        <span class="hrd-kpi__label">Active Vendor Quotes</span>
                        <span class="hrd-kpi__hint">Ready for L1 evaluation</span>
                    </div>
                </RouterLink>

                <RouterLink to="/procurement" class="hrd-kpi hrd-kpi--info" style="text-decoration: none">
                    <span class="hrd-kpi__icon"><AppIcon name="purchase" :size="19" /></span>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.kpis.open_pos_value_minor) }}</span>
                        <span class="hrd-kpi__label">Open PO Commitments ({{ data.kpis.open_pos_count }})</span>
                        <span class="hrd-kpi__hint">Awaiting goods receipt</span>
                    </div>
                </RouterLink>

                <RouterLink to="/procurement" class="hrd-kpi hrd-kpi--warning" style="text-decoration: none">
                    <span class="hrd-kpi__icon"><AppIcon name="stock" :size="19" /></span>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.kpis.open_grni_minor) }}</span>
                        <span class="hrd-kpi__label">Open GRNI Clearing ({{ data.kpis.uninvoiced_grns_count }})</span>
                        <span class="hrd-kpi__hint">Received, pending vendor bill</span>
                    </div>
                </RouterLink>

                <RouterLink to="/procurement" class="hrd-kpi hrd-kpi--danger" style="text-decoration: none">
                    <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.kpis.unpaid_ap_minor) }}</span>
                        <span class="hrd-kpi__label">Unpaid Vendor AP ({{ data.kpis.unpaid_ap_count }})</span>
                        <span class="hrd-kpi__hint">Verified invoices due</span>
                    </div>
                </RouterLink>

                <RouterLink to="/products" class="hrd-kpi hrd-kpi--success" style="text-decoration: none">
                    <span class="hrd-kpi__icon"><AppIcon name="alert" :size="19" /></span>
                    <div class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.kpis.low_stock_count }}</span>
                        <span class="hrd-kpi__label">Low-Stock Reorder Alerts</span>
                        <span class="hrd-kpi__hint">At or below minimum stock</span>
                    </div>
                </RouterLink>
            </div>

            <!-- 5-Stage Procure-to-Pay Funnel Strip -->
            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Procure-to-Pay Pipeline Health</h2>
                        <p class="hrd-card__sub">End-to-end document flow from Requisition through 3-Way Match Vendor Settlement</p>
                    </div>
                </div>
                <div class="hrd-card__body">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px">
                        <div
                            v-for="(step, idx) in data.pipeline"
                            :key="step.stage"
                            style="padding: 14px; border-radius: 12px; border: 1px solid var(--hr-border); background: var(--hr-surface-alt)"
                        >
                            <div style="font-size: 12px; font-weight: 800; color: var(--hr-primary); text-transform: uppercase">
                                Stage {{ idx + 1 }} · {{ step.stage }}
                            </div>
                            <div style="font-size: 24px; font-weight: 900; color: var(--hr-text); margin-top: 6px">{{ step.count }}</div>
                            <div style="font-size: 12.5px; color: var(--hr-muted); margin-top: 2px">{{ step.open }} open / active</div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Two-Column Insights: Top Suppliers + Low-Stock Reorder Watchlist -->
            <div class="hrd-grid-8-4">
                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Recent Demand &amp; Purchase Requisitions</h2>
                            <p class="hrd-card__sub">Latest departmental requests and quotation readiness</p>
                        </div>
                        <RouterLink to="/procurement/requisitions" class="hrd-btn-ghost" style="padding: 5px 11px">View All →</RouterLink>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!data.recent_requisitions.length" class="empty-state">No purchase requisitions created yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>PR #</th>
                                        <th>Department</th>
                                        <th>Type / Priority</th>
                                        <th class="number">Est. Budget</th>
                                        <th class="number">Quotes</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="pr in data.recent_requisitions" :key="pr.id">
                                        <td><strong>{{ pr.requisition_number }}</strong><small>{{ fmtDate(pr.requisition_date) }}</small></td>
                                        <td>{{ pr.department?.name || 'General' }}<small>{{ pr.requester?.name || '' }}</small></td>
                                        <td><strong>{{ pr.requisition_type }}</strong><small>{{ pr.priority }}</small></td>
                                        <td class="number"><strong>{{ fmtMoney(pr.estimated_total_minor) }}</strong></td>
                                        <td class="number">{{ pr.quotations_count || 0 }}</td>
                                        <td><span class="status" :class="statusTone(pr.status)">{{ pr.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Top Suppliers by PO Spend</h2>
                            <p class="hrd-card__sub">Cumulative purchase order commitments</p>
                        </div>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!data.top_suppliers.length" class="empty-state">No purchase orders recorded yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead><tr><th>Supplier</th><th class="number">POs</th><th class="number">Spend</th></tr></thead>
                                <tbody>
                                    <tr v-for="s in data.top_suppliers" :key="s.supplier_id">
                                        <td><strong>{{ s.supplier_name }}</strong></td>
                                        <td class="number">{{ s.po_count }}</td>
                                        <td class="number"><strong>{{ fmtMoney(s.total_spend_minor) }}</strong></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>

            <!-- Low-Stock Reorder Watchlist -->
            <section class="hrd-card" style="margin-top: 18px">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">Low-Stock Reorder Watchlist ({{ data.low_stock_watchlist.length }})</h2>
                        <p class="hrd-card__sub">Active SKUs at or below reorder threshold — initiate Purchase Requisitions immediately</p>
                    </div>
                    <RouterLink to="/procurement/requisitions" class="hrd-btn-primary" style="padding: 6px 12px">
                        <AppIcon name="plus" :size="13" /> Create Requisition
                    </RouterLink>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div v-if="!data.low_stock_watchlist.length" class="empty-state">All active inventory SKUs are safely above minimum stock thresholds.</div>
                    <div v-else class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>SKU</th>
                                    <th>Product Name</th>
                                    <th class="number">On Hand</th>
                                    <th class="number">Minimum Level</th>
                                    <th class="number">Last Purchase Price</th>
                                    <th>Alert</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in data.low_stock_watchlist" :key="p.id">
                                    <td><strong>{{ p.sku }}</strong></td>
                                    <td>{{ p.name }}</td>
                                    <td class="number" style="color: #dc2626; font-weight: 800">{{ p.current_stock }} {{ p.unit }}</td>
                                    <td class="number">{{ p.minimum_stock_level }} {{ p.unit }}</td>
                                    <td class="number">PKR {{ Number(p.purchase_price || 0).toLocaleString(undefined, { minimumFractionDigits: 2 }) }}</td>
                                    <td>
                                        <span class="status" :class="Number(p.current_stock) <= 0 ? 'danger' : 'warning'">
                                            {{ Number(p.current_stock) <= 0 ? 'OUT OF STOCK' : 'REORDER NOW' }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </template>
    </div>
</template>
