<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import api from '../../services/api';
import AppIcon from '../common/AppIcon.vue';
import CloseSessionModal from './CloseSessionModal.vue';

const props = defineProps({
    modelValue: { type: [Number, String, null], default: null },
    allowAll: { type: Boolean, default: true },
});

const emit = defineEmits(['update:modelValue', 'session-loaded', 'changed', 'active-changed']);

const sessions = ref([]);
const activeSession = ref(null);
const loading = ref(false);
const busy = ref(false);
const showManager = ref(false);
const closingSession = ref(null);
const closingDefaultOpenNext = ref(true);
const err = ref('');
const msg = ref('');

const now = new Date();
const createForm = reactive({
    period_year: now.getFullYear(),
    period_month: now.getMonth() + 1,
    start_date: '',
    end_date: '',
    activate: true,
    notes: '',
});

const selectedSession = computed(() =>
    sessions.value.find((s) => String(s.id) === String(props.modelValue)) || null
);

const fmtDate = (d) =>
    d ? new Date(d).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : '—';

const fmtShort = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 0 });

const statusClass = (st) =>
    st === 'OPEN' ? 'success' : st === 'LOCKED' ? 'warning' : 'neutral';

async function loadSessions(autoSelect = false) {
    loading.value = true;
    err.value = '';
    try {
        const res = await api.get('/payroll/sessions');
        sessions.value = res.data.data?.sessions || [];
        activeSession.value = res.data.data?.active_session || null;
        emit('active-changed', activeSession.value);

        const next = res.data.data?.suggested_next;
        if (next) {
            createForm.period_year = next.period_year;
            createForm.period_month = next.period_month;
        }

        if (autoSelect && !props.modelValue && activeSession.value) {
            emit('update:modelValue', activeSession.value.id);
            emit('session-loaded', activeSession.value);
        } else {
            emit('session-loaded', selectedSession.value || activeSession.value);
        }
    } catch (e) {
        err.value = e.response?.data?.message || 'Unable to load payroll sessions.';
    } finally {
        loading.value = false;
    }
}

function onSelectChange(event) {
    const val = event.target.value;
    const id = val ? Number(val) : null;
    emit('update:modelValue', id);
    const chosen = sessions.value.find((s) => s.id === id) || null;
    emit('changed', chosen);
}

async function createSession() {
    busy.value = true;
    err.value = '';
    msg.value = '';
    try {
        const payload = {
            period_year: Number(createForm.period_year),
            period_month: Number(createForm.period_month),
            activate: Boolean(createForm.activate),
            notes: createForm.notes || null,
        };
        if (createForm.start_date) payload.start_date = createForm.start_date;
        if (createForm.end_date) payload.end_date = createForm.end_date;

        const res = await api.post('/payroll/sessions', payload);
        msg.value = res.data.message;
        createForm.start_date = '';
        createForm.end_date = '';
        createForm.notes = '';
        await loadSessions(false);
        if (res.data.data?.is_active) {
            emit('update:modelValue', res.data.data.id);
            emit('changed', res.data.data);
        }
    } catch (e) {
        err.value = e.response?.data?.message || Object.values(e.response?.data?.errors || {}).flat().join(' ') || 'Unable to create session.';
    } finally {
        busy.value = false;
    }
}

async function runSessionAction(url, body = {}) {
    busy.value = true;
    err.value = '';
    msg.value = '';
    try {
        const res = await api.post(url, body);
        msg.value = res.data.message;
        await loadSessions(false);
        if (activeSession.value) {
            emit('update:modelValue', activeSession.value.id);
            emit('changed', activeSession.value);
        } else {
            emit('update:modelValue', null);
            emit('changed', null);
        }
    } catch (e) {
        err.value = e.response?.data?.message || 'Action failed.';
    } finally {
        busy.value = false;
    }
}

function confirmClose(s, openNext = true) {
    closingDefaultOpenNext.value = openNext;
    closingSession.value = s;
}

async function onCloseCompleted(resData) {
    msg.value = resData?.message || 'Payroll session updated.';
    await loadSessions(false);
    if (activeSession.value) {
        emit('update:modelValue', activeSession.value.id);
        emit('changed', activeSession.value);
    } else {
        emit('update:modelValue', null);
        emit('changed', null);
    }
}

