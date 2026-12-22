<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import api from '../../services/api';
import { localDateString } from '../../services/format';
import AppIcon from '../common/AppIcon.vue';

const props = defineProps({
    session: { type: Object, default: null },
    defaultOpenNext: { type: Boolean, default: true },
});

const emit = defineEmits(['close', 'completed']);

const busy = ref(false);
const error = ref('');
const departments = ref([]);
const employees = ref([]);
const deptFilter = ref('');
const empSearch = ref('');

const form = reactive({
    deduction_method: 'ALL',
    deduction_employee_ids: [],
    generate_payroll: false,
    posting_date: localDateString(),
    open_next: true,
});

const methods = [
    { value: 'ALL', label: 'All Employees', hint: 'Apply attendance & late deductions to all non-exempt employees' },
    { value: 'NO', label: 'No Deduction', hint: 'Waive all attendance/late salary deductions for this session' },
    { value: 'ONLY', label: 'Only Following', hint: 'Deduct attendance ONLY for the specific employees selected below' },
    { value: 'EXCEPT', label: 'Except Following', hint: 'Deduct all employees EXCEPT the selected exempt employees' },
];

const needsEmployees = computed(() => ['ONLY', 'EXCEPT'].includes(form.deduction_method));

const filteredEmployees = computed(() => {
    const q = empSearch.value.trim().toLowerCase();
    return employees.value.filter((e) => {
        if (deptFilter.value && String(e.department_id) !== String(deptFilter.value)) return false;
        if (!q) return true;
        return (
            String(e.name || '').toLowerCase().includes(q) ||
            String(e.employee_code || '').toLowerCase().includes(q)
        );
    });
});

function toggleEmp(id) {
    const idx = form.deduction_employee_ids.indexOf(id);
    if (idx >= 0) form.deduction_employee_ids.splice(idx, 1);
    else form.deduction_employee_ids.push(id);
}

watch(
    () => props.session,
    (s) => {
        if (!s) return;
        error.value = '';
        form.deduction_method = s.deduction_method || 'ALL';
        form.deduction_employee_ids = Array.isArray(s.deduction_employee_ids) ? [...s.deduction_employee_ids] : [];
        form.generate_payroll = (s.payroll_runs_count || 0) === 0;
        form.posting_date = s.end_date ? String(s.end_date).slice(0, 10) : localDateString();
        form.open_next = props.defaultOpenNext;
    },
    { immediate: true }
);

async function loadLookups() {
    try {
        const res = await api.get('/hr/settings/overview');
        const ov = res.data.data || {};
        departments.value = ov.departments || [];
        employees.value = ov.employees_min || [];
        if (ov.hr_configuration?.default_deduction_method && !props.session?.attendance_closed_at) {
            form.deduction_method = ov.hr_configuration.default_deduction_method;
        }
    } catch {}
}

async function submit() {
    if (!props.session) return;
    if (needsEmployees.value && !form.deduction_employee_ids.length) {
        error.value =
            form.deduction_method === 'ONLY'
                ? 'Please select at least one employee for attendance-based deduction.'
                : 'Please select at least one employee to exempt from attendance deduction.';
        return;
    }

    busy.value = true;
    error.value = '';
    try {
        const res = await api.post(`/payroll/sessions/${props.session.id}/close`, {
            deduction_method: form.deduction_method,
            deduction_employee_ids: needsEmployees.value ? form.deduction_employee_ids : [],
            generate_payroll: form.generate_payroll,
            posting_date: form.posting_date,
            open_next: form.open_next,
        });
        emit('completed', res.data);
        emit('close');
    } catch (e) {
        error.value =
            e.response?.data?.message ||
            Object.values(e.response?.data?.errors || {}).flat().join(' ') ||
            'Unable to close session.';
    } finally {
        busy.value = false;
    }
}

onMounted(loadLookups);
</script>

