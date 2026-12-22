<script setup>
import { onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';
import CloseSessionModal from '../../components/payroll/CloseSessionModal.vue';

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const sessions = ref([]);
const sessionsPager = useClientPagination(sessions, 12);
const activeSession = ref(null);
const closingSession = ref(null);
const closingDefaultOpenNext = ref(true);

const now = new Date();
const form = reactive({
    period_year: now.getFullYear(),
    period_month: now.getMonth() + 1,
    start_date: '',
    end_date: '',
    activate: true,
    notes: '',
});

const fmtDate = (d) =>
    d ? new Date(d).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : '—';
const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });
const statusClass = (st) => (st === 'OPEN' ? 'success' : st === 'LOCKED' ? 'warning' : 'neutral');

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/payroll/sessions');
        sessions.value = res.data.data?.sessions || [];
        activeSession.value = res.data.data?.active_session || null;
        const next = res.data.data?.suggested_next;
        if (next) {
            form.period_year = next.period_year;
            form.period_month = next.period_month;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load payroll sessions.';
    } finally {
        loading.value = false;
    }
}

async function createSession() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            period_year: Number(form.period_year),
            period_month: Number(form.period_month),
            activate: Boolean(form.activate),
            notes: form.notes || null,
        };
        if (form.start_date) payload.start_date = form.start_date;
        if (form.end_date) payload.end_date = form.end_date;

        const res = await api.post('/payroll/sessions', payload);
        notice.value = res.data.message;
        form.start_date = '';
        form.end_date = '';
        form.notes = '';
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || Object.values(e.response?.data?.errors || {}).flat().join(' ') || 'Unable to create session.';
    } finally {
        busy.value = false;
    }
}

async function action(url, body = {}) {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await api.post(url, body);
        notice.value = res.data.message;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Session action failed.';
    } finally {
        busy.value = false;
    }
}

function closeSession(s, openNext = true) {
    closingDefaultOpenNext.value = openNext;
    closingSession.value = s;
}

async function onCloseCompleted(resData) {
    notice.value = resData?.message || 'Payroll session updated.';
    await load();
}

onMounted(load);
</script>

