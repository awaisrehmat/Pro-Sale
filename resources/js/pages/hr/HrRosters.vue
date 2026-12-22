<script setup>
import { onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import { localDateString } from '../../services/format';
import AppIcon from '../../components/common/AppIcon.vue';
import DataPagination from '../../components/common/DataPagination.vue';
import { useClientPagination } from '../../composables/usePagination';

const activeTab = ref('rosters'); // rosters | enrollment
const loading = ref(true);
const busy = ref(false);
const error = ref('');
const success = ref('');

const rosters = ref([]);
const rostersPager = useClientPagination(rosters, 15);
const lookups = ref({ departments: [], locations: [], shifts: [] });

// Roster Modal
const showRosterModal = ref(false);
const editingRosterId = ref(null);
const dayList = [
    ['mon', 'Monday'],
    ['tue', 'Tuesday'],
    ['wed', 'Wednesday'],
    ['thu', 'Thursday'],
    ['fri', 'Friday'],
    ['sat', 'Saturday'],
    ['sun', 'Sunday'],
];

const blankSchedule = () => ({
    mon: { off: false, start: '09:00', end: '18:00' },
    tue: { off: false, start: '09:00', end: '18:00' },
    wed: { off: false, start: '09:00', end: '18:00' },
    thu: { off: false, start: '09:00', end: '18:00' },
    fri: { off: false, start: '09:00', end: '18:00' },
    sat: { off: true, start: '09:00', end: '14:00' },
    sun: { off: true, start: '09:00', end: '18:00' },
});

const rosterForm = reactive({
    code: '',
    name: '',
    default_shift_id: '',
    grace_in_minutes: 15,
    grace_out_minutes: 10,
    description: '',
    weekly_schedule: blankSchedule(),
});

// Enrollment Studio (3-tab SAG-ERP rester_enrollment.vue upgraded)
const enrollTab = ref('current'); // current | unassigned | other
const enrollFilter = reactive({ roster_id: '', department_id: '', location_id: '', search: '' });
const effectiveFrom = ref(localDateString());
const workspace = ref({ roster_id: null, rosters: [], current_assigned: [], unassigned: [], other_assigned: [] });
const currentAssignedPager = useClientPagination(() => workspace.value.current_assigned || [], 15);
const enrollListPager = useClientPagination(
    () => (enrollTab.value === 'unassigned' ? workspace.value.unassigned : workspace.value.other_assigned) || [],
    15
);
const selectedIds = ref([]);

const formatSlot = (slot) => {
    if (!slot || slot.off) return 'Off';
    return `${slot.start || '09:00'} – ${slot.end || '18:00'}`;
};

function applyPreset(preset) {
    if (preset === 'office') {
        rosterForm.weekly_schedule = blankSchedule();
    } else if (preset === 'sixday') {
        const s = blankSchedule();
        for (const k of ['mon', 'tue', 'wed', 'thu', 'fri', 'sat']) s[k] = { off: false, start: '08:00', end: '17:00' };
        s.sun = { off: true, start: '08:00', end: '17:00' };
        rosterForm.weekly_schedule = s;
    } else if (preset === 'night') {
        const s = blankSchedule();
        for (const k of ['mon', 'tue', 'wed', 'thu', 'fri']) s[k] = { off: false, start: '22:00', end: '07:00' };
        rosterForm.weekly_schedule = s;
    }
}

async function loadLookups() {
    const res = await api.get('/hr/settings/overview');
    lookups.value = res.data.data;
}

async function loadRosters() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/hr/rosters');
        rosters.value = res.data.data;
        if (!enrollFilter.roster_id && rosters.value.length) {
            enrollFilter.roster_id = rosters.value[0].id;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load shift rosters.';
    } finally {
        loading.value = false;
    }
}