watch(
    () => props.modelValue,
    () => {
        if (selectedSession.value) emit('session-loaded', selectedSession.value);
    }
);

onMounted(() => loadSessions(true));

defineExpose({ reload: () => loadSessions(false), openManager: () => (showManager.value = true) });
</script>

<template>
    <div class="ps-bar hrd-card" style="margin-bottom: 16px">
        <div class="ps-bar__inner">
            <div class="ps-bar__left">
                <span class="ps-bar__dot" :class="{ locked: selectedSession?.status === 'LOCKED', closed: selectedSession?.status === 'CLOSED' }"></span>
                <div>
                    <div class="ps-bar__title">
                        <span>Payroll Session:</span>
                        <strong>{{ selectedSession ? selectedSession.name : 'All Sessions (Fiscal Year)' }}</strong>
                        <span v-if="selectedSession" class="status" :class="statusClass(selectedSession.status)">{{ selectedSession.status }}</span>
                        <span v-if="selectedSession?.is_active" class="status info">ACTIVE WORKING</span>
                    </div>
                    <div class="ps-bar__meta">
                        <template v-if="selectedSession">
                            Code <strong>{{ selectedSession.code }}</strong> · Cut-off {{ fmtDate(selectedSession.start_date) }} → {{ fmtDate(selectedSession.end_date) }}
                            <template v-if="selectedSession.status !== 'OPEN'"> · Read-only for new entries</template>
                        </template>
                        <template v-else-if="activeSession">
                            Active working session is <strong>{{ activeSession.name }}</strong> ({{ fmtDate(activeSession.start_date) }} → {{ fmtDate(activeSession.end_date) }})
                        </template>
                        <template v-else>
                            No active payroll session open — click <strong>Manage Sessions</strong> to open the next period.
                        </template>
                    </div>
                </div>
            </div>

            <div class="ps-bar__right">
                <select class="ps-bar__select" :value="modelValue ?? ''" :disabled="loading" @change="onSelectChange">
                    <option v-if="allowAll" value="">All Sessions (Fiscal Year)</option>
                    <option v-for="s in sessions" :key="s.id" :value="s.id">
                        {{ s.name }} ({{ s.code }}) — {{ s.is_active ? 'ACTIVE' : s.status }}
                    </option>
                </select>
                <button type="button" class="hrd-btn-ghost" @click="showManager = true">
                    <AppIcon name="calendar" :size="14" /> Manage Sessions
                </button>
            </div>
        </div>
    </div>

    <!-- Payroll Sessions Manager Modal -->
    <div v-if="showManager" class="modal-backdrop" @click.self="showManager = false">
        <div class="detail-modal" style="width: min(920px, 100%)">
            <div class="modal-toolbar">
                <div>
                    <span class="eyebrow">Payroll Cycle Governance</span>
                    <strong>Payroll Processing Sessions</strong>
                </div>
                <button type="button" class="icon-only secondary" @click="showManager = false"><AppIcon name="close" :size="14" /></button>
            </div>

            <div class="hr-modal-body">
                <div v-if="msg" class="success-message">{{ msg }}</div>
                <div v-if="err" class="error">{{ err }}</div>

                <!-- One Active Session Rule Banner OR Open New Session Form -->
                <div v-if="activeSession" class="hr-form-section" style="border-left: 4px solid var(--hr-primary)">
                    <h3>One Active Session Rule</h3>
                    <p style="margin: 0; color: var(--hr-muted); font-size: 13.5px; line-height: 1.55">
                        <strong>{{ activeSession.name }} ({{ activeSession.code }})</strong> is currently the single active working payroll session
                        (<strong>{{ activeSession.status }}</strong>). Only one payroll session can be active at a time — close
                        <strong>{{ activeSession.name }}</strong> below to automatically roll over to the next month or open a custom period.
                    </p>
                </div>
                <form v-else class="hr-form-section" @submit.prevent="createSession">
                    <h3>Open New Active Payroll Session</h3>
                    <div class="form-grid">
                        <div class="field"><label>Year *</label><input v-model.number="createForm.period_year" type="number" min="2020" max="2050" required /></div>
                        <div class="field"><label>Month (1–12) *</label><input v-model.number="createForm.period_month" type="number" min="1" max="12" required /></div>
                        <div class="field"><label>Cut-off Start (optional)</label><input v-model="createForm.start_date" type="date" /></div>
                        <div class="field"><label>Cut-off End (optional)</label><input v-model="createForm.end_date" type="date" /></div>
                        <div class="field" style="grid-column: span 2"><label>Notes</label><input v-model="createForm.notes" placeholder="e.g. Standard monthly cycle or 26th–25th attendance cut-off" /></div>
                    </div>
                    <div style="display: flex; justify-content: flex-end; margin-top: 12px">
                        <button type="submit" class="hrd-btn-primary" :disabled="busy"><AppIcon name="plus" :size="14" /> Open Active Session</button>
                    </div>
                </form>

                <!-- Sessions Ledger Table -->
                <div class="table-wrap" style="border: 1px solid var(--hr-border); border-radius: 10px">
                    <table>
                        <thead>
                            <tr>
                                <th>Session</th>
                                <th>Attendance Cut-Off</th>
                                <th>Records Linked</th>
                                <th class="number">Net Payroll</th>
                                <th>Status</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="s in sessions" :key="s.id">
                                <td>
                                    <strong>{{ s.name }}</strong>
                                    <small>{{ s.code }} <template v-if="s.is_active">· ACTIVE</template></small>
                                </td>
                                <td>{{ fmtDate(s.start_date) }} → {{ fmtDate(s.end_date) }}</td>
                                <td>
                                    <strong>{{ s.payroll_runs_count || 0 }} run(s) · {{ s.adjustments_count || 0 }} comp</strong>
                                    <small>{{ s.loans_count || 0 }} loans/adv · {{ s.salary_revisions_count || 0 }} revisions</small>
                                </td>
                                <td class="number"><strong>{{ fmtShort(s.total_net_minor) }}</strong></td>
                                <td>
                                    <span class="status" :class="statusClass(s.status)">{{ s.status }}</span>
                                    <small v-if="s.deduction_method">Ded: {{ s.deduction_method }}</small>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button v-if="s.status === 'OPEN'" type="button" class="hrd-btn-ghost" style="padding: 5px 9px" :disabled="busy" @click="runSessionAction(`/payroll/sessions/${s.id}/lock`)">Lock</button>
                                        <button v-if="s.status === 'LOCKED'" type="button" class="hrd-btn-ghost" style="padding: 5px 9px" :disabled="busy" @click="runSessionAction(`/payroll/sessions/${s.id}/unlock`)">Unlock</button>
                                        <button v-if="s.status !== 'CLOSED'" type="button" class="hrd-btn-primary" style="padding: 5px 9px" :disabled="busy" @click="confirmClose(s, true)">Close &amp; Next</button>
                                        <button v-if="s.status !== 'CLOSED'" type="button" class="hrd-btn-ghost danger-button" style="padding: 5px 9px" :disabled="busy" @click="confirmClose(s, false)">Close Only</button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!sessions.length">
                                <td colspan="6" class="empty-state">No payroll sessions yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <CloseSessionModal
        :session="closingSession"
        :default-open-next="closingDefaultOpenNext"
        @close="closingSession = null"
        @completed="onCloseCompleted"
    />
</template>

<style scoped>
.ps-bar__inner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 13px 18px;
    flex-wrap: wrap;
}
.ps-bar__left {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}
.ps-bar__dot {
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background: #16a34a;
    box-shadow: 0 0 0 4px rgba(22, 163, 74, 0.2);
    flex: 0 0 auto;
}
.ps-bar__dot.locked {
    background: #d97706;
    box-shadow: 0 0 0 4px rgba(217, 119, 6, 0.22);
}
.ps-bar__dot.closed {
    background: #64748b;
    box-shadow: 0 0 0 4px rgba(100, 116, 139, 0.2);
}
.ps-bar__title {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    font-size: 14px;
    color: var(--hr-text);
}
.ps-bar__meta {
    font-size: 12.5px;
    color: var(--hr-muted);
    margin-top: 2px;
}
.ps-bar__right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.ps-bar__select {
    width: auto;
    min-width: 240px;
    font-weight: 600;
}
</style>
