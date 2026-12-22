<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import api from '../services/api';
import AppIcon from '../components/common/AppIcon.vue';
import DataPagination from '../components/common/DataPagination.vue';
import { useClientPagination } from '../composables/usePagination';
import { companyProfile } from '../services/auth';
import { localDateString } from '../services/format';

const route = useRoute();
const router = useRouter();
const today = localDateString();

const tab = ref(['grn', 'invoices'].includes(route.query.tab) ? route.query.tab : 'po');
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const notice = ref('');

const currency = computed(() => String(companyProfile.value?.currency || 'PKR').toUpperCase());
const money = (minor) =>
    `${currency.value} ` + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (v) => (v ? String(v).slice(0, 10) : '—');

const pos = ref([]);
const grns = ref([]);
const invoices = ref([]);
const poMeta = reactive({ page: 1, last_page: 1, total: 0, per_page: 15 });
const grnMeta = reactive({ page: 1, last_page: 1, total: 0, per_page: 15 });
const invMeta = reactive({ page: 1, last_page: 1, total: 0, per_page: 15 });
const suppliers = ref([]);
const products = ref([]);
const approvedPrs = ref([]);

const filters = reactive({
    supplier_id: '',
    status: '',
    search: '',
});

// Modals
const showPoModal = ref(false);
const poForm = reactive({
    purchase_requisition_id: '',
    order_date: today,
    expected_date: '',
    supplier_id: '',
    notes: '',
    items: [],
});

const showGrnModal = ref(false);
const grnForm = reactive({
    purchase_order_id: '',
    received_date: today,
    notes: '',
    items: [],
});

const showInvModal = ref(false);
const invForm = reactive({
    receiving_order_id: '',
    supplier_invoice_number: '',
    invoice_date: today,
    due_date: '',
    tax: 0,
    notes: '',
    items: [],
});

const payingInv = ref(null);
const payForm = reactive({
    payment_date: today,
    amount: '',
    payment_method: 'bank_transfer',
    reference_number: '',
});

const inspecting = ref(null); // { kind: 'po'|'grn'|'invoice', record }

watch(
    () => route.query.tab,
    (t) => {
        tab.value = ['grn', 'invoices'].includes(t) ? t : 'po';
    }
);

function switchTab(nextTab) {
    tab.value = nextTab;
    filters.status = '';
    router.replace({ path: '/procurement', query: nextTab === 'po' ? {} : { tab: nextTab } });
    loadAll();
}

// Computed KPIs
const kpis = computed(() => {
    const openPos = pos.value.filter((p) => ['DRAFT', 'APPROVED', 'PARTIALLY_RECEIVED'].includes(p.status));
    const postedGrns = grns.value.filter((g) => g.status === 'POSTED');
    const postedInvs = invoices.value.filter((i) => i.status === 'POSTED');
    return {
        poCount: pos.value.length,
        openPoValue: openPos.reduce((s, p) => s + Number(p.total_minor || 0), 0),
        grnCount: postedGrns.length,
        grnValue: postedGrns.reduce((s, g) => s + Number(g.total_cost_minor || 0), 0),
        invCount: postedInvs.length,
        invTotal: postedInvs.reduce((s, i) => s + Number(i.grand_total_minor || 0), 0),
        dueTotal: postedInvs.reduce((s, i) => s + Number(i.due_minor || 0), 0),
        totalVariance: postedInvs.reduce((s, i) => s + Number(i.variance_minor || 0), 0),
    };
});

const receivablePos = computed(() => pos.value.filter((p) => ['APPROVED', 'PARTIALLY_RECEIVED'].includes(p.status)));
const invoiceableGrns = computed(() =>
    grns.value.filter((g) => g.status === 'POSTED' && (g.items || []).some((i) => Number(i.received_qty) > Number(i.invoiced_qty)))
);

const poLiveTotalMinor = computed(() =>
    poForm.items.reduce((sum, i) => sum + Math.round(Number(i.quantity || 0) * Number(i.unit_price || 0) * 100), 0)
);

const invPreview = computed(() => {
    let grni = 0;
    let actual = 0;
    for (const i of invForm.items) {
        const qty = Number(i.invoiced_qty || 0);
        grni += Math.round(qty * Number(i.po_unit_cost_minor || 0));
        actual += Math.round(qty * Math.round(Number(i.invoice_unit_price || 0) * 100));
    }
    const tax = Math.round(Number(invForm.tax || 0) * 100);
    return { grni, actual, variance: actual - grni, grandTotal: actual + tax };
});

const statusOptions = computed(() => {
    if (tab.value === 'po') return ['DRAFT', 'APPROVED', 'PARTIALLY_RECEIVED', 'RECEIVED', 'CANCELLED'];
    if (tab.value === 'grn') return ['POSTED', 'REVERSED'];
    return ['POSTED', 'REVERSED'];
});

const statusTone = (st) => {
    if (['RECEIVED', 'POSTED'].includes(st)) return 'success';
    if (['APPROVED', 'PARTIALLY_RECEIVED'].includes(st)) return 'info';
    if (st === 'DRAFT') return 'warning';
    return 'danger';
};

