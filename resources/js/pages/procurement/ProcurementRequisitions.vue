<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const lookups = ref({
    departments: [],
    employees: [],
    products: [],
});
const summary = ref({
    total_count: 0,
    pending_count: 0,
    approved_count: 0,
    converted_count: 0,
    total_estimated_minor: 0,
});
const requisitions = ref([]);
const reqPager = useClientPagination(requisitions, 15);
const selectedMergeIds = ref([]);

const filters = reactive({
    department_id: '',
    requisition_type: '',
    priority: '',
    status: '',
    search: '',
});

const showModal = ref(false);
const editingId = ref(null);
const form = reactive({
    requisition_type: 'GOODS',
    department_id: '',
    requested_by_employee_id: '',
    requisition_date: localDateString(),
    required_by_date: '',
    priority: 'NORMAL',
    justification: '',
    submit_now: true,
    items: [{ product_id: '', item_description: '', unit_label: 'pc', requested_qty: 1, estimated_unit_price: 0, specs: '' }],
});

const rejectTarget = ref(null);
const rejectReason = ref('');

// Cascading: Department -> Requester Employee
const formEmployees = computed(() =>
    form.department_id
        ? lookups.value.employees.filter((e) => String(e.department_id) === String(form.department_id))
        : lookups.value.employees
);

watch(
    () => form.department_id,
    () => {
        if (form.requested_by_employee_id && !formEmployees.value.some((e) => String(e.id) === String(form.requested_by_employee_id))) {
            form.requested_by_employee_id = '';
        }
    }
);

const formEstimatedMinor = computed(() =>
    form.items.reduce((sum, i) => sum + Math.round(Number(i.requested_qty || 0) * Number(i.estimated_unit_price || 0) * 100), 0)
);

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const statusTone = (st) => {
    if (['APPROVED', 'CONVERTED'].includes(st)) return 'success';
    if (['SUBMITTED', 'HOD_APPROVED'].includes(st)) return 'info';
    if (st === 'DRAFT') return 'warning';
    if (st === 'MERGED') return 'neutral';
    return 'danger';
};

async function loadLookups() {
    try {
        const res = await api.get('/procurement/lookups');
        const d = res.data.data || {};
        lookups.value = {
            departments: d.departments || [],
            employees: d.employees || [],
            products: d.products || [],
        };
    } catch {
        // Non-blocking
    }
}

async function loadRequisitions() {
    loading.value = true;
    error.value = '';
    try {
        const params = {};
        for (const [k, v] of Object.entries(filters)) {
            if (v !== '' && v !== null) params[k] = v;
        }
        const res = await api.get('/procurement/requisitions', { params });
        summary.value = res.data.data?.summary || summary.value;
        requisitions.value = res.data.data?.data || [];
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load Purchase Requisitions.';
    } finally {
        loading.value = false;
    }
}

function resetFilters() {
    Object.assign(filters, { department_id: '', requisition_type: '', priority: '', status: '', search: '' });
    loadRequisitions();
}

function openCreateModal() {
    editingId.value = null;
    Object.assign(form, {
        requisition_type: 'GOODS',
        department_id: '',
        requested_by_employee_id: '',
        requisition_date: localDateString(),
        required_by_date: '',
        priority: 'NORMAL',
        justification: '',
        submit_now: true,
        items: [{ product_id: '', item_description: '', unit_label: 'pc', requested_qty: 1, estimated_unit_price: 0, specs: '' }],
    });
    showModal.value = true;
}

function onSelectProduct(row) {
    const p = lookups.value.products.find((x) => String(x.id) === String(row.product_id));
    if (p) {
        row.item_description = p.name;
        row.unit_label = p.unit || 'pc';
        row.estimated_unit_price = Number(p.purchase_price || 0);
    }
}

function addItemRow() {
    form.items.push({ product_id: '', item_description: '', unit_label: 'pc', requested_qty: 1, estimated_unit_price: 0, specs: '' });
}