<template>
    <div v-if="session" class="modal-backdrop" @click.self="emit('close')">
        <div class="detail-modal" style="width: min(720px, 100%)">
            <div class="modal-toolbar">
                <div>
                    <span class="eyebrow">Confirm Session Close &amp; Payroll Proceeding</span>
                    <strong>{{ session.name }} ({{ session.code }})</strong>
                </div>
                <button type="button" class="icon-only secondary" @click="emit('close')"><AppIcon name="close" :size="14" /></button>
            </div>

            <form class="hr-modal-body" @submit.prevent="submit">
                <div v-if="error" class="error">{{ error }}</div>

                <div class="hr-form-section">
                    <h3>1. Attendance Deduction Method</h3>
                    <div class="cs-method-grid">
                        <label
                            v-for="m in methods"
                            :key="m.value"
                            class="cs-method-card"
                            :class="{ selected: form.deduction_method === m.value }"
                        >
                            <input v-model="form.deduction_method" type="radio" :value="m.value" style="width: auto" />
                            <div>
                                <strong>{{ m.label }}</strong>
                                <span>{{ m.hint }}</span>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- Employee Selector when ONLY or EXCEPT is chosen -->
                <div v-if="needsEmployees" class="hr-form-section">
                    <h3>
                        {{
                            form.deduction_method === 'ONLY'
                                ? `2. Select Employees FOR Attendance Deduction (${form.deduction_employee_ids.length} selected)`
                                : `2. Select Employees to EXEMPT From Deduction (${form.deduction_employee_ids.length} selected)`
                        }}
                    </h3>
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom: 10px">
                        <div class="field">
                            <label>Filter by Department</label>
                            <select v-model="deptFilter">
                                <option value="">All Departments</option>
                                <option v-for="d in departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                            </select>
                        </div>
                        <div class="field">
                            <label>Search Employee</label>
                            <input v-model="empSearch" placeholder="Name or EMP code…" />
                        </div>
                    </div>
                    <div class="cs-emp-list">
                        <label v-for="e in filteredEmployees" :key="e.id" class="cs-emp-row">
                            <input
                                type="checkbox"
                                :checked="form.deduction_employee_ids.includes(e.id)"
                                style="width: auto"
                                @change="toggleEmp(e.id)"
                            />
                            <span><strong>{{ e.employee_code }}</strong> — {{ e.name }}</span>
                            <small>{{ e.designation || '' }}</small>
                        </label>
                        <div v-if="!filteredEmployees.length" class="empty-state" style="padding: 14px">No matching employees.</div>
                    </div>
                </div>

                <div class="hr-form-section">
                    <h3>{{ needsEmployees ? '3.' : '2.' }} Closing Action</h3>
                    <label style="display: flex; align-items: flex-start; gap: 9px; margin-bottom: 10px; cursor: pointer">
                        <input v-model="form.generate_payroll" type="checkbox" style="width: auto; margin-top: 3px" />
                        <span>
                            <strong>Move Attendance to Payroll (Generate Stage 1 Run &amp; Lock Session)</strong>
                            <small style="display: block; color: var(--hr-muted)">
                                Auto-generates Stage 1 draft salaries using the chosen deduction method and locks attendance while HR &amp; Finance approve.
                                (Uncheck if payroll is already finalized and you want to permanently close this session.)
                            </small>
                        </span>
                    </label>

                    <div v-if="form.generate_payroll" class="field" style="max-width: 240px; margin: 8px 0 6px 26px">
                        <label>Payroll Posting Date</label>
                        <input v-model="form.posting_date" type="date" required />
                    </div>

                    <label v-if="!form.generate_payroll" style="display: flex; align-items: center; gap: 9px; margin-top: 10px; cursor: pointer">
                        <input v-model="form.open_next" type="checkbox" style="width: auto" />
                        <span>Automatically open &amp; activate the next month's payroll session after closing</span>
                    </label>
                </div>

                <div class="form-actions" style="justify-content: flex-end">
                    <button type="button" class="hrd-btn-ghost" @click="emit('close')">Cancel</button>
                    <button type="submit" class="hrd-btn-primary" :disabled="busy">
                        {{
                            busy
                                ? 'Processing…'
                                : form.generate_payroll
                                  ? 'Confirm & Move Attendance to Payroll'
                                  : 'Confirm & Close Session'
                        }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

<style scoped>
.cs-method-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}
.cs-method-card {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px;
    border: 1.5px solid var(--hr-border, #e2e8f0);
    border-radius: 10px;
    cursor: pointer;
    transition: border-color 0.15s ease, background 0.15s ease;
}
.cs-method-card.selected {
    border-color: var(--hr-primary, #5b52e5);
    background: rgba(91, 82, 229, 0.08);
}
.cs-method-card strong {
    display: block;
    font-size: 13.5px;
    color: var(--hr-text);
}
.cs-method-card span {
    display: block;
    font-size: 12px;
    color: var(--hr-muted);
    margin-top: 2px;
    line-height: 1.4;
}
.cs-emp-list {
    max-height: 190px;
    overflow: auto;
    border: 1px solid var(--hr-border, #e2e8f0);
    border-radius: 9px;
    padding: 6px;
    display: grid;
    gap: 4px;
}
.cs-emp-row {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 6px 8px;
    border-radius: 6px;
    cursor: pointer;
    font-size: 13px;
}
.cs-emp-row:hover {
    background: rgba(91, 82, 229, 0.08);
}
.cs-emp-row small {
    margin-left: auto;
    color: var(--hr-muted);
}
@media (max-width: 640px) {
    .cs-method-grid {
        grid-template-columns: 1fr;
    }
}
</style>