async function loadMeta() {
    try {
        const lkRes = await api.get('/procurement/lookups');
        const d = lkRes.data.data || {};
        suppliers.value = d.suppliers || [];
        products.value = d.products || [];
        approvedPrs.value = d.approved_requisitions || [];
    } catch {
        // Non-blocking
    }
}

async function loadAll() {
    loading.value = true;
    error.value = '';
    try {
        const sharedParams = {};
        if (filters.supplier_id) sharedParams.supplier_id = filters.supplier_id;
        if (filters.search) sharedParams.search = filters.search;

        const poParams = { ...sharedParams, page: poMeta.page, per_page: poMeta.per_page, ...(tab.value === 'po' && filters.status ? { status: filters.status } : {}) };
        const grnParams = { ...sharedParams, page: grnMeta.page, per_page: grnMeta.per_page, ...(tab.value === 'grn' && filters.status ? { status: filters.status } : {}) };
        const invParams = { ...sharedParams, page: invMeta.page, per_page: invMeta.per_page, ...(tab.value === 'invoices' && filters.status ? { status: filters.status } : {}) };

        const [poRes, grnRes, invRes] = await Promise.all([
            api.get('/purchase-orders', { params: poParams }),
            api.get('/receiving-orders', { params: grnParams }),
            api.get('/vendor-invoices', { params: invParams }),
        ]);
        const poPage = poRes.data.data || {};
        const grnPage = grnRes.data.data || {};
        const invPage = invRes.data.data || {};
        pos.value = poPage.data || [];
        grns.value = grnPage.data || [];
        invoices.value = invPage.data || [];
        Object.assign(poMeta, { page: poPage.current_page || 1, last_page: poPage.last_page || 1, total: poPage.total || pos.value.length, per_page: poPage.per_page || poMeta.per_page });
        Object.assign(grnMeta, { page: grnPage.current_page || 1, last_page: grnPage.last_page || 1, total: grnPage.total || grns.value.length, per_page: grnPage.per_page || grnMeta.per_page });
        Object.assign(invMeta, { page: invPage.current_page || 1, last_page: invPage.last_page || 1, total: invPage.total || invoices.value.length, per_page: invPage.per_page || invMeta.per_page });
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load procurement records.';
    } finally {
        loading.value = false;
    }
}

function setServerPage(meta, p) {
    meta.page = p;
    loadAll();
}

function setServerPerPage(meta, pp) {
    meta.per_page = pp;
    meta.page = 1;
    loadAll();
}

function resetFilters() {
    Object.assign(filters, { supplier_id: '', status: '', search: '' });
    poMeta.page = 1;
    grnMeta.page = 1;
    invMeta.page = 1;
    loadAll();
}

// PO Actions
function openPoModal() {
    Object.assign(poForm, {
        purchase_requisition_id: '',
        order_date: today,
        expected_date: '',
        supplier_id: '',
        notes: '',
        items: [{ product_id: '', quantity: 1, unit_price: 0 }],
    });
    error.value = '';
    showPoModal.value = true;
}

function loadItemsFromApprovedPr() {
    const pr = approvedPrs.value.find((p) => String(p.id) === String(poForm.purchase_requisition_id));
    if (!pr) return;
    const mapped = (pr.items || [])
        .filter((i) => Boolean(i.product_id))
        .map((i) => ({
            product_id: i.product_id,
            quantity: Number(i.requested_qty || 1),
            unit_price: Number(((i.estimated_unit_price_minor || 0) / 100).toFixed(2)),
        }));
    if (mapped.length) {
        poForm.items = mapped;
        poForm.notes = `Converted directly from ${pr.requisition_number}`;
    }
}

function choosePoProduct(item) {
    const p = products.value.find((x) => String(x.id) === String(item.product_id));
    if (p) item.unit_price = Number(p.purchase_price || 0);
}

async function savePo() {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            order_date: poForm.order_date,
            expected_date: poForm.expected_date || null,
            supplier_id: Number(poForm.supplier_id),
            purchase_requisition_id: poForm.purchase_requisition_id ? Number(poForm.purchase_requisition_id) : null,
            notes: poForm.notes || null,
            items: poForm.items,
        };
        const { data } = await api.post('/purchase-orders', payload);
        showPoModal.value = false;
        notice.value = `PO ${data.data.po_number} created (commitment memo).`;
        await Promise.all([loadMeta(), loadAll()]);
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {}).flat().join(' ') || e.response?.data?.message || 'Unable to create PO.';
    } finally {
        saving.value = false;
    }
}

async function approvePo(po) {
    if (!confirm(`Approve ${po.po_number}? Approved POs remain non-posting commitments until Goods Receipt.`)) return;
    error.value = '';
    notice.value = '';
    try {
        await api.post(`/purchase-orders/${po.id}/approve`);
        notice.value = `PO ${po.po_number} approved and ready for Goods Receipt (GRN).`;
        await loadAll();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to approve PO.';
    }
}

// GRN Actions
function openGrnModal(po = null) {
    Object.assign(grnForm, {
        purchase_order_id: po ? po.id : '',
        received_date: today,
        notes: '',
        items: [],
    });
    if (po) populateGrnItems(po);
    error.value = '';
    showGrnModal.value = true;
}