async function loadEnrollment() {
    loading.value = true;
    error.value = '';
    selectedIds.value = [];
    try {
        const params = { ...enrollFilter };
        Object.keys(params).forEach((k) => {
            if (!params[k]) delete params[k];
        });
        const res = await api.get('/hr/rosters/enrollments', { params });
        workspace.value = res.data.data;
        if (!enrollFilter.roster_id && workspace.value.roster_id) {
            enrollFilter.roster_id = workspace.value.roster_id;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load roster enrollments.';
    } finally {
        loading.value = false;
    }
}

function openCreateRoster() {
    editingRosterId.value = null;
    Object.assign(rosterForm, {
        code: 'RST-' + String(rosters.value.length + 1).padStart(2, '0'),
        name: '',
        default_shift_id: lookups.value.shifts?.[0]?.id || '',
        grace_in_minutes: 15,
        grace_out_minutes: 10,
        description: '',
        weekly_schedule: blankSchedule(),
    });
    showRosterModal.value = true;
}

function openEditRoster(r) {
    editingRosterId.value = r.id;
    const sched = blankSchedule();
    for (const [k] of dayList) {
        if (r.weekly_schedule?.[k]) {
            sched[k] = {
                off: Boolean(r.weekly_schedule[k].off),
                start: r.weekly_schedule[k].start || '09:00',
                end: r.weekly_schedule[k].end || '18:00',
            };
        }
    }
    Object.assign(rosterForm, {
        code: r.code,
        name: r.name,
        default_shift_id: r.default_shift_id || '',
        grace_in_minutes: r.grace_in_minutes ?? 15,
        grace_out_minutes: r.grace_out_minutes ?? 10,
        description: r.description || '',
        weekly_schedule: sched,
    });
    showRosterModal.value = true;
}

async function saveRoster() {
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const payload = { ...rosterForm, default_shift_id: rosterForm.default_shift_id || null };
        if (editingRosterId.value) {
            await api.put(`/hr/rosters/${editingRosterId.value}`, payload);
            success.value = 'Shift roster updated.';
        } else {
            await api.post('/hr/rosters', payload);
            success.value = 'New shift roster created.';
        }
        showRosterModal.value = false;
        await loadRosters();
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to save roster.';
    } finally {
        busy.value = false;
    }
}

async function deleteRoster(r) {
    if (!confirm(`Delete roster "${r.name}"?`)) return;
    error.value = '';
    success.value = '';
    try {
        await api.delete(`/hr/rosters/${r.id}`);
        success.value = 'Roster deleted.';
        await loadRosters();
    } catch (e) {
        error.value = e.response?.data?.message || 'Cannot delete roster.';
    }
}

function openEnrollmentFor(rosterId) {
    enrollFilter.roster_id = rosterId;
    activeTab.value = 'enrollment';
    loadEnrollment();
}

function toggleSelectAll(list) {
    const allIds = list.map((r) => r.employee_id);
    if (allIds.every((id) => selectedIds.value.includes(id))) {
        selectedIds.value = selectedIds.value.filter((id) => !allIds.includes(id));
    } else {
        selectedIds.value = Array.from(new Set([...selectedIds.value, ...allIds]));
    }
}

function toggleOne(id) {
    const idx = selectedIds.value.indexOf(id);
    if (idx >= 0) selectedIds.value.splice(idx, 1);
    else selectedIds.value.push(id);
}

async function bulkAssign() {
    if (!selectedIds.value.length || !enrollFilter.roster_id) return;
    busy.value = true;
    error.value = '';
    success.value = '';
    try {
        const res = await api.post('/hr/rosters/enrollments/bulk', {
            roster_id: enrollFilter.roster_id,
            employee_ids: selectedIds.value,
            effective_from: effectiveFrom.value,
        });
        success.value = res.data.message;
        await Promise.all([loadEnrollment(), loadRosters()]);
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to enroll employees.';
    } finally {
        busy.value = false;
    }
}

async function unenrollRow(row) {
    if (!row.enrollment_id || !confirm(`Remove ${row.name} from this roster?`)) return;
    busy.value = true;
    try {
        await api.delete(`/hr/rosters/enrollments/${row.enrollment_id}`);
        success.value = `${row.name} removed from roster.`;
        await Promise.all([loadEnrollment(), loadRosters()]);
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to unenroll employee.';
    } finally {
        busy.value = false;
    }
}

