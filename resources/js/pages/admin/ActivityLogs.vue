<template>
  <div class="hr-page">
    <div class="hr-header">
      <div>
        <h1>Enterprise Activity &amp; Audit Logs</h1>
        <p>Unified chronological audit trail across General Ledger journals, Procurement, Sales, HRMS/Payroll, and Administrative governance actions.</p>
      </div>
      <div class="hr-actions">
        <button class="hr-btn hr-btn-secondary" @click="load">Refresh</button>
        <button class="hr-btn hr-btn-primary" @click="exportCsv">Export CSV</button>
      </div>
    </div>

    <div v-if="error" class="hr-alert hr-alert-err">{{ error }}</div>

    <!-- 4 Summary KPIs -->
    <div class="hr-kpi-grid" style="margin-bottom: 16px;">
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Audited Events</span>
        <strong class="hr-kpi-val">{{ summary.total_events }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Accounting &amp; GL</span>
        <strong class="hr-kpi-val">{{ summary.accounting_events }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Procurement &amp; Store</span>
        <strong class="hr-kpi-val">{{ summary.procurement_events }}</strong>
      </div>
      <div class="hr-kpi-card">
        <span class="hr-kpi-label">Sales &amp; HRMS</span>
        <strong class="hr-kpi-val">{{ (summary.sales_events || 0) + (summary.hrms_events || 0) }}</strong>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="hr-card" style="margin-bottom: 16px;">
      <div class="hr-form-grid" style="grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); align-items: end;">
        <div>
          <label>Module</label>
          <select v-model="filters.module" @change="load">
            <option value="">All Modules</option>
            <option value="ACCOUNTING">Accounting &amp; GL</option>
            <option value="PROCUREMENT">Procurement &amp; Store</option>
            <option value="SALES">Sales &amp; Receivables</option>
            <option value="HRMS">HRMS &amp; Payroll</option>
            <option value="ADMIN">Administration</option>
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
          <input v-model="filters.search" type="text" placeholder="Ref #, action, narration..." @keyup.enter="load" />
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
              <th>Reference</th>
              <th>Description</th>
              <th>Actor</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="6" style="text-align: center; padding: 28px;">Loading activity logs...</td>
            </tr>
            <tr v-else-if="!events.length">
              <td colspan="6" style="text-align: center; padding: 28px; color: var(--hr-muted);">No matching audit events found.</td>
            </tr>
            <tr v-for="(ev, idx) in events" :key="idx">
              <td style="white-space: nowrap; font-size: 12.5px;">{{ ev.timestamp }}</td>
              <td><span :class="badgeFor(ev.module)">{{ ev.module }}</span></td>
              <td><strong>{{ ev.action }}</strong></td>
              <td>{{ ev.reference }}</td>
              <td>{{ ev.description }}</td>
              <td>{{ ev.actor }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import api from '../../services/api';

const loading = ref(false);
const error = ref('');
const events = ref([]);
const users = ref([]);
const summary = ref({ total_events: 0, accounting_events: 0, procurement_events: 0, sales_events: 0, hrms_events: 0 });
const filters = reactive({ module: '', user_id: '', date_from: '', date_to: '', search: '' });

function badgeFor(mod) {
  if (mod === 'ACCOUNTING') return 'hr-badge hr-badge-blue';
  if (mod === 'PROCUREMENT') return 'hr-badge hr-badge-amber';
  if (mod === 'SALES') return 'hr-badge hr-badge-green';
  if (mod === 'HRMS') return 'hr-badge hr-badge-blue';
  return 'hr-badge hr-badge-red';
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const res = await api.get('/activity-logs', { params: filters });
    const d = res.data?.data || {};
    events.value = d.events || [];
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