function populateGrnItems(po) {
    const target = typeof po === 'object' && po !== null ? po : pos.value.find((x) => String(x.id) === String(grnForm.purchase_order_id));
    if (!target) {
        grnForm.items = [];
        return;
    }
    grnForm.items = (target.items || [])
        .map((i) => {
            const rem = Math.max(0, Number(i.ordered_qty) - Number(i.received_qty));
            return {
                purchase_order_item_id: i.id,
                product_name: i.product?.name || `#${i.product_id}`,
                sku: i.product?.sku || '',
                ordered: i.ordered_qty,
                remaining: rem,
                unit_price_minor: i.unit_price_minor,
                received_qty: rem,
            };
        })
        .filter((i) => i.remaining > 0);
}

async function saveGrn() {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            purchase_order_id: Number(grnForm.purchase_order_id),
            received_date: grnForm.received_date,
            notes: grnForm.notes || null,
            items: grnForm.items
                .filter((i) => Number(i.received_qty) > 0)
                .map((i) => ({ purchase_order_item_id: i.purchase_order_item_id, received_qty: i.received_qty })),
        };
        const { data } = await api.post('/receiving-orders', payload);
        showGrnModal.value = false;
        notice.value = `GRN ${data.data.grn_number} posted (DR Inventory Asset / CR GRNI Clearing).`;
        switchTab('grn');
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {}).flat().join(' ') || e.response?.data?.message || 'Unable to post GRN.';
    } finally {
        saving.value = false;
    }
}

async function reverseGrn(grn) {
    const reason = prompt(`Reason for reversing ${grn.grn_number}:`);
    if (!reason?.trim()) return;
    error.value = '';
    try {
        await api.post(`/receiving-orders/${grn.id}/reverse`, { reason: reason.trim() });
        notice.value = `${grn.grn_number} reversed via mirror GL journal.`;
        await loadAll();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to reverse GRN.';
    }
}

// Vendor Invoice Actions
function openInvModal(grn = null) {
    Object.assign(invForm, {
        receiving_order_id: grn ? grn.id : '',
        supplier_invoice_number: '',
        invoice_date: today,
        due_date: '',
        tax: 0,
        notes: '',
        items: [],
    });
    if (grn) populateInvItems(grn);
    error.value = '';
    showInvModal.value = true;
}

function populateInvItems(grn) {
    const target = typeof grn === 'object' && grn !== null ? grn : grns.value.find((x) => String(x.id) === String(invForm.receiving_order_id));
    if (!target) {
        invForm.items = [];
        return;
    }
    invForm.items = (target.items || [])
        .map((i) => {
            const rem = Math.max(0, Number(i.received_qty) - Number(i.invoiced_qty));
            return {
                receiving_order_item_id: i.id,
                product_name: i.product?.name || `#${i.product_id}`,
                remaining: rem,
                po_unit_cost_minor: i.po_unit_cost_minor,
                invoiced_qty: rem,
                invoice_unit_price: (i.po_unit_cost_minor / 100).toFixed(2),
            };
        })
        .filter((i) => i.remaining > 0);
}

async function saveInv() {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            receiving_order_id: Number(invForm.receiving_order_id),
            supplier_invoice_number: invForm.supplier_invoice_number,
            invoice_date: invForm.invoice_date,
            due_date: invForm.due_date || null,
            tax: Number(invForm.tax || 0),
            notes: invForm.notes || null,
            items: invForm.items
                .filter((i) => Number(i.invoiced_qty) > 0)
                .map((i) => ({
                    receiving_order_item_id: i.receiving_order_item_id,
                    invoiced_qty: i.invoiced_qty,
                    invoice_unit_price: i.invoice_unit_price,
                })),
        };
        const { data } = await api.post('/vendor-invoices', payload);
        showInvModal.value = false;
        notice.value = `Vendor invoice ${data.data.document_number} verified & posted (GRNI cleared, AP credited).`;
        switchTab('invoices');
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {}).flat().join(' ') || e.response?.data?.message || 'Unable to post vendor invoice.';
    } finally {
        saving.value = false;
    }
}

function openPayModal(inv) {
    payingInv.value = inv;
    Object.assign(payForm, {
        payment_date: today,
        amount: (inv.due_minor / 100).toFixed(2),
        payment_method: 'bank_transfer',
        reference_number: `PAY-${inv.document_number}`,
    });
    error.value = '';
}

async function submitPay() {
    saving.value = true;
    error.value = '';
    try {
        await api.post(`/vendor-invoices/${payingInv.value.id}/pay`, payForm);
        notice.value = `Vendor payment posted against ${payingInv.value.document_number} (DR AP Control / CR Bank or Cash).`;
        payingInv.value = null;
        await loadAll();
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {}).flat().join(' ') || e.response?.data?.message || 'Unable to record payment.';
    } finally {
        saving.value = false;
    }
}