onMounted(async () => {
    await Promise.all([loadLookups(), loadRosters()]);
});
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="briefcase" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Shift Rosters &amp; Scheduling</h1>
                    <p class="hrd-toolbar__sub">Build weekly Mon–Sun shift schedules and bulk-enroll or transfer employees across rosters</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/hr/attendance" class="hrd-btn-ghost"><AppIcon name="calendar" :size="14" /> Attendance Register</RouterLink>
                <button type="button" class="hrd-btn-primary" @click="openCreateRoster"><AppIcon name="plus" :size="15" /> Create New Roster</button>
            </div>
        </section>

        <div class="ep-pills">
            <button :class="{ active: activeTab === 'rosters' }" @click="activeTab = 'rosters'; loadRosters()">
                <AppIcon name="calendar" :size="14" /> Weekly Shift Rosters ({{ rosters.length }})
            </button>
            <button :class="{ active: activeTab === 'enrollment' }" @click="activeTab = 'enrollment'; loadEnrollment()">
                <AppIcon name="customer" :size="14" /> Roster Enrollment Studio
            </button>
        </div>

        <div v-if="success" class="success-message">{{ success }}</div>
        <div v-if="error" class="error">{{ error }}</div>

        <!-- ==================== TAB 1: WEEKLY SHIFT ROSTERS ==================== -->
        <section v-if="activeTab === 'rosters'" class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Shift Rosters Matrix</h2>
                    <p class="hrd-card__sub">Each roster defines day-by-day shift hours, off-days, and check-in/out grace tolerances</p>
                </div>
                <span class="status info">{{ rosters.length }} active roster(s)</span>
            </div>
            <div class="hrd-card__body hrd-card__body--flush">
                <div v-if="loading" class="table-loading">Loading rosters...</div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Roster</th>
                                <th>Mon</th>
                                <th>Tue</th>
                                <th>Wed</th>
                                <th>Thu</th>
                                <th>Fri</th>
                                <th>Sat</th>
                                <th>Sun</th>
                                <th class="number">Enrolled</th>
                                <th class="number">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in rostersPager.pagedItems.value" :key="r.id">
                                <td>
                                    <strong>{{ r.name }}</strong>
                                    <small>{{ r.code }} · Grace {{ r.grace_in_minutes }}m / {{ r.grace_out_minutes }}m</small>
                                </td>
                                <td v-for="[key] in dayList" :key="key">
                                    <span class="roster-day-badge" :class="r.weekly_schedule?.[key]?.off ? 'roster-day-off' : 'roster-day-on'">
                                        {{ formatSlot(r.weekly_schedule?.[key]) }}
                                    </span>
                                </td>
                                <td class="number">
                                    <button type="button" class="hrd-btn-ghost" style="padding: 4px 10px; font-size: 12.5px" @click="openEnrollmentFor(r.id)">
                                        <strong>{{ r.active_enrollments_count || 0 }}</strong> staff
                                    </button>
                                </td>
                                <td class="number">
                                    <div class="row-actions" style="justify-content: flex-end">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="openEnrollmentFor(r.id)">Enroll</button>
                                        <button type="button" class="secondary icon-only" title="Edit Roster" @click="openEditRoster(r)"><AppIcon name="edit" :size="13" /></button>
                                        <button type="button" class="secondary icon-only danger-button" title="Delete Roster" @click="deleteRoster(r)"><AppIcon name="trash" :size="13" /></button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <DataPagination :page="rostersPager.page.value" :last-page="rostersPager.lastPage.value" :total="rostersPager.total.value" :per-page="rostersPager.perPage.value" :loading="loading" @page-change="rostersPager.setPage" @per-page-change="rostersPager.setPerPage" />
            </div>
        </section>

        <!-- ==================== TAB 2: 3-TAB ROSTER ENROLLMENT STUDIO ==================== -->
        <template v-if="activeTab === 'enrollment'">
            <section class="hr-filter-card">
                <div class="hr-filter-grid-5">
                    <div class="field">
                        <label>Active Roster *</label>
                        <select v-model="enrollFilter.roster_id" @change="loadEnrollment">
                            <option v-for="r in workspace.rosters" :key="r.id" :value="r.id">{{ r.name }} ({{ r.active_enrollments_count || 0 }})</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Department</label>
                        <select v-model="enrollFilter.department_id" @change="loadEnrollment">
                            <option value="">All Departments</option>
                            <option v-for="d in lookups.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Location</label>
                        <select v-model="enrollFilter.location_id" @change="loadEnrollment">
                            <option value="">All Locations</option>
                            <option v-for="l in lookups.locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                        </select>
                    </div>
                    <div class="field">
                        <label>Effective From</label>
                        <input v-model="effectiveFrom" type="date" />
                    </div>
                    <div class="field">
                        <label>Search</label>
                        <input v-model="enrollFilter.search" placeholder="Name or code..." @keyup.enter="loadEnrollment" />
                    </div>
                </div>
            </section>

            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div class="ep-pills" style="margin: 0; border: 0; box-shadow: none; padding: 0">
                        <button :class="{ active: enrollTab === 'current' }" @click="enrollTab = 'current'; selectedIds = []">
                            Current Roster ({{ workspace.current_assigned.length }})
                        </button>
                        <button :class="{ active: enrollTab === 'unassigned' }" @click="enrollTab = 'unassigned'; selectedIds = []">
                            Pending / Unassigned ({{ workspace.unassigned.length }})
                        </button>
                        <button :class="{ active: enrollTab === 'other' }" @click="enrollTab = 'other'; selectedIds = []">
                            Other Rosters ({{ workspace.other_assigned.length }})
                        </button>
                    </div>
                    <button
                        v-if="enrollTab !== 'current'"
                        type="button"
                        class="hrd-btn-primary"
                        :disabled="busy || !selectedIds.length"
                        @click="bulkAssign"
                    >
                        <AppIcon name="plus" :size="14" />
                        {{ enrollTab === 'other' ? 'Transfer' : 'Enroll' }} Selected ({{ selectedIds.length }})
                    </button>
                </div>

                <div class="hrd-card__body hrd-card__body--flush">
                    <!-- Current Roster Table -->
                    <table v-if="enrollTab === 'current'">
                        <thead><tr><th>Employee</th><th>Department &amp; Role</th><th>Location</th><th>Effective From</th><th class="number">Action</th></tr></thead>
                        <tbody>
                            <tr v-if="!workspace.current_assigned.length"><td colspan="5" class="empty-state">No employees enrolled in this roster yet.</td></tr>
                            <tr v-for="row in currentAssignedPager.pagedItems.value" :key="row.employee_id">
                                <td><strong>{{ row.name }}</strong><small>{{ row.employee_code }}</small></td>
                                <td><strong>{{ row.designation }}</strong><small>{{ row.department }}</small></td>
                                <td>{{ row.location }}</td>
                                <td>{{ row.effective_from || '—' }}</td>
                                <td class="number">
                                    <button type="button" class="hrd-btn-ghost danger-button" style="padding: 4px 9px; font-size: 12px" @click="unenrollRow(row)">Remove</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <!-- Unassigned / Other Roster Multi-Select Table -->
                    <table v-else>
                        <thead>
                            <tr>
                                <th style="width: 38px">
                                    <input
                                        type="checkbox"
                                        style="width: auto"
                                        @change="toggleSelectAll(enrollTab === 'unassigned' ? workspace.unassigned : workspace.other_assigned)"
                                    />
                                </th>
                                <th>Employee</th>
                                <th>Department &amp; Role</th>
                                <th>Location</th>
                                <th>Current Assignment</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!(enrollTab === 'unassigned' ? workspace.unassigned : workspace.other_assigned).length">
                                <td colspan="5" class="empty-state">No employees in this list.</td>
                            </tr>
                            <tr
                                v-for="row in enrollListPager.pagedItems.value"
                                :key="row.employee_id"
                                class="hrd-row-click"
                                @click="toggleOne(row.employee_id)"
                            >
                                <td @click.stop>
                                    <input type="checkbox" style="width: auto" :checked="selectedIds.includes(row.employee_id)" @change="toggleOne(row.employee_id)" />
                                </td>
                                <td><strong>{{ row.name }}</strong><small>{{ row.employee_code }}</small></td>
                                <td><strong>{{ row.designation }}</strong><small>{{ row.department }}</small></td>
                                <td>{{ row.location }}</td>
                                <td>
                                    <span class="status" :class="row.current_roster_name ? 'info' : 'warning'">
                                        {{ row.current_roster_name || 'Unassigned' }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <DataPagination
                        v-if="enrollTab === 'current'"
                        :page="currentAssignedPager.page.value"
                        :last-page="currentAssignedPager.lastPage.value"
                        :total="currentAssignedPager.total.value"
                        :per-page="currentAssignedPager.perPage.value"
                        @page-change="currentAssignedPager.setPage"
                        @per-page-change="currentAssignedPager.setPerPage"
                    />
                    <DataPagination
                        v-else
                        :page="enrollListPager.page.value"
                        :last-page="enrollListPager.lastPage.value"
                        :total="enrollListPager.total.value"
                        :per-page="enrollListPager.perPage.value"
                        @page-change="enrollListPager.setPage"
                        @per-page-change="enrollListPager.setPerPage"
                    />
                </div>
            </section>
        </template>

        <!-- Create / Edit Weekly Roster Modal -->
        <div v-if="showRosterModal" class="modal-backdrop" @click.self="showRosterModal = false">
            <div class="detail-modal" style="max-width: 720px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Weekly Schedule Builder</span>
                        <strong>{{ editingRosterId ? 'Edit Shift Roster' : 'Create New Shift Roster' }}</strong>
                    </div>
                    <button class="secondary icon-only" @click="showRosterModal = false"><AppIcon name="close" :size="15" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="saveRoster">
                    <div class="form-grid" style="margin-bottom: 14px">
                        <div class="field"><label>Roster Code *</label><input v-model="rosterForm.code" required placeholder="RST-OFFICE" /></div>
                        <div class="field" style="grid-column: span 2"><label>Roster Name *</label><input v-model="rosterForm.name" required placeholder="Head Office Standard (Mon–Fri)" /></div>
                        <div class="field"><label>Grace In (mins)</label><input v-model.number="rosterForm.grace_in_minutes" type="number" min="0" max="120" /></div>
                        <div class="field"><label>Grace Out (mins)</label><input v-model.number="rosterForm.grace_out_minutes" type="number" min="0" max="120" /></div>
                        <div class="field">
                            <label>Linked Shift Policy</label>
                            <select v-model="rosterForm.default_shift_id">
                                <option value="">None</option>
                                <option v-for="s in lookups.shifts" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                    </div>

                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px">
                        <strong style="font-size: 12px; color: #1e2433">Mon–Sun Schedule Slots</strong>
                        <div style="display: flex; gap: 6px">
                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="applyPreset('office')">Preset: Mon–Fri 9–6</button>
                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="applyPreset('sixday')">Preset: Mon–Sat 8–5</button>
                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 8px; font-size: 12px" @click="applyPreset('night')">Preset: Night 10–7</button>
                        </div>
                    </div>

                    <div v-for="[key, label] in dayList" :key="key" class="roster-day-editor" :class="{ 'is-off': rosterForm.weekly_schedule[key].off }">
                        <strong style="font-size: 12px">{{ label }}</strong>
                        <label style="display: flex; align-items: center; gap: 6px; font-size: 12.5px; cursor: pointer">
                            <input v-model="rosterForm.weekly_schedule[key].off" type="checkbox" style="width: auto" /> Day Off
                        </label>
                        <input v-model="rosterForm.weekly_schedule[key].start" type="time" :disabled="rosterForm.weekly_schedule[key].off" />
                        <input v-model="rosterForm.weekly_schedule[key].end" type="time" :disabled="rosterForm.weekly_schedule[key].off" />
                    </div>

                    <div class="form-actions" style="justify-content: flex-end; margin-top: 16px">
                        <button type="button" class="hrd-btn-ghost" @click="showRosterModal = false">Cancel</button>
                        <button type="submit" :disabled="busy" class="hrd-btn-primary"><AppIcon name="save" :size="14" /> Save Roster</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
