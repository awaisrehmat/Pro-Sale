<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import api from '../../services/api';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const route = useRoute();

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    suppliers: [],
    approved_requisitions: [],
});
const summary = ref({
    total_count: 0,
    open_count: 0,
    awarded_count: 0,
    awarded_value_minor: 0,
});
const quotations = ref([]);
const quotesPager = useClientPagination(quotations, 15);

// Side-by-side Comparative Matrix State
const selectedPrId = ref(route.query.pr_id ? String(route.query.pr_id) : '');
const comparative = ref(null);
const loadingComp = ref(false);

// Record Vendor Quotation Modal
const showQuoteModal = ref(false);
const quoteForm = reactive({
    purchase_requisition_id: '',
    supplier_id: '',
    supplier_quote_ref: '',
    quotation_date: localDateString(),
    valid_until: '',
    delivery_days: 7,
    payment_terms: 'Net 30 Days',
    tax: 0,
    discount: 0,
    notes: '',
    items: [],
});

// Award & Convert to PO Modal
const awardTarget = ref(null);
const awardForm = reactive({
    create_po: true,
    auto_approve_po: true,
    order_date: localDateString(),
    expected_date: '',
    notes: '',
});

const allSelectablePrs = computed(() => {
    const map = new Map();
    for (const pr of lookups.value.approved_requisitions) {
        map.set(pr.id, pr);
    }
    for (const q of quotations.value) {
        if (q.requisition && !map.has(q.requisition.id)) {
            map.set(q.requisition.id, q.requisition);
        }
    }
    return Array.from(map.values());
});

const quotePreviewTotalMinor = computed(() => {
    const sub = quoteForm.items.reduce((sum, i) => sum + Math.round(Number(i.quantity || 0) * Number(i.unit_price || 0) * 100), 0);
    const tax = Math.round(Number(quoteForm.tax || 0) * 100);
    const disc = Math.round(Number(quoteForm.discount || 0) * 100);
    return Math.max(0, sub + tax - disc);
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const statusTone = (st) => {
    if (st === 'AWARDED') return 'success';
    if (st === 'RECEIVED' || st === 'SHORTLISTED') return 'info';
    return 'danger';
};

async function loadLookups() {
    try {
        const res = await api.get('/procurement/lookups');
        const d = res.data.data || {};
        lookups.value = {
            suppliers: d.suppliers || [],
            approved_requisitions: d.approved_requisitions || [],
        };
    } catch {
        // Non-blocking
    }
}

async function loadQuotations() {
    loading.value = true;
    error.value = '';
    try {
        const params = selectedPrId.value ? { purchase_requisition_id: selectedPrId.value } : {};
        const res = await api.get('/procurement/quotations', { params });
        summary.value = res.data.data?.summary || summary.value;
        quotations.value = res.data.data?.data || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load vendor quotations.';
    } finally {
        loading.value = false;
    }
}

async function loadComparative() {
    if (!selectedPrId.value) {
        comparative.value = null;
        return;
    }
    loadingComp.value = true;
    try {
        const res = await api.get(`/procurement/requisitions/${selectedPrId.value}/comparative`);
        comparative.value = res.data.data;
    } catch {
        comparative.value = null;
    } finally {
        loadingComp.value = false;
    }
}

watch(selectedPrId, () => {
    loadQuotations();
    loadComparative();
});

function populateQuoteItemsFromPr(prId) {
    const pr = lookups.value.approved_requisitions.find((p) => String(p.id) === String(prId));
    if (!pr) {
        quoteForm.items = [];
        return;
    }
    quoteForm.items = (pr.items || []).map((i) => ({
        purchase_requisition_item_id: i.id,
        product_id: i.product_id || null,
        item_description: i.item_description,
        quantity: Number(i.requested_qty || 1),
        unit_price: Number(((i.estimated_unit_price_minor || 0) / 100).toFixed(2)),
        remarks: '',
    }));
}

function openQuoteModal() {
    const defaultPrId = selectedPrId.value || lookups.value.approved_requisitions[0]?.id || '';
    Object.assign(quoteForm, {
        purchase_requisition_id: defaultPrId,
        supplier_id: '',
        supplier_quote_ref: '',
        quotation_date: localDateString(),
        valid_until: '',
        delivery_days: 7,
        payment_terms: 'Net 30 Days',
        tax: 0,
        discount: 0,
        notes: '',
        items: [],
    });
    if (defaultPrId) populateQuoteItemsFromPr(defaultPrId);
    showQuoteModal.value = true;
}

async function submitQuotation() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/procurement/quotations', {
            ...quoteForm,
            purchase_requisition_id: Number(quoteForm.purchase_requisition_id),
            supplier_id: Number(quoteForm.supplier_id),
        });
        success.value = res.data.message;
        showQuoteModal.value = false;
        selectedPrId.value = String(quoteForm.purchase_requisition_id);
        await Promise.all([loadLookups(), loadQuotations(), loadComparative()]);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to record vendor quotation.';
    } finally {
        busy.value = false;
    }
}