async function reverseInv(inv) {
    const reason = prompt(`Reason for reversing ${inv.document_number}:`);
    if (!reason?.trim()) return;
    error.value = '';
    try {
        await api.post(`/vendor-invoices/${inv.id}/reverse`, { reason: reason.trim() });
        notice.value = `${inv.document_number} reversed via mirror GL journal.`;
        await loadAll();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to reverse vendor invoice.';
    }
}

async function openDocPdf(kind, id) {
    const map = {
        po: `/purchase-orders/${id}/pdf`,
        grn: `/receiving-orders/${id}/pdf`,
        invoice: `/vendor-invoices/${id}/pdf`,
    };
    try {
        const res = await api.get(map[kind], { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open PDF document.';
    }
}

onMounted(async () => {
    await Promise.all([loadMeta(), loadAll()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="purchase" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Purchase Orders, GRN &amp; 3-Way Match Invoices</h1>
                    <p class="hrd-toolbar__sub">
                        Controlled Procure-to-Pay execution: PO commitments, GRN inventory receipt (GRNI), 3-way price variance &amp; AP vendor settlements
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/procurement/dashboard" class="hrd-btn-ghost">
                    <AppIcon name="dashboard" :size="14" /> Dashboard
                </RouterLink>
                <RouterLink to="/procurement/requisitions" class="hrd-btn-ghost">
                    <AppIcon name="file" :size="14" /> Requisitions
                </RouterLink>
                <RouterLink to="/procurement/quotations" class="hrd-btn-ghost">
                    <AppIcon name="ledger" :size="14" /> Quotes &amp; L1
                </RouterLink>
                <button v-if="tab === 'po'" type="button" class="hrd-btn-primary" @click="openPoModal">
                    <AppIcon name="plus" :size="14" /> New Purchase Order
                </button>
                <button v-else-if="tab === 'grn'" type="button" class="hrd-btn-primary" @click="openGrnModal()">
                    <AppIcon name="plus" :size="14" /> Post Goods Receipt (GRN)
                </button>
                <button v-else type="button" class="hrd-btn-primary" @click="openInvModal()">
                    <AppIcon name="plus" :size="14" /> Verify Vendor Invoice
                </button>
            </div>
        </div>

        <div v-if="notice" class="success-message">{{ notice }}</div>
        <div v-if="error && !showPoModal && !showGrnModal && !showInvModal && !payingInv" class="error">{{ error }}</div>

        <!-- 4 Executive KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))">
            <button type="button" class="hrd-kpi hrd-kpi--primary" :class="{ active: tab === 'po' }" @click="switchTab('po')">
                <span class="hrd-kpi__icon"><AppIcon name="purchase" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(kpis.openPoValue) }}</span>
                    <span class="hrd-kpi__label">Purchase Orders ({{ kpis.poCount }})</span>
                    <span class="hrd-kpi__hint">Open commitment memo value</span>
                </div>
            </button>

            <button type="button" class="hrd-kpi hrd-kpi--info" :class="{ active: tab === 'grn' }" @click="switchTab('grn')">
                <span class="hrd-kpi__icon"><AppIcon name="stock" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(kpis.grnValue) }}</span>
                    <span class="hrd-kpi__label">Posted GRNs ({{ kpis.grnCount }})</span>
                    <span class="hrd-kpi__hint">{{ invoiceableGrns.length }} awaiting vendor invoice</span>
                </div>
            </button>

            <button type="button" class="hrd-kpi hrd-kpi--indigo" :class="{ active: tab === 'invoices' }" @click="switchTab('invoices')">
                <span class="hrd-kpi__icon"><AppIcon name="receipt" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(kpis.invTotal) }}</span>
                    <span class="hrd-kpi__label">3-Way Verified Invoices ({{ kpis.invCount }})</span>
                    <span class="hrd-kpi__hint">Net PPV: {{ kpis.totalVariance >= 0 ? '+' : '-' }}{{ money(Math.abs(kpis.totalVariance)) }}</span>
                </div>
            </button>

            <button type="button" class="hrd-kpi hrd-kpi--danger" @click="switchTab('invoices')">
                <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ money(kpis.dueTotal) }}</span>
                    <span class="hrd-kpi__label">Unpaid Vendor Balance (AP)</span>
                    <span class="hrd-kpi__hint">Reconciled 1:1 with AP Control</span>
                </div>
            </button>
        </div>

        <!-- Tabs -->
        <div class="ep-pills">
            <button type="button" :class="{ active: tab === 'po' }" @click="switchTab('po')">
                1. Purchase Orders ({{ pos.length }})
            </button>
            <button type="button" :class="{ active: tab === 'grn' }" @click="switchTab('grn')">
                2. Goods Receipts / GRN ({{ grns.length }})
            </button>
            <button type="button" :class="{ active: tab === 'invoices' }" @click="switchTab('invoices')">
                3. 3-Way Vendor Invoices ({{ invoices.length }})
            </button>
        </div>

        <!-- Filters -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter 3-Way Procurement Register</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadAll">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(195px, 1fr))">
                <div class="field">
                    <label>Supplier</label>
                    <select v-model="filters.supplier_id" @change="loadAll">
                        <option value="">All Suppliers</option>
                        <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadAll">
                        <option value="">All Statuses</option>
                        <option v-for="st in statusOptions" :key="st" :value="st">{{ st }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="PO #, GRN #, Invoice #, supplier..." @keyup.enter="loadAll" />
                </div>
            </div>
        </section>

        <!-- TAB 1: Purchase Orders -->
        <section v-if="tab === 'po'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Purchase Orders ({{ pos.length }})</h2>
                    <p class="hrd-card__sub">Non-posting supplier commitments — approve to unlock Warehouse Goods Receipt (GRN)</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading purchase orders...</span></div>
                <div v-else-if="!pos.length" class="empty-state">No purchase orders match the selected filters.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>PO #</th>
                                <th>Source Link</th>
                                <th>Supplier</th>
                                <th>Dates</th>
                                <th class="number">Total</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="po in pos" :key="po.id">
                                <td><strong>{{ po.po_number }}</strong><small>{{ (po.items || []).length }} item(s)</small></td>
                                <td>
                                    <span v-if="po.requisition" class="status info">{{ po.requisition.requisition_number }}</span>
                                    <span v-else style="color: var(--hr-muted)">Direct PO</span>
                                    <small v-if="po.quotation">{{ po.quotation.quotation_number }}</small>
                                </td>
                                <td><strong>{{ po.supplier?.name || '—' }}</strong></td>
                                <td>
                                    <strong>{{ fmtDate(po.order_date) }}</strong>
                                    <small v-if="po.expected_date">ETA: {{ fmtDate(po.expected_date) }}</small>
                                </td>
                                <td class="number"><strong>{{ money(po.total_minor) }}</strong></td>
                                <td><span class="status" :class="statusTone(po.status)">{{ po.status }}</span></td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="inspecting = { kind: 'po', record: po }">
                                            <AppIcon name="eye" :size="13" /> Inspect
                                        </button>
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openDocPdf('po', po.id)">
                                            <AppIcon name="print" :size="13" /> PO PDF
                                        </button>
                                        <button v-if="po.status === 'DRAFT'" type="button" class="hrd-btn-primary" style="padding: 5px 10px" @click="approvePo(po)">
                                            Approve
                                        </button>
                                        <button
                                            v-if="['APPROVED', 'PARTIALLY_RECEIVED'].includes(po.status)"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 10px"
                                            @click="openGrnModal(po)"
                                        >
                                            Receive Goods
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="poMeta.page" :last-page="poMeta.last_page" :total="poMeta.total" :per-page="poMeta.per_page" :loading="loading" @page-change="(p) => setServerPage(poMeta, p)" @per-page-change="(pp) => setServerPerPage(poMeta, pp)" />
            </div>
        </section>

        <!-- TAB 2: Receiving Orders / GRN -->
        <section v-else-if="tab === 'grn'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Goods Receiving Notes / GRN ({{ grns.length }})</h2>
                    <p class="hrd-card__sub">Each posted GRN updates weighted-average inventory cost and posts DR Inventory Asset / CR GRNI Clearing</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading goods receipts...</span></div>
                <div v-else-if="!grns.length" class="empty-state">No goods receipts posted yet.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>GRN #</th>
                                <th>Linked PO</th>
                                <th>Supplier</th>
                                <th>Received Date</th>
                                <th class="number">Inventory Value</th>
                                <th>Status &amp; GL</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="g in grns" :key="g.id">
                                <td><strong>{{ g.grn_number }}</strong><small>{{ (g.items || []).length }} item(s)</small></td>
                                <td><strong>{{ g.purchase_order?.po_number || '—' }}</strong></td>
                                <td><strong>{{ g.supplier?.name || '—' }}</strong></td>
                                <td>{{ fmtDate(g.received_date) }}</td>
                                <td class="number"><strong>{{ money(g.total_cost_minor) }}</strong></td>
                                <td>
                                    <span class="status" :class="statusTone(g.status)">{{ g.status }}</span>
                                    <small v-if="g.gl_transaction">{{ g.gl_transaction.journal_number }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="inspecting = { kind: 'grn', record: g }">
                                            <AppIcon name="eye" :size="13" /> Inspect
                                        </button>
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openDocPdf('grn', g.id)">
                                            <AppIcon name="print" :size="13" /> GRN PDF
                                        </button>
                                        <button
                                            v-if="g.status === 'POSTED' && (g.items || []).some((i) => Number(i.received_qty) > Number(i.invoiced_qty))"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 10px"
                                            @click="openInvModal(g)"
                                        >
                                            Match Invoice
                                        </button>
                                        <button
                                            v-if="g.status === 'POSTED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #dc2626"
                                            @click="reverseGrn(g)"
                                        >
                                            Reverse
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="grnMeta.page" :last-page="grnMeta.last_page" :total="grnMeta.total" :per-page="grnMeta.per_page" :loading="loading" @page-change="(p) => setServerPage(grnMeta, p)" @per-page-change="(pp) => setServerPerPage(grnMeta, pp)" />
            </div>
        </section>

        <!-- TAB 3: Vendor Invoices (3-Way Match) -->
        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">3-Way Matched Vendor Invoices ({{ invoices.length }})</h2>
                    <p class="hrd-card__sub">Clears GRNI against AP Control, routes price differences to PPV, and tracks vendor payments</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading vendor invoices...</span></div>
                <div v-else-if="!invoices.length" class="empty-state">No vendor invoices verified yet.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Doc # / Supplier Bill</th>
                                <th>GRN / PO</th>
                                <th>Supplier</th>
                                <th class="number">PPV Variance</th>
                                <th class="number">Grand Total</th>
                                <th class="number">Balance Due</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="inv in invoices" :key="inv.id">
                                <td>
                                    <strong>{{ inv.document_number }}</strong>
                                    <small>Bill: {{ inv.supplier_invoice_number }} · {{ fmtDate(inv.invoice_date) }}</small>
                                </td>
                                <td>
                                    <strong>{{ inv.receiving_order?.grn_number || '—' }}</strong>
                                    <small>{{ inv.receiving_order?.purchase_order?.po_number || '' }}</small>
                                </td>
                                <td><strong>{{ inv.supplier?.name || '—' }}</strong></td>
                                <td class="number">
                                    <span
                                        class="status"
                                        :class="inv.variance_minor === 0 ? 'success' : inv.variance_minor > 0 ? 'warning' : 'info'"
                                    >
                                        {{ inv.variance_minor === 0 ? 'Exact 0.00' : (inv.variance_minor > 0 ? '+' : '-') + money(Math.abs(inv.variance_minor)) }}
                                    </span>
                                </td>
                                <td class="number"><strong>{{ money(inv.grand_total_minor) }}</strong></td>
                                <td class="number">
                                    <strong :style="inv.due_minor > 0 ? 'color: #dc2626' : 'color: #16a34a'">{{ money(inv.due_minor) }}</strong>
                                </td>
                                <td>
                                    <span class="status" :class="statusTone(inv.status)">{{ inv.status }}</span>
                                    <small v-if="inv.gl_transaction">{{ inv.gl_transaction.journal_number }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="inspecting = { kind: 'invoice', record: inv }">
                                            <AppIcon name="eye" :size="13" /> 3-Way
                                        </button>
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openDocPdf('invoice', inv.id)">
                                            <AppIcon name="print" :size="13" /> PDF
                                        </button>
                                        <button
                                            v-if="inv.status === 'POSTED' && inv.due_minor > 0"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 10px"
                                            @click="openPayModal(inv)"
                                        >
                                            Pay Vendor
                                        </button>
                                        <button
                                            v-if="inv.status === 'POSTED' && inv.paid_minor === 0"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #dc2626"
                                            @click="reverseInv(inv)"
                                        >
                                            Reverse
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="invMeta.page" :last-page="invMeta.last_page" :total="invMeta.total" :per-page="invMeta.per_page" :loading="loading" @page-change="(p) => setServerPage(invMeta, p)" @per-page-change="(pp) => setServerPerPage(invMeta, pp)" />
            </div>
        </section>

        <!-- Modal 1: Create Purchase Order -->
        <div v-if="showPoModal" class="modal-backdrop" @click.self="showPoModal = false">
            <div class="detail-modal" style="max-width: 820px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Procurement Commitment</span><strong>Create Purchase Order</strong></div>
                    <button type="button" class="icon-only secondary" @click="showPoModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="savePo">
                    <div v-if="error" class="error">{{ error }}</div>
                    <div class="form-grid" style="grid-template-columns: repeat(2, minmax(0, 1fr))">
                        <div class="field">
                            <label>Import from Approved Requisition (Optional)</label>
                            <select v-model="poForm.purchase_requisition_id" @change="loadItemsFromApprovedPr">
                                <option value="">Direct Purchase Order (No PR)</option>
                                <option v-for="pr in approvedPrs" :key="pr.id" :value="pr.id">
                                    {{ pr.requisition_number }} — {{ pr.department?.name || 'General' }}
                                </option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Supplier *</label>
                            <select v-model="poForm.supplier_id" required>
                                <option value="">Select Supplier</option>
                                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Order Date *</label><input v-model="poForm.order_date" type="date" required /></div>
                        <div class="field"><label>Expected Delivery Date</label><input v-model="poForm.expected_date" type="date" /></div>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin: 14px 0 8px">
                        <strong style="font-size: 13.5px">Order Items · Total: {{ money(poLiveTotalMinor) }}</strong>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="poForm.items.push({ product_id: '', quantity: 1, unit_price: 0 })">
                            <AppIcon name="plus" :size="13" /> Add Line
                        </button>
                    </div>

                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin-bottom: 12px">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product *</th>
                                    <th class="number" style="width: 120px">Qty *</th>
                                    <th class="number" style="width: 150px">PO Unit Price *</th>
                                    <th class="number" style="width: 140px">Line Total</th>
                                    <th style="width: 44px"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(item, i) in poForm.items" :key="i">
                                    <td>
                                        <select v-model="item.product_id" required @change="choosePoProduct(item)">
                                            <option value="">Select Product</option>
                                            <option v-for="p in products" :key="p.id" :value="p.id">{{ p.sku }} — {{ p.name }}</option>
                                        </select>
                                    </td>
                                    <td><input v-model.number="item.quantity" type="number" min="0.001" step="0.001" required /></td>
                                    <td><input v-model.number="item.unit_price" type="number" min="0" step="0.01" required /></td>
                                    <td class="number"><strong>{{ money(Math.round(Number(item.quantity || 0) * Number(item.unit_price || 0) * 100)) }}</strong></td>
                                    <td>
                                        <button
                                            v-if="poForm.items.length > 1"
                                            type="button"
                                            class="secondary icon-only danger-button"
                                            @click="poForm.items.splice(i, 1)"
                                        >
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="field"><label>Delivery Terms / Notes</label><input v-model="poForm.notes" placeholder="Warehouse dock instructions or payment terms" /></div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showPoModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="saving">{{ saving ? 'Creating...' : 'Create Purchase Order' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 2: Post Goods Receipt (GRN) -->
        <div v-if="showGrnModal" class="modal-backdrop" @click.self="showGrnModal = false">
            <div class="detail-modal" style="max-width: 780px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Warehouse Receiving &amp; GRNI GL</span><strong>Post Goods Receiving Note (GRN)</strong></div>
                    <button type="button" class="icon-only secondary" @click="showGrnModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="saveGrn">
                    <div v-if="error" class="error">{{ error }}</div>
                    <div class="form-grid" style="grid-template-columns: 1.5fr 1fr 1.5fr">
                        <div class="field">
                            <label>Approved Purchase Order *</label>
                            <select v-model="grnForm.purchase_order_id" required @change="populateGrnItems()">
                                <option value="">Select Approved PO</option>
                                <option v-for="p in receivablePos" :key="p.id" :value="p.id">{{ p.po_number }} — {{ p.supplier?.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Received Date *</label><input v-model="grnForm.received_date" type="date" required /></div>
                        <div class="field"><label>Delivery Challan / Notes</label><input v-model="grnForm.notes" placeholder="Challan #, vehicle #, QC notes" /></div>
                    </div>

                    <div v-if="grnForm.items.length" class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin: 14px 0">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th class="number">PO Unit Cost</th>
                                    <th class="number">Remaining Qty</th>
                                    <th class="number" style="width: 150px">Receive Qty *</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in grnForm.items" :key="item.purchase_order_item_id">
                                    <td><strong>{{ item.product_name }}</strong><small v-if="item.sku">{{ item.sku }}</small></td>
                                    <td class="number">{{ money(item.unit_price_minor) }}</td>
                                    <td class="number">{{ item.remaining }}</td>
                                    <td><input v-model.number="item.received_qty" type="number" min="0" :max="item.remaining" step="0.001" required /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showGrnModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="saving || !grnForm.items.length">
                            {{ saving ? 'Posting...' : 'Post GRN to Inventory & GL' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 3: Verify Vendor Invoice (3-Way Match) -->
        <div v-if="showInvModal" class="modal-backdrop" @click.self="showInvModal = false">
            <div class="detail-modal" style="max-width: 860px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">3-Way Match &amp; PPV Engine</span><strong>Verify &amp; Post Vendor Invoice</strong></div>
                    <button type="button" class="icon-only secondary" @click="showInvModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="saveInv">
                    <div v-if="error" class="error">{{ error }}</div>
                    <div class="form-grid" style="grid-template-columns: repeat(4, minmax(0, 1fr))">
                        <div class="field" style="grid-column: span 2">
                            <label>Posted GRN *</label>
                            <select v-model="invForm.receiving_order_id" required @change="populateInvItems()">
                                <option value="">Select Posted GRN</option>
                                <option v-for="g in invoiceableGrns" :key="g.id" :value="g.id">{{ g.grn_number }} — {{ g.supplier?.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Supplier Bill # *</label><input v-model="invForm.supplier_invoice_number" required placeholder="SUP-9041" /></div>
                        <div class="field"><label>Invoice Date *</label><input v-model="invForm.invoice_date" type="date" required /></div>
                        <div class="field"><label>Due Date</label><input v-model="invForm.due_date" type="date" /></div>
                        <div class="field"><label>Input Tax (PKR)</label><input v-model.number="invForm.tax" type="number" min="0" step="0.01" /></div>
                        <div class="field" style="grid-column: span 2"><label>Verification Notes</label><input v-model="invForm.notes" placeholder="3-way verification remarks" /></div>
                    </div>

                    <div v-if="invForm.items.length" class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin: 14px 0">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th class="number">PO/GRN Cost</th>
                                    <th class="number">Uninvoiced</th>
                                    <th class="number" style="width: 120px">Invoice Qty</th>
                                    <th class="number" style="width: 145px">Billed Price *</th>
                                    <th class="number">Line PPV</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in invForm.items" :key="item.receiving_order_item_id">
                                    <td><strong>{{ item.product_name }}</strong></td>
                                    <td class="number">{{ money(item.po_unit_cost_minor) }}</td>
                                    <td class="number">{{ item.remaining }}</td>
                                    <td><input v-model.number="item.invoiced_qty" type="number" min="0" :max="item.remaining" step="0.001" required /></td>
                                    <td><input v-model="item.invoice_unit_price" type="number" min="0" step="0.01" required /></td>
                                    <td class="number">
                                        <strong>
                                            {{
                                                money(
                                                    Math.round(Number(item.invoiced_qty || 0) * Math.round(Number(item.invoice_unit_price || 0) * 100)) -
                                                        Math.round(Number(item.invoiced_qty || 0) * item.po_unit_cost_minor)
                                                )
                                            }}
                                        </strong>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div v-if="invForm.items.length" class="ep-salary-tiles" style="margin-bottom: 12px">
                        <div class="ep-sal-tile"><span>GRNI Cleared (DR)</span><strong>{{ money(invPreview.grni) }}</strong></div>
                        <div class="ep-sal-tile" :class="invPreview.variance === 0 ? 'green' : 'red'">
                            <span>Purchase Price Variance</span>
                            <strong>{{ invPreview.variance >= 0 ? '+' : '-' }}{{ money(Math.abs(invPreview.variance)) }}</strong>
                        </div>
                        <div class="ep-sal-tile indigo"><span>AP Control Credited (CR)</span><strong>{{ money(invPreview.grandTotal) }}</strong></div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showInvModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="saving || !invForm.items.length">
                            {{ saving ? 'Posting...' : 'Verify & Post to AP Ledger' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 4: Pay Vendor Invoice -->
        <div v-if="payingInv" class="modal-backdrop" @click.self="payingInv = null">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ payingInv.document_number }} · {{ payingInv.supplier?.name }}</span>
                        <strong>Record Vendor Payment (Due: {{ money(payingInv.due_minor) }})</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="payingInv = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitPay">
                    <div v-if="error" class="error">{{ error }}</div>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Payment Date *</label><input v-model="payForm.payment_date" type="date" required /></div>
                        <div class="field"><label>Amount (PKR) *</label><input v-model="payForm.amount" type="number" step="0.01" min="0.01" required /></div>
                        <div class="field">
                            <label>Payment Method *</label>
                            <select v-model="payForm.payment_method">
                                <option value="bank_transfer">Bank Transfer</option>
                                <option value="cash">Cash</option>
                                <option value="card">Card</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="field"><label>Reference #</label><input v-model="payForm.reference_number" placeholder="IBFT / Cheque #" /></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="payingInv = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="saving">{{ saving ? 'Posting...' : 'Post Payment to GL' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 5: 3-Way Match & Document Inspector -->
        <div v-if="inspecting" class="modal-backdrop" @click.self="inspecting = null">
            <div class="detail-modal" style="max-width: 780px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">3-Way Document Inspector</span>
                        <strong>
                            {{ inspecting.record.po_number || inspecting.record.grn_number || inspecting.record.document_number }} —
                            {{ inspecting.record.supplier?.name }}
                        </strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="inspecting = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <div class="hr-modal-body" style="display: grid; gap: 14px">
                    <div class="hr-detail-grid">
                        <div class="hr-info-item"><span>Status</span><strong>{{ inspecting.record.status }}</strong></div>
                        <div v-if="inspecting.record.gl_transaction" class="hr-info-item">
                            <span>GL Journal #</span>
                            <strong>{{ inspecting.record.gl_transaction.journal_number }}</strong>
                        </div>
                        <div v-if="inspecting.record.requisition" class="hr-info-item">
                            <span>Source PR</span>
                            <strong>{{ inspecting.record.requisition.requisition_number }}</strong>
                        </div>
                        <div v-if="inspecting.record.quotation" class="hr-info-item">
                            <span>Awarded Quote</span>
                            <strong>{{ inspecting.record.quotation.quotation_number }}</strong>
                        </div>
                        <div v-if="inspecting.record.purchase_order" class="hr-info-item">
                            <span>Linked PO</span>
                            <strong>{{ inspecting.record.purchase_order.po_number }}</strong>
                        </div>
                        <div v-if="inspecting.record.receiving_order" class="hr-info-item">
                            <span>Linked GRN</span>
                            <strong>{{ inspecting.record.receiving_order.grn_number }}</strong>
                        </div>
                    </div>

                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th class="number">Quantity</th>
                                    <th class="number">Unit Cost / Rate</th>
                                    <th class="number">Line Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in inspecting.record.items || []" :key="item.id">
                                    <td><strong>{{ item.product?.name || `#${item.product_id}` }}</strong><small>{{ item.product?.sku || '' }}</small></td>
                                    <td class="number">{{ item.ordered_qty ?? item.received_qty ?? item.invoiced_qty }}</td>
                                    <td class="number">{{ money(item.unit_price_minor ?? item.po_unit_cost_minor ?? item.invoice_unit_price_minor) }}</td>
                                    <td class="number"><strong>{{ money(item.line_total_minor ?? item.line_cost_minor) }}</strong></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="openDocPdf(inspecting.kind, inspecting.record.id)">
                            <AppIcon name="print" :size="14" /> Open Official PDF
                        </button>
                        <button type="button" class="hrd-btn-primary" @click="inspecting = null">Close</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