async function submitForm() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = {
            requisition_type: form.requisition_type,
            department_id: form.department_id ? Number(form.department_id) : null,
            requested_by_employee_id: form.requested_by_employee_id ? Number(form.requested_by_employee_id) : null,
            requisition_date: form.requisition_date,
            required_by_date: form.required_by_date || null,
            priority: form.priority,
            justification: form.justification || null,
            submit_now: Boolean(form.submit_now),
            items: form.items.map((i) => ({
                product_id: i.product_id ? Number(i.product_id) : null,
                item_description: i.item_description,
                unit_label: i.unit_label || 'pc',
                requested_qty: Number(i.requested_qty || 0),
                estimated_unit_price: Number(i.estimated_unit_price || 0),
                specs: i.specs || null,
            })),
        };
        const res = editingId.value
            ? await api.put(`/procurement/requisitions/${editingId.value}`, payload)
            : await api.post('/procurement/requisitions', payload);
        success.value = res.data.message;
        showModal.value = false;
        await loadRequisitions();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save requisition.';
    } finally {
        busy.value = false;
    }
}

async function doTransition(pr, action) {
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/procurement/requisitions/${pr.id}/transition`, { action });
        success.value = res.data.message;
        await loadRequisitions();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to update requisition status.';
    } finally {
        busy.value = false;
    }
}

async function confirmReject() {
    if (!rejectTarget.value) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/procurement/requisitions/${rejectTarget.value.id}/transition`, {
            action: 'reject',
            reason: rejectReason.value,
        });
        success.value = res.data.message;
        rejectTarget.value = null;
        rejectReason.value = '';
        await loadRequisitions();
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to reject requisition.';
    } finally {
        busy.value = false;
    }
}

function toggleMergeSelection(id) {
    const idx = selectedMergeIds.value.indexOf(id);
    if (idx === -1) selectedMergeIds.value.push(id);
    else selectedMergeIds.value.splice(idx, 1);
}

async function mergeSelected() {
    if (selectedMergeIds.value.length < 2) return;
    if (!confirm(`Merge ${selectedMergeIds.value.length} approved requisitions into one consolidated requisition?`)) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await api.post('/procurement/requisitions/merge', {
            requisition_ids: selectedMergeIds.value,
        });
        success.value = res.data.message;
        selectedMergeIds.value = [];
        await loadRequisitions();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to merge requisitions.';
    } finally {
        busy.value = false;
    }
}