function openAwardModal(q) {
    awardTarget.value = q;
    const hasCatalogItems = (q.items || []).some((i) => Boolean(i.product_id));
    Object.assign(awardForm, {
        create_po: hasCatalogItems,
        auto_approve_po: true,
        order_date: localDateString(),
        expected_date: '',
        notes: '',
    });
}

async function confirmAward() {
    if (!awardTarget.value) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post(`/procurement/quotations/${awardTarget.value.id}/award`, awardForm);
        success.value = res.data.message;
        awardTarget.value = null;
        await Promise.all([loadLookups(), loadQuotations(), loadComparative()]);
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to award quotation.';
    } finally {
        busy.value = false;
    }
}

async function openComparativePdf() {
    if (!selectedPrId.value) return;
    try {
        const res = await api.get(`/procurement/requisitions/${selectedPrId.value}/comparative/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to generate Comparative Statement PDF.';
    }
}

onMounted(async () => {
    await loadLookups();
    if (!selectedPrId.value && lookups.value.approved_requisitions.length) {
        selectedPrId.value = String(lookups.value.approved_requisitions[0].id);
    }
    await Promise.all([loadQuotations(), loadComparative()]);
});
</script>

<template>
    <div class="hrms-page">
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="ledger" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Vendor Quotations &amp; Comparative Statement (L1)</h1>
                    <p class="hrd-toolbar__sub">
                        Compare competing supplier bids side-by-side, highlight lowest L1 rates, print Comparative PDF &amp; convert winner to Purchase Order
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button v-if="selectedPrId && comparative?.quotations?.length" type="button" class="hrd-btn-ghost" @click="openComparativePdf">
                    <AppIcon name="print" :size="14" /> Comparative Statement PDF
                </button>
                <RouterLink to="/procurement" class="hrd-btn-ghost">
                    <AppIcon name="purchase" :size="14" /> Purchase Orders
                </RouterLink>
                <button type="button" class="hrd-btn-primary" @click="openQuoteModal">
                    <AppIcon name="plus" :size="14" /> Record Vendor Quote
                </button>
            </div>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- 4 KPI Cards -->
        <div class="hrd-kpis" style="grid-template-columns: repeat(auto-fit, minmax(215px, 1fr))">
            <div class="hrd-kpi hrd-kpi--primary" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="file" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.total_count }}</span>
                    <span class="hrd-kpi__label">Total Vendor Quotes</span>
                    <span class="hrd-kpi__hint">All competing bids received</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--warning" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="ledger" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.open_count }}</span>
                    <span class="hrd-kpi__label">Under Evaluation</span>
                    <span class="hrd-kpi__hint">Pending L1 award decision</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--success" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="award" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.awarded_count }}</span>
                    <span class="hrd-kpi__label">Awarded Quotations</span>
                    <span class="hrd-kpi__hint">Converted into Purchase Orders</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--indigo" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ fmtMoney(summary.awarded_value_minor) }}</span>
                    <span class="hrd-kpi__label">Total Awarded Value</span>
                    <span class="hrd-kpi__hint">Competitively sourced spend</span>
                </div>
            </div>
        </div>

        <!-- Requisition Selector for Side-by-Side Comparative Statement -->
        <section class="hr-filter-card">
            <div class="form-grid" style="grid-template-columns: 2fr auto; align-items: end">
                <div class="field">
                    <label>Select Purchase Requisition for Side-by-Side Comparative Matrix</label>
                    <select v-model="selectedPrId">
                        <option value="">All Quotations (No Matrix Selected)</option>
                        <option v-for="pr in allSelectablePrs" :key="pr.id" :value="String(pr.id)">
                            {{ pr.requisition_number }} — {{ pr.department?.name || 'General' }} ({{ pr.requisition_type }} · {{ pr.status }})
                        </option>
                    </select>
                </div>
                <div style="display: flex; gap: 8px">
                    <button v-if="selectedPrId" type="button" class="hrd-btn-ghost" @click="openComparativePdf">
                        <AppIcon name="print" :size="14" /> Print Comparative PDF
                    </button>
                    <button type="button" class="hrd-btn-primary" @click="openQuoteModal">
                        <AppIcon name="plus" :size="14" /> Add Supplier Quote
                    </button>
                </div>
            </div>
        </section>

        <!-- Side-by-Side Comparative Quotation Matrix -->
        <section v-if="selectedPrId && comparative" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">
                        Comparative Matrix — {{ comparative.requisition?.requisition_number }} ({{ comparative.quotations?.length || 0 }} Vendor Bids)
                    </h2>
                    <p class="hrd-card__sub">Lowest unit rate per line and lowest total bid (L1) are highlighted automatically in green</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loadingComp" class="dashboard-loading"><span class="spinner dark"></span><span>Building comparative matrix...</span></div>
                <div v-else-if="!comparative.quotations?.length" class="empty-state">
                    <strong>No vendor quotes attached to {{ comparative.requisition?.requisition_number }} yet.</strong>
                    <span>Click "Add Supplier Quote" above to enter 2 or more competing bids for L1 comparison.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Requested Item</th>
                                <th class="number">Qty</th>
                                <th v-for="q in comparative.quotations" :key="q.id" class="number">
                                    <div>
                                        <strong>{{ q.supplier?.name }}</strong>
                                        <span v-if="q.status === 'AWARDED'" class="status success" style="margin-left: 5px">AWARDED</span>
                                        <span v-else-if="q.is_lowest_bid" class="status success" style="margin-left: 5px">L1 LOWEST</span>
                                    </div>
                                    <small style="font-weight: 500">{{ q.quotation_number }} · {{ q.delivery_days }}d · {{ q.payment_terms }}</small>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in comparative.matrix_rows" :key="row.requisition_item_id">
                                <td>
                                    <strong>{{ row.item_description }}</strong>
                                    <small v-if="row.sku">SKU: {{ row.sku }}</small>
                                </td>
                                <td class="number">{{ row.requested_qty }} {{ row.unit_label }}</td>
                                <td
                                    v-for="q in comparative.quotations"
                                    :key="q.id"
                                    class="number"
                                    :style="row.quotes[q.id]?.is_lowest_line ? 'background: rgba(22, 163, 74, 0.08)' : ''"
                                >
                                    <template v-if="row.quotes[q.id]">
                                        <strong :style="row.quotes[q.id].is_lowest_line ? 'color: #16a34a' : ''">
                                            {{ fmtMoney(row.quotes[q.id].line_total_minor) }}
                                        </strong>
                                        <small>@ {{ fmtMoney(row.quotes[q.id].unit_price_minor) }} / {{ row.unit_label }}</small>
                                    </template>
                                    <span v-else style="color: var(--hr-muted)">Not Quoted</span>
                                </td>
                            </tr>
                            <tr style="background: var(--hr-surface-alt)">
                                <td colspan="2"><strong>GRAND TOTAL (Incl. Tax / Disc.)</strong></td>
                                <td v-for="q in comparative.quotations" :key="q.id" class="number">
                                    <strong style="font-size: 15px" :style="q.is_lowest_bid ? 'color: #16a34a' : ''">
                                        {{ fmtMoney(q.total_minor) }}
                                    </strong>
                                    <div style="margin-top: 6px">
                                        <button
                                            v-if="q.status !== 'AWARDED' && q.status !== 'REJECTED' && comparative.requisition?.status !== 'CONVERTED'"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 11px"
                                            @click="openAwardModal(q)"
                                        >
                                            <AppIcon name="award" :size="13" /> Award &amp; Create PO
                                        </button>
                                        <span v-else-if="q.awarded_purchase_order" class="status success">
                                            PO: {{ q.awarded_purchase_order.po_number }}
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- All Quotations Register -->
        <section class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Vendor Quotations Register ({{ quotations.length }})</h2>
                    <p class="hrd-card__sub">Complete log of recorded supplier quotations and resulting Purchase Orders</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading quotations...</span></div>
                <div v-else-if="!quotations.length" class="empty-state">No vendor quotations recorded yet.</div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Quote #</th>
                                <th>Requisition</th>
                                <th>Supplier</th>
                                <th>Delivery &amp; Terms</th>
                                <th class="number">Total Bid</th>
                                <th>Status</th>
                                <th class="number">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="q in quotesPager.pagedItems.value" :key="q.id">
                                <td><strong>{{ q.quotation_number }}</strong><small>{{ fmtDate(q.quotation_date) }}</small></td>
                                <td><strong>{{ q.requisition?.requisition_number }}</strong><small>{{ q.requisition?.department?.name || 'General' }}</small></td>
                                <td><strong>{{ q.supplier?.name }}</strong><small v-if="q.supplier_quote_ref">Ref: {{ q.supplier_quote_ref }}</small></td>
                                <td>{{ q.delivery_days }} days<small>{{ q.payment_terms || 'Standard' }}</small></td>
                                <td class="number">
                                    <strong>{{ fmtMoney(q.total_minor) }}</strong>
                                    <small v-if="q.is_lowest_bid" style="color: #16a34a; font-weight: 700">L1 Lowest Bid</small>
                                </td>
                                <td>
                                    <span class="status" :class="statusTone(q.status)">{{ q.status }}</span>
                                    <small v-if="q.awarded_purchase_order">{{ q.awarded_purchase_order.po_number }}</small>
                                </td>
                                <td class="number">
                                    <button
                                        v-if="q.status === 'RECEIVED' || q.status === 'SHORTLISTED'"
                                        type="button"
                                        class="hrd-btn-primary"
                                        style="padding: 5px 11px"
                                        @click="openAwardModal(q)"
                                    >
                                        Award → PO
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="quotesPager.page.value" :last-page="quotesPager.lastPage.value" :total="quotesPager.total.value" :per-page="quotesPager.perPage.value" :loading="loading" @page-change="quotesPager.setPage" @per-page-change="quotesPager.setPerPage" />
            </div>
        </section>

        <!-- Modal 1: Record Vendor Quotation -->
        <div v-if="showQuoteModal" class="modal-backdrop" @click.self="showQuoteModal = false">
            <div class="detail-modal" style="max-width: 840px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Competitive Bidding</span><strong>Record Supplier Quotation</strong></div>
                    <button type="button" class="icon-only secondary" @click="showQuoteModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitQuotation">
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Approved Requisition *</label>
                            <select v-model="quoteForm.purchase_requisition_id" required @change="populateQuoteItemsFromPr(quoteForm.purchase_requisition_id)">
                                <option value="">Select Approved PR</option>
                                <option v-for="pr in lookups.approved_requisitions" :key="pr.id" :value="pr.id">
                                    {{ pr.requisition_number }} — {{ pr.department?.name || 'General' }}
                                </option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Supplier *</label>
                            <select v-model="quoteForm.supplier_id" required>
                                <option value="">Select Supplier</option>
                                <option v-for="s in lookups.suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="field"><label>Vendor Quote Ref #</label><input v-model="quoteForm.supplier_quote_ref" placeholder="SUP-QTN-881" /></div>

                        <div class="field"><label>Quotation Date *</label><input v-model="quoteForm.quotation_date" type="date" required /></div>
                        <div class="field"><label>Delivery Lead (Days)</label><input v-model.number="quoteForm.delivery_days" type="number" min="0" /></div>
                        <div class="field"><label>Payment Terms</label><input v-model="quoteForm.payment_terms" placeholder="Net 30 Days" /></div>
                    </div>

                    <div v-if="quoteForm.items.length" class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin: 14px 0">
                        <table>
                            <thead>
                                <tr>
                                    <th>Requested Item</th>
                                    <th class="number" style="width: 100px">Qty</th>
                                    <th class="number" style="width: 150px">Quoted Unit Price *</th>
                                    <th class="number" style="width: 140px">Line Total</th>
                                    <th>Vendor Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(row, idx) in quoteForm.items" :key="idx">
                                    <td><strong>{{ row.item_description }}</strong></td>
                                    <td><input v-model.number="row.quantity" type="number" step="0.001" min="0.001" required /></td>
                                    <td><input v-model.number="row.unit_price" type="number" step="0.01" min="0" required /></td>
                                    <td class="number"><strong>{{ fmtMoney(Math.round(Number(row.quantity || 0) * Number(row.unit_price || 0) * 100)) }}</strong></td>
                                    <td><input v-model="row.remarks" placeholder="Warranty / brand" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="form-grid" style="grid-template-columns: 1fr 1fr 1.5fr">
                        <div class="field"><label>Tax (PKR)</label><input v-model.number="quoteForm.tax" type="number" step="0.01" min="0" /></div>
                        <div class="field"><label>Discount (PKR)</label><input v-model.number="quoteForm.discount" type="number" step="0.01" min="0" /></div>
                        <div class="field" style="display: flex; align-items: flex-end; justify-content: flex-end">
                            <span class="hrd-chip hrd-chip--primary" style="font-size: 14px; padding: 8px 14px">
                                Grand Total: <strong>{{ fmtMoney(quotePreviewTotalMinor) }}</strong>
                            </span>
                        </div>
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showQuoteModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy || !quoteForm.items.length">
                            {{ busy ? 'Saving Quote...' : 'Save Vendor Quotation' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal 2: Award Winning Quote & Convert to PO -->
        <div v-if="awardTarget" class="modal-backdrop" @click.self="awardTarget = null">
            <div class="detail-modal" style="max-width: 520px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">{{ awardTarget.quotation_number }} · {{ awardTarget.supplier?.name }}</span>
                        <strong>Award Quotation ({{ fmtMoney(awardTarget.total_minor) }})</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="awardTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="confirmAward">
                    <p style="margin: 0 0 12px; font-size: 13px; color: var(--hr-muted)">
                        Awarding this quotation automatically marks competing quotes on the requisition as <strong>REJECTED</strong> and converts the requisition to <strong>CONVERTED</strong>.
                    </p>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>PO Date *</label><input v-model="awardForm.order_date" type="date" required /></div>
                        <div class="field"><label>Expected Delivery</label><input v-model="awardForm.expected_date" type="date" /></div>
                    </div>
                    <div style="display: grid; gap: 8px; margin: 12px 0">
                        <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; cursor: pointer">
                            <input v-model="awardForm.create_po" type="checkbox" style="width: auto" />
                            Auto-Convert Winning Quote into Purchase Order (3-Way Match)
                        </label>
                        <label v-if="awardForm.create_po" style="display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; cursor: pointer">
                            <input v-model="awardForm.auto_approve_po" type="checkbox" style="width: auto" />
                            Auto-Approve generated Purchase Order immediately (ready for GRN)
                        </label>
                    </div>
                    <div class="field">
                        <label>Award Remarks</label>
                        <input v-model="awardForm.notes" placeholder="L1 lowest evaluated bid approved by procurement committee" />
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="awardTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Awarding...' : 'Confirm Award & Convert' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
