<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Enterprise Activity &amp; Audit Logs</h1>
        <p>Immutable chronological audit trail automatically capturing every create, update, delete, approval, export, sign-in, and General Ledger event across the ERP.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="load">Refresh</button>
        <button class="hr-btn hr-btn-primary" @click="exportCsv">Export CSV</button>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 5 Summary KPIs -->
    <div class="hr-kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); margin-bottom: 16px;">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Audited Events</span>
        <strong class="hr-kpi-val">{{ summary.total_events || 0 }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Accounting &amp; GL</span>
        <strong class="hr-kpi-val">{{ summary.accounting_events || 0 }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Procurement &amp; Sales</span>
        <strong class="hr-kpi-val">{{ (summary.procurement_events || 0) + (summary.sales_events || 0) }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">HRMS &amp; Payroll</span>
        <strong class="hr-kpi-val">{{ summary.hrms_events || 0 }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Failed / Blocked</span>
        <strong class="hr-kpi-val" :style="{ color: (summary.failed_events || 0) > 0 ? '#dc2626' : '' }">{{ summary.failed_events || 0 }}</strong>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); align-items: end;">
        <div>
          <label>Module</label>
          <select v-model="filters.module" @change="load">
            <option value="">All Modules</option>
            <option value="HRMS">HRMS</option>
            <option value="PAYROLL">Payroll</option>
            <option value="PROCUREMENT">Procurement &amp; Store</option>
            <option value="SALES">Sales &amp; Receivables</option>
            <option value="ACCOUNTING">Accounting &amp; GL</option>
            <option value="ADMIN">Administration</option>
            <option value="AUTH">Authentication</option>
          </select>
        </div>
        <div>
          <label>Outcome</label>
          <select v-model="filters.outcome" @change="load">
            <option value="">All Outcomes</option>
            <option value="SUCCESS">Success Only</option>
            <option value="FAILED">Failed / Blocked</option>
          </select>
        </div>
        <div>
          <label>User / Actor</label>
          <select v-model="filters.user_id" @change="load">
            <option value="">All Users</option>
            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
          </select>
        </div>
        <div>
          <label>Date From</label>
          <input v-model="filters.date_from" type="date" @change="load" />
        </div>
        <div>
          <label>Date To</label>
          <input v-model="filters.date_to" type="date" @change="load" />
        </div>
        <div>
          <label>Search</label>
          <input v-model="filters.search" type="text" placeholder="Ref #, action, IP, path..." @keyup.enter="load" />
        </div>
      </div>
    </div>

    <!-- Audit Table -->
    <div class="hr-card">
      <div class="hr-table-wrap">
        <table class="hr-table">
          <thead>
            <tr>
              <th>Timestamp</th>
              <th>Module</th>
              <th>Action</th>
              <th>Status</th>
              <th>Reference</th>
              <th>Description</th>
              <th>Actor &amp; IP</th>
              <th style="text-align: right;">Inspect</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="8" style="text-align: center; padding: 28px;">Loading activity logs...</td>
            </tr>
            <tr v-else-if="!events.length">
              <td colspan="8" style="text-align: center; padding: 28px; color: var(--hr-muted);">No matching audit events found.</td>
            </tr>
            <tr v-for="(ev, idx) in eventsPager.pagedItems.value" :key="ev.id || idx">
              <td style="white-space: nowrap; font-size: 12.5px;">{{ ev.timestamp }}</td>
              <td style="white-space: nowrap;"><span :class="badgeFor(ev.module)">{{ ev.module }}</span></td>
              <td style="min-width: 190px; white-space: normal;">
                <strong style="font-size: 12.5px; word-break: break-word;">{{ ev.action }}</strong>
                <div v-if="ev.http_method" style="font-size: 11.5px; color: var(--hr-muted); word-break: break-all;">{{ ev.http_method }} {{ ev.path }}</div>
              </td>
              <td style="white-space: nowrap;">
                <span :class="ev.outcome === 'FAILED' ? 'hr-badge hr-badge-red' : 'hr-badge hr-badge-green'">
                  {{ ev.outcome === 'FAILED' ? (ev.status_code || 'FAILED') : (ev.status_code || 'OK') }}
                </span>
              </td>
              <td style="white-space: nowrap; font-size: 12.5px;">{{ ev.reference }}</td>
              <td style="min-width: 260px; max-width: 420px; white-space: normal; line-height: 1.45;">{{ ev.description }}</td>
              <td style="white-space: nowrap; min-width: 110px;">
                <div><strong>{{ ev.actor }}</strong></div>
                <div style="font-size: 11.5px; color: var(--hr-muted);">{{ ev.ip_address || '-' }}</div>
              </td>
              <td style="text-align: right; white-space: nowrap;">
                <button
                  v-if="ev.metadata"
                  type="button"
                  class="hr-btn hr-btn-secondary"
                  style="padding: 4px 9px; font-size: 12px;"
                  @click="inspectedEvent = ev"
                >
                  Details
                </button>
                <span v-else style="font-size: 12px; color: var(--hr-muted);">{{ ev.source }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <DataPagination
        :page="eventsPager.page.value"
        :last-page="eventsPager.lastPage.value"
        :total="eventsPager.total.value"
        :per-page="eventsPager.perPage.value"
        :loading="loading"
        @page-change="eventsPager.setPage"
        @per-page-change="eventsPager.setPerPage"
      />
    </div>

    <!-- Audit Detail / Payload Inspector Modal -->
    <div v-if="inspectedEvent" class="modal-backdrop" @click.self="inspectedEvent = null">
      <div class="detail-modal" style="max-width: 680px;">
        <div class="modal-toolbar">
          <div>
            <span class="eyebrow">Immutable Audit Record · {{ inspectedEvent.module }}</span>
            <strong>{{ inspectedEvent.action }}</strong>
          </div>
          <button type="button" class="secondary" @click="inspectedEvent = null">Close</button>
        </div>
        <div class="hr-modal-body" style="display: flex; flex-direction: column; gap: 12px;">
          <div class="hr-form-grid" style="grid-template-columns: 1fr 1fr; gap: 10px;">
            <div><strong>Timestamp:</strong> {{ inspectedEvent.timestamp }}</div>
            <div><strong>Actor:</strong> {{ inspectedEvent.actor }} (IP: {{ inspectedEvent.ip_address }})</div>
            <div><strong>Endpoint:</strong> {{ inspectedEvent.http_method || '-' }} {{ inspectedEvent.path || '-' }}</div>
            <div><strong>Outcome:</strong> {{ inspectedEvent.outcome }} (HTTP {{ inspectedEvent.status_code || '200' }})</div>
            <div v-if="inspectedEvent.subject_type"><strong>Subject:</strong> {{ inspectedEvent.subject_type }} #{{ inspectedEvent.subject_id || '-' }} ({{ inspectedEvent.reference }})</div>
            <div v-if="inspectedEvent.metadata?.duration_ms !== undefined"><strong>Duration:</strong> {{ inspectedEvent.metadata.duration_ms }} ms</div>
          </div>
          <div>
            <strong>Description:</strong>
            <div style="margin-top: 4px; padding: 10px 12px; border-radius: 8px; background: var(--hr-surface-alt); border: 1px solid var(--hr-border);">
              {{ inspectedEvent.description }}
            </div>
          </div>
          <div>
            <strong>Sanitized Request Metadata &amp; Payload:</strong>
            <pre style="margin-top: 6px; padding: 12px; border-radius: 8px; background: var(--hr-surface-alt); border: 1px solid var(--hr-border); overflow-x: auto; max-height: 280px; font-size: 12px;">{{ JSON.stringify(inspectedEvent.metadata, null, 2) }}</pre>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import api from '../../services/api';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const loading = ref(false);
const error = ref('');
const events = ref([]);
const eventsPager = useClientPagination(events, 20);
const users = ref([]);
const inspectedEvent = ref(null);
const summary = ref({ total_events: 0, accounting_events: 0, procurement_events: 0, sales_events: 0, hrms_events: 0, failed_events: 0 });
const filters = reactive({ module: '', outcome: '', user_id: '', date_from: '', date_to: '', search: '' });

function badgeFor(mod) {
  if (mod === 'ACCOUNTING') return 'hr-badge hr-badge-blue';
  if (mod === 'PROCUREMENT') return 'hr-badge hr-badge-amber';
  if (mod === 'SALES') return 'hr-badge hr-badge-green';
  if (mod === 'HRMS' || mod === 'PAYROLL') return 'hr-badge hr-badge-blue';
  if (mod === 'AUTH') return 'hr-badge hr-badge-amber';
  return 'hr-badge hr-badge-red';
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get('/activity-logs', { params: filters });
    const d = res.data?.data || {};
    events.value = d.events || [];
    eventsPager.reset();
    users.value = d.users || [];
    summary.value = d.summary || summary.value;
  } catch (e) {
    error.value = e.response?.data?.message || 'Failed to load activity logs.';
  } finally {
    loading.value = false;
  }
}

async function exportCsv() {
  try {
    const res = await api.get('/activity-logs/csv', { params: filters, responseType: 'blob' });
    const url = URL.createObjectURL(new Blob([res.data], { type: 'text/csv;charset=utf-8;' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'activity-audit-log.csv';
    a.click();
    URL.revokeObjectURL(url);
  } catch {
    error.value = 'Failed to export activity logs CSV.';
  }
}

onMounted(load);
</script>