async function openPrPdf(pr) {
    try {
        const res = await api.get(`/procurement/requisitions/${pr.id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open Purchase Requisition PDF.';
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadRequisitions()]);
});
</script>

<template>
    <div class="hrms-page">
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="file" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Demand &amp; Purchase Requisitions</h1>
                    <p class="hrd-toolbar__sub">
                        Goods, Assets &amp; Services demands with HOD → Procurement approvals, multi-PR merging &amp; FPDF Requisition Slips
                    </p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <button
                    v-if="selectedMergeIds.length >= 2"
                    type="button"
                    class="hrd-btn-ghost"
                    :disabled="busy"
                    @click="mergeSelected"
                >
                    <AppIcon name="plus" :size="14" /> Merge {{ selectedMergeIds.length }} Selected PRs
                </button>
                <RouterLink to="/procurement/quotations" class="hrd-btn-ghost">
                    <AppIcon name="ledger" :size="14" /> Comparative Quotations
                </RouterLink>
                <button type="button" class="hrd-btn-primary" @click="openCreateModal">
                    <AppIcon name="plus" :size="14" /> New Requisition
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
                    <span class="hrd-kpi__label">Total Requisitions</span>
                    <span class="hrd-kpi__hint">{{ fmtMoney(summary.total_estimated_minor) }} est. budget</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--warning" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="alert" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.pending_count }}</span>
                    <span class="hrd-kpi__label">Pending Approval</span>
                    <span class="hrd-kpi__hint">Draft / Submitted / HOD queue</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--info" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="shield" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.approved_count }}</span>
                    <span class="hrd-kpi__label">Approved for Bidding</span>
                    <span class="hrd-kpi__hint">Ready for vendor quotes or merge</span>
                </div>
            </div>
            <div class="hrd-kpi hrd-kpi--success" style="cursor: default">
                <span class="hrd-kpi__icon"><AppIcon name="purchase" :size="19" /></span>
                <div class="hrd-kpi__meta">
                    <span class="hrd-kpi__value">{{ summary.converted_count }}</span>
                    <span class="hrd-kpi__label">Converted to PO</span>
                    <span class="hrd-kpi__hint">Awarded to winning vendors</span>
                </div>
            </div>
        </div>

        <!-- Filters -->
        <section class="hr-filter-card">
            <div class="hr-filter-head">
                <div class="hr-filter-head__title"><AppIcon name="search" :size="15" /> Filter Requisitions</div>
                <div style="display: flex; gap: 8px">
                    <button type="button" class="hrd-btn-ghost" style="padding: 6px 12px" @click="resetFilters">Reset</button>
                    <button type="button" class="hrd-btn-primary" style="padding: 6px 14px" @click="loadRequisitions">Apply</button>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr))">
                <div class="field">
                    <label>Department</label>
                    <select v-model="filters.department_id" @change="loadRequisitions">
                        <option value="">All Departments</option>
                        <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                </div>
                <div class="field">
                    <label>Category</label>
                    <select v-model="filters.requisition_type" @change="loadRequisitions">
                        <option value="">All Types</option>
                        <option value="GOODS">Goods / Inventory</option>
                        <option value="ASSETS">Fixed Assets</option>
                        <option value="SERVICES">Services / Works</option>
                    </select>
                </div>
                <div class="field">
                    <label>Priority</label>
                    <select v-model="filters.priority" @change="loadRequisitions">
                        <option value="">All Priorities</option>
                        <option value="NORMAL">Normal</option>
                        <option value="URGENT">Urgent</option>
                        <option value="CRITICAL">Critical</option>
                    </select>
                </div>
                <div class="field">
                    <label>Status</label>
                    <select v-model="filters.status" @change="loadRequisitions">
                        <option value="">All Statuses</option>
                        <option value="DRAFT">Draft</option>
                        <option value="SUBMITTED">Submitted</option>
                        <option value="HOD_APPROVED">HOD Approved</option>
                        <option value="APPROVED">Approved (RFQ Ready)</option>
                        <option value="CONVERTED">Converted to PO</option>
                        <option value="MERGED">Merged</option>
                        <option value="REJECTED">Rejected</option>
                    </select>
                </div>
                <div class="field">
                    <label>Search</label>
                    <input v-model="filters.search" placeholder="PR #, justification..." @keyup.enter="loadRequisitions" />
                </div>
            </div>
        </section>

        <!-- Requisitions Register -->
        <section class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Requisitions Register ({{ requisitions.length }})</h2>
                    <p class="hrd-card__sub">Check 2 or more APPROVED requisitions to merge them into one consolidated sourcing request</p>
                </div>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="dashboard-loading"><span class="spinner dark"></span><span>Loading requisitions...</span></div>
                <div v-else-if="!requisitions.length" class="empty-state">
                    <strong>No purchase requisitions found.</strong>
                    <span>Click "New Requisition" above to create a departmental purchase request.</span>
                </div>
                <div v-else class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th style="width: 36px"></th>
                                <th>PR #</th>
                                <th>Department &amp; Requester</th>
                                <th>Type &amp; Priority</th>
                                <th class="number">Lines / Est. Budget</th>
                                <th class="number">Quotes</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="pr in reqPager.pagedItems.value" :key="pr.id">
                                <td>
                                    <input
                                        v-if="pr.status === 'APPROVED'"
                                        type="checkbox"
                                        :checked="selectedMergeIds.includes(pr.id)"
                                        style="width: auto"
                                        title="Select for Merge"
                                        @change="toggleMergeSelection(pr.id)"
                                    />
                                </td>
                                <td>
                                    <strong>{{ pr.requisition_number }}</strong>
                                    <small>{{ fmtDate(pr.requisition_date) }} {{ pr.required_by_date ? `· Due ${fmtDate(pr.required_by_date)}` : '' }}</small>
                                </td>
                                <td>
                                    <strong>{{ pr.department?.name || 'General' }}</strong>
                                    <small>{{ pr.requester ? `${pr.requester.name} (${pr.requester.employee_code})` : pr.creator?.name || '—' }}</small>
                                </td>
                                <td>
                                    <span class="status info">{{ pr.requisition_type }}</span>
                                    <small style="margin-top: 3px">Priority: {{ pr.priority }}</small>
                                </td>
                                <td class="number">
                                    <strong>{{ fmtMoney(pr.estimated_total_minor) }}</strong>
                                    <small>{{ pr.items_count || pr.items?.length || 0 }} item(s)</small>
                                </td>
                                <td class="number">
                                    <strong>{{ pr.quotations_count || 0 }}</strong>
                                </td>
                                <td>
                                    <span class="status" :class="statusTone(pr.status)">{{ pr.status }}</span>
                                    <small v-if="pr.merged_into">→ {{ pr.merged_into.requisition_number }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openPrPdf(pr)">
                                            <AppIcon name="print" :size="13" /> PDF
                                        </button>
                                        <button
                                            v-if="pr.status === 'DRAFT'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px"
                                            @click="doTransition(pr, 'submit')"
                                        >
                                            Submit
                                        </button>
                                        <button
                                            v-if="pr.status === 'SUBMITTED'"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #0284c7"
                                            @click="doTransition(pr, 'hod_approve')"
                                        >
                                            HOD Approve
                                        </button>
                                        <button
                                            v-if="['DRAFT', 'SUBMITTED', 'HOD_APPROVED'].includes(pr.status)"
                                            type="button"
                                            class="hrd-btn-primary"
                                            style="padding: 5px 10px"
                                            @click="doTransition(pr, 'approve')"
                                        >
                                            Approve PR
                                        </button>
                                        <RouterLink
                                            v-if="pr.status === 'APPROVED'"
                                            :to="`/procurement/quotations?pr_id=${pr.id}`"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: var(--hr-primary)"
                                        >
                                            Quotes / L1 →
                                        </RouterLink>
                                        <button
                                            v-if="['DRAFT', 'SUBMITTED', 'HOD_APPROVED', 'APPROVED'].includes(pr.status)"
                                            type="button"
                                            class="hrd-btn-ghost"
                                            style="padding: 5px 10px; color: #dc2626"
                                            @click="rejectTarget = pr"
                                        >
                                            Reject
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="reqPager.page.value" :last-page="reqPager.lastPage.value" :total="reqPager.total.value" :per-page="reqPager.perPage.value" :loading="loading" @page-change="reqPager.setPage" @per-page-change="reqPager.setPerPage" />
            </div>
        </section>

        <!-- Modal: Create Requisition -->
        <div v-if="showModal" class="modal-backdrop" @click.self="showModal = false">
            <div class="detail-modal" style="max-width: 880px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Demand &amp; Requisition</span><strong>New Purchase Requisition</strong></div>
                    <button type="button" class="icon-only secondary" @click="showModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitForm">
                    <div class="form-grid" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                        <div class="field">
                            <label>Requisition Type *</label>
                            <select v-model="form.requisition_type" required>
                                <option value="GOODS">Goods / Inventory</option>
                                <option value="ASSETS">Fixed Assets / Equipment</option>
                                <option value="SERVICES">Services / Maintenance</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Department</label>
                            <select v-model="form.department_id">
                                <option value="">Select Department</option>
                                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Requester Employee</label>
                            <select v-model="form.requested_by_employee_id">
                                <option value="">Select Employee</option>
                                <option v-for="e in formEmployees" :key="e.id" :value="e.id">{{ e.employee_code }} — {{ e.name }}</option>
                            </select>
                        </div>

                        <div class="field"><label>Requisition Date *</label><input v-model="form.requisition_date" type="date" required /></div>
                        <div class="field"><label>Required By Date</label><input v-model="form.required_by_date" type="date" /></div>
                        <div class="field">
                            <label>Priority</label>
                            <select v-model="form.priority">
                                <option value="NORMAL">Normal</option>
                                <option value="URGENT">Urgent</option>
                                <option value="CRITICAL">Critical</option>
                            </select>
                        </div>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin: 14px 0 8px">
                        <strong style="font-size: 13.5px">Requested Line Items · Est. Total: {{ fmtMoney(formEstimatedMinor) }}</strong>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="addItemRow">
                            <AppIcon name="plus" :size="13" /> Add Item
                        </button>
                    </div>

                    <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 11px; margin-bottom: 12px">
                        <table>
                            <thead>
                                <tr>
                                    <th style="width: 24%">Catalog Product</th>
                                    <th style="width: 24%">Description *</th>
                                    <th style="width: 10%">Unit</th>
                                    <th style="width: 12%">Qty *</th>
                                    <th style="width: 14%">Est. Rate</th>
                                    <th style="width: 12%">Specs</th>
                                    <th style="width: 4%"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(row, idx) in form.items" :key="idx">
                                    <td>
                                        <select v-model="row.product_id" @change="onSelectProduct(row)">
                                            <option value="">Custom / Non-Catalog</option>
                                            <option v-for="p in lookups.products" :key="p.id" :value="p.id">{{ p.sku }} — {{ p.name }}</option>
                                        </select>
                                    </td>
                                    <td><input v-model="row.item_description" required placeholder="Item or service description" /></td>
                                    <td><input v-model="row.unit_label" placeholder="pc" /></td>
                                    <td><input v-model.number="row.requested_qty" type="number" step="0.001" min="0.001" required /></td>
                                    <td><input v-model.number="row.estimated_unit_price" type="number" step="0.01" min="0" /></td>
                                    <td><input v-model="row.specs" placeholder="Brand / grade" /></td>
                                    <td>
                                        <button
                                            v-if="form.items.length > 1"
                                            type="button"
                                            class="secondary icon-only danger-button"
                                            @click="form.items.splice(idx, 1)"
                                        >
                                            <AppIcon name="trash" :size="13" />
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="field" style="margin-bottom: 10px">
                        <label>Business Justification / Purpose</label>
                        <textarea v-model="form.justification" rows="2" placeholder="Explain operational need, project/department usage, or urgency..."></textarea>
                    </div>

                    <label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13.5px; font-weight: 600; cursor: pointer">
                        <input v-model="form.submit_now" type="checkbox" style="width: auto" />
                        Submit immediately for HOD &amp; Procurement approval
                    </label>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 14px">
                        <button type="button" class="hrd-btn-ghost" @click="showModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Saving...' : 'Save Requisition' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal: Reject Requisition -->
        <div v-if="rejectTarget" class="modal-backdrop" @click.self="rejectTarget = null">
            <div class="detail-modal" style="max-width: 480px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">{{ rejectTarget.requisition_number }}</span><strong>Reject Requisition</strong></div>
                    <button type="button" class="icon-only secondary" @click="rejectTarget = null"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="confirmReject">
                    <div class="field">
                        <label>Rejection Reason *</label>
                        <textarea v-model="rejectReason" rows="3" required placeholder="Budget exceeded / stock available in central store..."></textarea>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 12px">
                        <button type="button" class="hrd-btn-ghost" @click="rejectTarget = null">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Rejecting...' : 'Confirm Rejection' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