<template>
    <div class="hrms-page">
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="calendar" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Payroll Processing Sessions</h1>
                    <p class="hrd-toolbar__sub">Control the active HR/Payroll working month, attendance cut-off window, session locking, and period closure</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/payroll" class="hrd-btn-primary"><AppIcon name="payment" :size="14" /> Open Salary Processing</RouterLink>
            </div>
        </div>

        <div v-if="notice" class="success-message">{{ notice }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <div class="hr-settings-grid">
            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h3 class="hrd-card__title">Active Session Governance</h3>
                        <p class="hrd-card__sub">Strictly one active payroll session per company at a time</p>
                    </div>
                </div>
                <div v-if="activeSession" class="hrd-card__body">
                    <div class="ep-sal-tile indigo" style="margin-bottom: 12px">
                        <span>Current Active Session</span>
                        <strong>{{ activeSession.name }} ({{ activeSession.code }})</strong>
                    </div>
                    <p style="margin: 0 0 14px; font-size: 13.5px; color: var(--hr-muted); line-height: 1.55">
                        All payroll runs, pay components, loans, salary advances, manual repayments, and salary revisions are recorded under
                        <strong>{{ activeSession.name }}</strong>. Close this session to open the next period.
                    </p>
                    <div style="display: grid; gap: 8px">
                        <button type="button" class="hrd-btn-primary" style="justify-content: center" :disabled="busy" @click="closeSession(activeSession, true)">
                            Close {{ activeSession.name }} &amp; Open Next Month
                        </button>
                        <button type="button" class="hrd-btn-ghost danger-button" style="justify-content: center" :disabled="busy" @click="closeSession(activeSession, false)">
                            Close {{ activeSession.name }} Only (Custom Next Period)
                        </button>
                    </div>
                </div>
                <form v-else class="hrd-card__body" @submit.prevent="createSession">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Year *</label><input v-model.number="form.period_year" type="number" min="2020" max="2050" required /></div>
                        <div class="field"><label>Month (1–12) *</label><input v-model.number="form.period_month" type="number" min="1" max="12" required /></div>
                        <div class="field"><label>Cut-Off Start</label><input v-model="form.start_date" type="date" /></div>
                        <div class="field"><label>Cut-Off End</label><input v-model="form.end_date" type="date" /></div>
                        <div class="field" style="grid-column: span 2"><label>Notes</label><input v-model="form.notes" placeholder="e.g. Monthly cycle or 26th–25th attendance cut-off" /></div>
                    </div>
                    <button type="submit" class="hrd-btn-primary" style="width: 100%; justify-content: center; margin-top: 14px" :disabled="busy">
                        <AppIcon name="plus" :size="14" /> Open Active Payroll Session
                    </button>
                </form>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h3 class="hrd-card__title">All Payroll Sessions ({{ sessions.length }})</h3>
                        <p class="hrd-card__sub">
                            Active working session: <strong>{{ activeSession?.name || 'None' }}</strong>
                        </p>
                    </div>
                    <button type="button" class="hrd-btn-ghost" @click="load">Refresh</button>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <div v-if="loading" class="table-loading">Loading sessions…</div>
                        <table>
                            <thead>
                                <tr>
                                    <th>Session</th>
                                    <th>Cut-Off Window</th>
                                    <th>Activity</th>
                                    <th class="number">Gross / Net</th>
                                    <th>Status</th>
                                    <th class="number">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="s in sessionsPager.pagedItems.value" :key="s.id">
                                    <td>
                                        <strong>{{ s.name }}</strong>
                                        <small>{{ s.code }} <span v-if="s.is_active" class="status info" style="margin-left: 4px">ACTIVE</span></small>
                                    </td>
                                    <td>{{ fmtDate(s.start_date) }} → {{ fmtDate(s.end_date) }}</td>
                                    <td>
                                        <strong>{{ s.payroll_runs_count || 0 }} run · {{ s.adjustments_count || 0 }} comp</strong>
                                        <small>{{ s.loans_count || 0 }} loans/adv · {{ s.repayments_count || 0 }} repayments · {{ s.salary_revisions_count || 0 }} revisions</small>
                                    </td>
                                    <td class="number">
                                        <strong>{{ fmtMoney(s.total_net_minor) }}</strong>
                                        <small>Gross {{ fmtMoney(s.total_gross_minor) }}</small>
                                    </td>
                                    <td>
                                        <span class="status" :class="statusClass(s.status)">{{ s.status }}</span>
                                        <small v-if="s.deduction_method">Ded: {{ s.deduction_method }}</small>
                                    </td>
                                    <td class="number">
                                        <div class="row-actions" style="justify-content: flex-end">
                                            <button v-if="s.status === 'OPEN'" type="button" class="hrd-btn-ghost" style="padding: 5px 9px" :disabled="busy" @click="action(`/payroll/sessions/${s.id}/lock`)">Lock</button>
                                            <button v-if="s.status === 'LOCKED'" type="button" class="hrd-btn-ghost" style="padding: 5px 9px" :disabled="busy" @click="action(`/payroll/sessions/${s.id}/unlock`)">Unlock</button>
                                            <button v-if="s.status !== 'CLOSED'" type="button" class="hrd-btn-primary" style="padding: 5px 9px" :disabled="busy" @click="closeSession(s, true)">Close &amp; Next</button>
                                            <button v-if="s.status !== 'CLOSED'" type="button" class="hrd-btn-ghost danger-button" style="padding: 5px 9px" :disabled="busy" @click="closeSession(s, false)">Close Only</button>
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!loading && !sessions.length">
                                    <td colspan="6" class="empty-state">No payroll sessions created yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <DataPagination :page="sessionsPager.page.value" :last-page="sessionsPager.lastPage.value" :total="sessionsPager.total.value" :per-page="sessionsPager.perPage.value" :loading="loading" @page-change="sessionsPager.setPage" @per-page-change="sessionsPager.setPerPage" />
                </div>
            </section>
        </div>

        <CloseSessionModal
            :session="closingSession"
            :default-open-next="closingDefaultOpenNext"
            @close="closingSession = null"
            @completed="onCloseCompleted"
        />
    </div>
</template>
