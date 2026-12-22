<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Store Material Issuances &amp; Returns</h1>
        <p>Issue inventory from store to departments or employees with automatic expense GL posting and unused material restock returns.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="loadAll">Refresh</button>
        <button class="hr-btn hr-btn-primary" @click="openIssueModal">+ Issue Store Material</button>
      </div>
    </div>

    <div v-if="notice" class="hr-alert hr-alert-ok">{{ notice }}</div>
    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 4 KPI Cards -->
    <div class="hr-kpi-grid">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Active Issuances</span>
        <strong class="hr-kpi-val">{{ kpis.total_issuances }}</strong>
        <span class="hr-kpi-sub">Store gate passes issued</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Gross Material Issued</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.total_issued_minor) }}</strong>
        <span class="hr-kpi-sub">DR Operating Exp / CR Inventory</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Returned to Store</span>
        <strong class="hr-kpi-val" style="color: #059669;">{{ fmtMoney(kpis.total_returned_minor) }}</strong>
        <span class="hr-kpi-sub">Restocked unused items</span>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Net Store Consumption</span>
        <strong class="hr-kpi-val">{{ fmtMoney(kpis.net_consumption_minor) }}</strong>
        <span class="hr-kpi-sub">Net departmental expense</span>
      </div>
    </div>

    <!-- Tabs -->
    <div class="hr-tabs" style="margin-bottom: 14px;">
      <button :class="['hr-tab', activeTab === 'issuances' && 'active']" @click="setTab('issuances')">
        Material Issuances ({{ issuances.length }})
      </button>
      <button :class="['hr-tab', activeTab === 'returns' && 'active']" @click="setTab('returns')">
        Issuance Returns Ledger ({{ issuanceReturns.length }})
      </button>
    </div>

    <!-- Filters -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">
        <div v-if="activeTab === 'issuances'">
          <label>Department</label>
          <select v-model="filters.department_id" @change="loadIssuances">
            <option value="">All Departments</option>
            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
          </select>
        </div>
        <div v-if="activeTab === 'issuances'">
          <label>Status</label>
          <select v-model="filters.status" @change="loadIssuances">
            <option value="">All Statuses</option>
            <option value="POSTED">Posted</option>
            <option value="PARTIALLY_RETURNED">Partially Returned</option>
            <option value="RETURNED">Fully Returned</option>
            <option value="REVERSED">Reversed</option>
          </select>
        </div>
        <div>
          <label>Search</label>
          <input v-model="filters.search" type="text" placeholder="Issuance #, return #, purpose..." @keyup.enter="loadAll" />
        </div>
      </div>
    </div>

    <!-- Material Issuances Table -->
    <div v-if="activeTab === 'issuances'" class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Issuance #</th>
              <th>Date</th>
              <th>Department / Recipient</th>
              <th>Purpose &amp; Ref</th>
              <th style="text-align: right;">Issued Value</th>
              <th style="text-align: right;">Returned</th>
              <th>GL Voucher</th>
              <th>Status</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="9" style="text-align: center; padding: 28px;">Loading material issuances...</td>
            </tr>
            <tr v-else-if="!issuances.length">
              <td colspan="9" style="text-align: center; padding: 28px; color: var(--hr-muted);">
                No store material issuances recorded yet.
              </td>
            </tr>
            <tr v-for="m in issuancesPager.pagedItems.value" :key="m.id">
              <td><strong>{{ m.issuance_number }}</strong></td>
              <td>{{ fmtDate(m.issuance_date) }}</td>
              <td>
                <div><strong>{{ m.department?.name || 'General' }}</strong></div>
                <div style="font-size: 12px; color: var(--hr-muted);">
                  {{ m.employee ? `${m.employee.name} (${m.employee.employee_code})` : 'Store Receiver' }}
                </div>
              </td>
              <td>
                <div>{{ m.purpose }}</div>
                <div v-if="m.requisition || m.reference_no" style="font-size: 12px; color: var(--hr-muted);">
                  {{ m.requisition?.requisition_number || m.reference_no }}
                </div>
              </td>
              <td style="text-align: right;"><strong>{{ fmtMoney(m.total_cost_minor) }}</strong></td>
              <td style="text-align: right; color: #059669;">{{ fmtMoney(m.returned_cost_minor) }}</td>
              <td>{{ m.gl_transaction?.journal_number || '-' }}</td>
              <td>
                <span :class="statusClass(m.status)">{{ m.status.replace('_', ' ') }}</span>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="inspectIssuance = m">View</button>
                <button class="hr-btn hr-btn-secondary hr-btn-sm" style="margin-left: 4px;" @click="downloadIssuancePdf(m)">Gate Pass</button>
                <button
                  v-if="m.status === 'POSTED' || m.status === 'PARTIALLY_RETURNED'"
                  class="hr-btn hr-btn-primary hr-btn-sm"
                  style="margin-left: 4px;"
                  @click="openReturnModal(m)"
                >
                  Return
                </button>
                <button
                  v-if="m.status === 'POSTED' && (!m.returns || !m.returns.some((x) => x.status === 'POSTED'))"
                  class="hr-btn hr-btn-danger hr-btn-sm"
                  style="margin-left: 4px;"
                  @click="openReverseModal(m)"
                >
                  Reverse
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="issuancesPager.page.value" :last-page="issuancesPager.lastPage.value" :total="issuancesPager.total.value" :per-page="issuancesPager.perPage.value" :loading="loading" @page-change="issuancesPager.setPage" @per-page-change="issuancesPager.setPerPage" />
    </div>

    <!-- Issuance Returns Table -->
    <div v-else class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Return #</th>
              <th>Date</th>
              <th>Linked Issuance</th>
              <th>Department / Staff</th>
              <th>Reason</th>
              <th style="text-align: right;">Restocked Value</th>
              <th>GL Voucher</th>
              <th style="text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!issuanceReturns.length">
              <td colspan="8" style="text-align: center; padding: 28px; color: var(--hr-muted);">
                No store material issuance returns recorded yet.
              </td>
            </tr>
            <tr v-for="ret in returnsPager.pagedItems.value" :key="ret.id">
              <td><strong>{{ ret.return_number }}</strong></td>
              <td>{{ fmtDate(ret.return_date) }}</td>
              <td>{{ ret.issuance?.issuance_number || '-' }}</td>
              <td>
                <div>{{ ret.issuance?.department?.name || 'General' }}</div>
                <div style="font-size: 12px; color: var(--hr-muted);">{{ ret.issuance?.employee?.name || '' }}</div>
              </td>
              <td>{{ ret.reason }}</td>
              <td style="text-align: right; color: #059669;"><strong>{{ fmtMoney(ret.total_cost_minor) }}</strong></td>
              <td>{{ ret.gl_transaction?.journal_number || '-' }}</td>
              <td style="text-align: right;">
                <button class="hr-btn hr-btn-secondary hr-btn-sm" @click="downloadReturnPdf(ret)">Return Slip PDF</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination :page="returnsPager.page.value" :last-page="returnsPager.lastPage.value" :total="returnsPager.total.value" :per-page="returnsPager.perPage.value" :loading="loading" @page-change="returnsPager.setPage" @per-page-change="returnsPager.setPerPage" />
    </div>

    <!-- New Material Issuance Modal -->
    <div v-if="showIssueModal" class="hr-modal-backdrop" @click.self="showIssueModal = false">
      <div class="hr-modal" style="max-width: 880px;">
        <div class="hr-modal-head">
          <h2>New Store Material Issuance</h2>
          <button class="hr-icon-btn" @click="showIssueModal = false">✕</button>
        </div>
        <form @submit.prevent="submitIssuance">
          <div class="hr-form-grid">
            <div>
              <label>Issuance Date *</label>
              <input v-model="issueForm.issuance_date" type="date" required />
            </div>
            <div>
              <label>Department</label>
              <select v-model="issueForm.department_id" @change="issueForm.employee_id = ''">
                <option value="">-- Select Department --</option>
                <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
              </select>
            </div>
            <div>
              <label>Recipient Employee</label>
              <select v-model="issueForm.employee_id">
                <option value="">-- Select Employee --</option>
                <option v-for="e in filteredEmployees" :key="e.id" :value="e.id">
                  {{ e.name }} ({{ e.employee_code }})
                </option>
              </select>
            </div>
            <div>
              <label>Linked Requisition (Optional)</label>
              <select v-model="issueForm.purchase_requisition_id" @change="prefillFromRequisition">
                <option value="">-- Direct Store Issue --</option>
                <option v-for="pr in approvedRequisitions" :key="pr.id" :value="pr.id">
                  {{ pr.requisition_number }} · {{ pr.department?.name || 'General' }}
                </option>
              </select>
            </div>
            <div>
              <label>Purpose / Consumption Reason *</label>
              <input v-model="issueForm.purpose" type="text" required placeholder="e.g., Office maintenance, Site B electrical work" />
            </div>
            <div>
              <label>Site / Project Ref #</label>
              <input v-model="issueForm.reference_no" type="text" placeholder="Optional project/cost-center code" />
            </div>
          </div>

          <div style="margin-top: 16px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
              <h3 style="margin: 0; font-size: 14px;">Items to Issue from Store</h3>
              <button type="button" class="hr-btn hr-btn-secondary hr-btn-sm" @click="addIssueLine">+ Add Item</button>
            </div>
            <div class="hr-table-wrap">
              <table class="hr-table">
                <thead>
                  <tr>
                    <th>Product (Available Stock)</th>
                    <th style="text-align: right; width: 130px;">Issue Qty</th>
                    <th style="text-align: right;">Avg Cost</th>
                    <th style="text-align: right;">Est. Value</th>
                    <th style="width: 60px;"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(line, idx) in issueForm.items" :key="idx">
                    <td>
                      <select v-model="line.product_id" required>
                        <option value="">-- Select Product --</option>
                        <option v-for="p in lookups.products" :key="p.id" :value="p.id">
                          {{ p.name }} ({{ p.sku }}) — Stock: {{ p.current_stock }} {{ p.unit }}
                        </option>
                      </select>
                    </td>
                    <td>
                      <input
                        v-model.number="line.issued_qty"
                        type="number"
                        step="0.001"
                        min="0.001"
                        required
                        style="text-align: right;"
                      />
                    </td>
                    <td style="text-align: right;">{{ fmtMoney(productUnitCostMinor(line.product_id)) }}</td>
                    <td style="text-align: right;">
                      <strong>{{ fmtMoney(Math.round((line.issued_qty || 0) * productUnitCostMinor(line.product_id))) }}</strong>
                    </td>
                    <td style="text-align: center;">
                      <button
                        v-if="issueForm.items.length > 1"
                        type="button"
                        class="hr-icon-btn"
                        @click="issueForm.items.splice(idx, 1)"
                      >
                        ✕
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div style="text-align: right; margin-top: 10px; font-size: 14px;">
              Total Issuance Cost: <strong>{{ fmtMoney(issueTotalMinor) }}</strong>
            </div>
          </div>

          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="showIssueModal = false">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving">
              {{ saving ? 'Issuing...' : 'Post Material Issuance & GL' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Record Material Issuance Return Modal -->
    <div v-if="returnTarget" class="hr-modal-backdrop" @click.self="returnTarget = null">
      <div class="hr-modal" style="max-width: 760px;">
        <div class="hr-modal-head">
          <h2>Return Material to Store · {{ returnTarget.issuance_number }}</h2>
          <button class="hr-icon-btn" @click="returnTarget = null">✕</button>
        </div>
        <form @submit.prevent="submitIssuanceReturn">
          <div class="hr-form-grid">
            <div>
              <label>Return Date *</label>
              <input v-model="returnForm.return_date" type="date" required />
            </div>
            <div>
              <label>Return Reason *</label>
              <input v-model="returnForm.reason" type="text" required placeholder="e.g., Surplus material returned after site job" />
            </div>
          </div>
          <div class="hr-table-wrap" style="margin-top: 14px;">
            <table class="hr-table">
              <thead>
                <tr>
                  <th>Material</th>
                  <th style="text-align: right;">Issued</th>
                  <th style="text-align: right;">Already Ret.</th>
                  <th style="text-align: right;">Remaining</th>
                  <th style="text-align: right; width: 130px;">Return Now</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(l, idx) in returnForm.items" :key="idx">
                  <td>{{ l.product_name }} ({{ l.sku }})</td>
                  <td style="text-align: right;">{{ l.issued_qty }}</td>
                  <td style="text-align: right;">{{ l.already_returned }}</td>
                  <td style="text-align: right;">{{ l.remaining }}</td>
                  <td>
                    <input
                      v-model.number="l.returned_qty"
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
            <button type="button" class="hr-btn hr-btn-secondary" @click="returnTarget = null">Cancel</button>
            <button type="submit" class="hr-btn hr-btn-primary" :disabled="saving">
              {{ saving ? 'Restocking...' : 'Post Material Return' }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- Inspector Modal -->
    <div v-if="inspectIssuance" class="hr-modal-backdrop" @click.self="inspectIssuance = null">
      <div class="hr-modal" style="max-width: 760px;">
        <div class="hr-modal-head">
          <h2>Material Issuance · {{ inspectIssuance.issuance_number }}</h2>
          <button class="hr-icon-btn" @click="inspectIssuance = null">✕</button>
        </div>
        <div class="hr-form-grid" style="margin-bottom: 14px;">
          <div><strong>Department:</strong> {{ inspectIssuance.department?.name || 'General' }}</div>
          <div><strong>Recipient:</strong> {{ inspectIssuance.employee?.name || 'Store Receiver' }}</div>
          <div><strong>Date:</strong> {{ fmtDate(inspectIssuance.issuance_date) }}</div>
          <div><strong>GL Voucher:</strong> {{ inspectIssuance.gl_transaction?.journal_number || '-' }}</div>
          <div><strong>Purpose:</strong> {{ inspectIssuance.purpose }}</div>
          <div><strong>Status:</strong> {{ inspectIssuance.status }}</div>
        </div>
        <div class="hr-table-wrap">
          <table class="hr-table">
            <thead>
              <tr>
                <th>Material</th>
                <th style="text-align: right;">Issued</th>
                <th style="text-align: right;">Returned</th>
                <th style="text-align: right;">Unit Cost</th>
                <th style="text-align: right;">Line Cost</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="i in inspectIssuance.items" :key="i.id">
                <td>{{ i.product?.name }} ({{ i.product?.sku }})</td>
                <td style="text-align: right;">{{ i.issued_qty }} {{ i.product?.unit }}</td>
                <td style="text-align: right;">{{ i.returned_qty }}</td>
                <td style="text-align: right;">{{ fmtMoney(i.unit_cost_minor) }}</td>
                <td style="text-align: right;"><strong>{{ fmtMoney(i.line_cost_minor) }}</strong></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="hr-modal-foot">
          <button class="hr-btn hr-btn-secondary" @click="downloadIssuancePdf(inspectIssuance)">Download Gate Pass PDF</button>
          <button class="hr-btn hr-btn-primary" @click="inspectIssuance = null">Close</button>
        </div>
      </div>
    </div>

    <!-- Reverse Modal -->
    <div v-if="reverseTarget" class="hr-modal-backdrop" @click.self="reverseTarget = null">
      <div class="hr-modal" style="max-width: 480px;">
        <div class="hr-modal-head">
          <h2>Reverse {{ reverseTarget.issuance_number }}</h2>
          <button class="hr-icon-btn" @click="reverseTarget = null">✕</button>
        </div>
        <form @submit.prevent="confirmReverse">
          <p style="margin-top: 0; color: var(--hr-muted);">
            This restores issued stock to store inventory and posts an immutable mirror GL reversal.
          </p>
          <label>Reversal Reason *</label>
          <input v-model="reverseReason" type="text" required minlength="3" placeholder="e.g., Issued against wrong department" />
          <div class="hr-modal-foot">
            <button type="button" class="hr-btn hr-btn-secondary" @click="reverseTarget = null">Cancel</button>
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
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '../../services/api';
import { localDateString } from '../../services/format';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const route = useRoute();
const router = useRouter();

const activeTab = ref(route.query.tab === 'returns' ? 'returns' : 'issuances');
const loading = ref(false);
const saving = ref(false);
const notice = ref('');
const error = ref('');

const issuances = ref([]);
const issuanceReturns = ref([]);
const issuancesPager = useClientPagination(issuances, 15);
const returnsPager = useClientPagination(issuanceReturns, 15);
const approvedRequisitions = ref([]);
const kpis = ref({ total_issuances: 0, total_issued_minor: 0, total_returned_minor: 0, net_consumption_minor: 0 });
const lookups = ref({ departments: [], employees: [], products: [] });
const filters = reactive({ department_id: '', status: '', search: '' });

const showIssueModal = ref(false);
const inspectIssuance = ref(null);
const returnTarget = ref(null);
const reverseTarget = ref(null);
const reverseReason = ref('');

const today = localDateString();
const issueForm = reactive({
  issuance_date: today,
  purchase_requisition_id: '',
  department_id: '',
  employee_id: '',
  purpose: '',
  reference_no: '',
  items: [{ product_id: '', issued_qty: 1 }],
});

const returnForm = reactive({
  return_date: today,
  reason: '',
  items: [],
});

watch(
  () => route.query.tab,
  (t) => {
    activeTab.value = t === 'returns' ? 'returns' : 'issuances';
  }
);

function setTab(tab) {
  activeTab.value = tab;
  router.replace({ query: tab === 'returns' ? { tab: 'returns' } : {} });
}

const filteredEmployees = computed(() => {
  const all = lookups.value.employees || [];
  if (!issueForm.department_id) return all;
  return all.filter((e) => String(e.department_id) === String(issueForm.department_id));
});

function productUnitCostMinor(productId) {
  const p = (lookups.value.products || []).find((x) => String(x.id) === String(productId));
  if (!p) return 0;
  const cost = Number(p.average_cost || p.purchase_price || 0);
  return Math.round(cost * 100);
}

const issueTotalMinor = computed(() =>
  issueForm.items.reduce((sum, l) => sum + Math.round(Number(l.issued_qty || 0) * productUnitCostMinor(l.product_id)), 0)
);

function fmtMoney(minor) {
  return 'PKR ' + (Number(minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function fmtDate(v) {
  if (!v) return '-';
  return String(v).slice(0, 10);
}

function statusClass(s) {
  if (s === 'POSTED') return 'hr-badge hr-badge-blue';
  if (s === 'PARTIALLY_RETURNED') return 'hr-badge hr-badge-amber';
  if (s === 'RETURNED') return 'hr-badge hr-badge-green';
  return 'hr-badge hr-badge-red';
}

async function loadIssuances() {
  loading.value = true;
  error.value = '';
  try {
    const [issRes, retRes] = await Promise.all([
      api.get('/procurement/issuances', { params: filters }),
      api.get('/procurement/issuance-returns', { params: { search: filters.search } }),
    ]);
    issuances.value = issRes.data?.data?.issuances || [];
    kpis.value = issRes.data?.data?.kpis || kpis.value;
    issuanceReturns.value = retRes.data?.data || [];
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load store material issuances.';
  } finally {
    loading.value = false;
  }
}

async function loadLookups() {
  const lRes = await api.get('/procurement/lookups');
  lookups.value = lRes.data?.data || { departments: [], employees: [], products: [] };
  approvedRequisitions.value = lookups.value.approved_requisitions || [];
}

async function loadAll() {
  await Promise.all([loadIssuances(), loadLookups()]);
}

function openIssueModal() {
  error.value = '';
  issueForm.issuance_date = today;
  issueForm.purchase_requisition_id = '';
  issueForm.department_id = '';
  issueForm.employee_id = '';
  issueForm.purpose = '';
  issueForm.reference_no = '';
  issueForm.items = [{ product_id: '', issued_qty: 1 }];
  showIssueModal.value = true;
}

function addIssueLine() {
  issueForm.items.push({ product_id: '', issued_qty: 1 });
}

function prefillFromRequisition() {
  const pr = approvedRequisitions.value.find((r) => String(r.id) === String(issueForm.purchase_requisition_id));
  if (!pr) return;
  if (pr.department_id) issueForm.department_id = pr.department_id;
  if (pr.requester_employee_id) issueForm.employee_id = pr.requester_employee_id;
  if (!issueForm.purpose && pr.justification) issueForm.purpose = pr.justification;
  const prodLines = (pr.items || []).filter((i) => i.product_id);
  if (prodLines.length) {
    issueForm.items = prodLines.map((i) => ({
      product_id: i.product_id,
      issued_qty: Number(i.requested_qty || 1),
    }));
  }
}

async function submitIssuance() {
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const payload = {
      issuance_date: issueForm.issuance_date,
      purchase_requisition_id: issueForm.purchase_requisition_id ? Number(issueForm.purchase_requisition_id) : null,
      department_id: issueForm.department_id ? Number(issueForm.department_id) : null,
      employee_id: issueForm.employee_id ? Number(issueForm.employee_id) : null,
      purpose: issueForm.purpose,
      reference_no: issueForm.reference_no || null,
      items: issueForm.items.map((i) => ({ product_id: Number(i.product_id), issued_qty: Number(i.issued_qty) })),
    };
    const res = await api.post('/procurement/issuances', payload);
    notice.value = res.data?.message || 'Material issuance posted.';
    showIssueModal.value = false;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to post material issuance.');
  } finally {
    saving.value = false;
  }
}

function openReturnModal(m) {
  returnTarget.value = m;
  returnForm.return_date = today;
  returnForm.reason = '';
  returnForm.items = (m.items || [])
    .map((i) => {
      const rem = Math.max(0, Number(i.issued_qty) - Number(i.returned_qty || 0));
      return {
        material_issuance_item_id: i.id,
        product_name: i.product?.name || `Product #${i.product_id}`,
        sku: i.product?.sku || '-',
        issued_qty: Number(i.issued_qty),
        already_returned: Number(i.returned_qty || 0),
        remaining: rem,
        returned_qty: 0,
      };
    })
    .filter((x) => x.remaining > 0);
}

async function submitIssuanceReturn() {
  const items = returnForm.items
    .filter((l) => Number(l.returned_qty) > 0)
    .map((l) => ({ material_issuance_item_id: l.material_issuance_item_id, returned_qty: Number(l.returned_qty) }));

  if (!items.length) {
    error.value = 'Enter a return quantity greater than zero for at least one line.';
    return;
  }

  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/procurement/issuances/${returnTarget.value.id}/return`, {
      return_date: returnForm.return_date,
      reason: returnForm.reason,
      items,
    });
    notice.value = res.data?.message || 'Material returned to store.';
    returnTarget.value = null;
    await loadAll();
  } catch (e) {
    const errs = e.response?.data?.errors;
    error.value = errs ? Object.values(errs).flat().join(' ') : (e.response?.data?.message || 'Failed to record return.');
  } finally {
    saving.value = false;
  }
}

function openReverseModal(m) {
  reverseTarget.value = m;
  reverseReason.value = '';
}

async function confirmReverse() {
  saving.value = true;
  error.value = '';
  notice.value = '';
  try {
    const res = await api.post(`/procurement/issuances/${reverseTarget.value.id}/reverse`, {
      reason: reverseReason.value,
    });
    notice.value = res.data?.message || 'Material issuance reversed.';
    reverseTarget.value = null;
    await loadAll();
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to reverse material issuance.';
  } finally {
    saving.value = false;
  }
}

async function downloadIssuancePdf(m) {
  try {
    const res = await api.get(`/procurement/issuances/${m.id}/pdf`, { responseType: 'blob' });
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
    window.open(url, '_blank');
  } catch {
    error.value = 'Failed to generate Gate Pass PDF.';
  }
}

async function downloadReturnPdf(ret) {
  try {
    const res = await api.get(`/procurement/issuance-returns/${ret.id}/pdf`, { responseType: 'blob' });
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
    window.open(url, '_blank');
  } catch {
    error.value = 'Failed to generate Material Return Slip PDF.';
  }
}

onMounted(loadAll);
</script>
