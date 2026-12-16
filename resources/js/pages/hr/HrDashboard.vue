<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import AppIcon from '../../components/common/AppIcon.vue';

const router = useRouter();
const loading = ref(true);
const error = ref('');

const data = ref({
    summary: {
        total: 0,
        active: 0,
        probation: 0,
        contractual: 0,
        suspended: 0,
        resigned: 0,
        terminated: 0,
        exited: 0,
        active_headcount: 0,
        monthly_payroll_minor: 0,
        departments_count: 0,
        alerts_count: 0,
        ess_enabled_count: 0,
        avg_profile_completion: 100,
    },
    today_attendance: { date: '', total: 0, present: 0, late: 0, absent: 0, leave: 0, holiday: 0, weekly_off: 0, exempted: 0, attendance_rate: 0 },
    department_attendance: [],
    compliance: {
        score: 100,
        grade: 'Excellent',
        tone: 'success',
        issues: [],
        probation_watchlist: [],
        cnic_watchlist: [],
        contract_watchlist: [],
    },
    workforce_movement: {
        year: new Date().getFullYear(),
        months: [],
        hired_ytd: 0,
        exits_ytd: 0,
        net_ytd: 0,
    },
    departments: [],
    employment_types: [],
    gender_breakdown: [],
    alerts: [],
    recent_hires: [],
});

const todayLong = new Date().toLocaleDateString(undefined, {
    weekday: 'long',
    year: 'numeric',
    month: 'long',
    day: 'numeric',
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 0 });

const initials = (name) =>
    (name || 'EM')
        .split(/\s+/)
        .map((p) => p[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();

const pct = (part, total) => (total > 0 ? Math.round((part / total) * 100) : 0);

const statusBadge = (status) => {
    if (status === 'ACTIVE') return 'success';
    if (status === 'PROBATION') return 'info';
    if (status === 'SUSPENDED') return 'warning';
    return 'danger';
};

// SVG Radial Compliance Gauge calculations
const gaugeRadius = 62;
const gaugeCircumference = 2 * Math.PI * gaugeRadius;
const gaugeOffset = computed(() => {
    const score = Math.max(0, Math.min(100, data.value.compliance?.score ?? 100));
    return gaugeCircumference * (1 - score / 100);
});
const gaugeColor = computed(() => {
    const tone = data.value.compliance?.tone;
    if (tone === 'success') return '#16a34a';
    if (tone === 'info') return '#0284c7';
    if (tone === 'warning') return '#d97706';
    return '#dc2626';
});

// Movement chart max height
const maxMovementVal = computed(() => {
    const vals = (data.value.workforce_movement?.months || []).flatMap((m) => [m.hired, m.exited]);
    return Math.max(1, ...vals);
});

// Employment Status SVG Donut segments
const statusSegments = computed(() => {
    const s = data.value.summary;
    const raw = [
        { label: 'Active (Confirmed)', key: 'ACTIVE', count: s.active || 0, color: '#16a34a' },
        { label: 'On Probation', key: 'PROBATION', count: s.probation || 0, color: '#0284c7' },
        { label: 'Suspended', key: 'SUSPENDED', count: s.suspended || 0, color: '#d97706' },
        { label: 'Resigned', key: 'RESIGNED', count: s.resigned || 0, color: '#64748b' },
        { label: 'Terminated', key: 'TERMINATED', count: s.terminated || 0, color: '#dc2626' },
    ];
    const total = Math.max(1, raw.reduce((acc, item) => acc + item.count, 0));
    const r = 56;
    const circ = 2 * Math.PI * r;
    let offset = 0;

    return raw.map((item) => {
        const dash = (item.count / total) * circ;
        const seg = { ...item, dash, gap: circ - dash, offset };
        offset += dash;
        return seg;
    });
});

function goEmployees(query = {}) {
    router.push({ path: '/hr/employees', query });
}

function goAttendance(query = {}) {
    const today = data.value.today_attendance?.date;
    router.push({ path: '/hr/attendance', query: { ...(today ? { from_date: today, to_date: today } : {}), ...query } });
}

function handleIssueClick(issue) {
    if (issue.filter?.status) {
        goEmployees({ status: issue.filter.status });
    } else if (issue.filter?.employment_type) {
        goEmployees({ employment_type: issue.filter.employment_type });
    } else if (issue.filter?.missing_field) {
        goEmployees({ missing_field: issue.filter.missing_field });
    } else {
        goEmployees();
    }
}

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/hr/dashboard');
        data.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load HR dashboard.';
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="hrms-page">
        <!-- Toolbar -->
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="briefcase" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Human Resource Dashboard</h1>
                    <p class="hrd-toolbar__sub">Workforce intelligence, compliance score, expiry watchlists &amp; movement · {{ todayLong }}</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink v-if="can('hr.attendance')" to="/hr/attendance" class="hrd-btn-ghost">
                    <AppIcon name="calendar" :size="14" /> Attendance
                </RouterLink>
                <RouterLink v-if="can('hr.attendance')" to="/hr/rosters" class="hrd-btn-ghost">
                    <AppIcon name="briefcase" :size="14" /> Rosters
                </RouterLink>
                <RouterLink to="/hr/org-chart" class="hrd-btn-ghost">
                    <AppIcon name="building" :size="14" /> Org Chart
                </RouterLink>
                <RouterLink v-if="can('hr.settings')" to="/hr/settings" class="hrd-btn-ghost">
                    <AppIcon name="settings" :size="14" /> HR Configuration
                </RouterLink>
                <RouterLink to="/hr/employees" class="hrd-btn-ghost">
                    <AppIcon name="customer" :size="14" /> Employees
                </RouterLink>
                <RouterLink v-if="can('hr.manage')" to="/hr/employees?new=1" class="hrd-btn-primary">
                    <AppIcon name="plus" :size="15" /> Onboard Employee
                </RouterLink>
            </div>
        </section>

        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading hrd-card">
            <span class="spinner dark"></span>
            <span>Loading workforce analytics...</span>
        </div>

        <template v-else>
            <!-- 6 Clickable KPI Stat Cards -->
            <section class="hrd-kpis">
                <button type="button" class="hrd-kpi hrd-kpi--primary" @click="goEmployees({ status: 'ACTIVE' })">
                    <span class="hrd-kpi__icon"><AppIcon name="customer" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.summary.active_headcount }}</span>
                        <span class="hrd-kpi__label">Active Workforce</span>
                        <span class="hrd-kpi__hint">of {{ data.summary.total }} total on record</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--indigo" @click="goEmployees({ employment_type: 'CONTRACT' })">
                    <span class="hrd-kpi__icon"><AppIcon name="file" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.summary.contractual }}</span>
                        <span class="hrd-kpi__label">Contractual</span>
                        <span class="hrd-kpi__hint">fixed-term contracts</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--info" @click="goEmployees({ status: 'PROBATION' })">
                    <span class="hrd-kpi__icon"><AppIcon name="award" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.summary.probation }}</span>
                        <span class="hrd-kpi__label">On Probation</span>
                        <span class="hrd-kpi__hint">awaiting confirmation</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--success" @click="router.push('/payroll')">
                    <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.monthly_payroll_minor) }}</span>
                        <span class="hrd-kpi__label">Monthly Base Payroll</span>
                        <span class="hrd-kpi__hint">active salary commitment</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--warning" @click="goEmployees()">
                    <span class="hrd-kpi__icon"><AppIcon name="shield" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.summary.avg_profile_completion }}%</span>
                        <span class="hrd-kpi__label">Profile Hygiene</span>
                        <span class="hrd-kpi__hint">{{ data.summary.ess_enabled_count }} ESS portal accounts</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--danger" @click="goEmployees()">
                    <span class="hrd-kpi__icon"><AppIcon name="alert" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ data.summary.alerts_count }}</span>
                        <span class="hrd-kpi__label">Expiry Alerts</span>
                        <span class="hrd-kpi__hint">CNIC, probation &amp; contracts</span>
                    </span>
                </button>
            </section>

            <!-- Today's Attendance Pulse + Attendance by Department (SAG-ERP signature) -->
            <section class="hrd-grid-8-4">
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="calendar" :size="16" /> Today's Attendance Pulse</h2>
                            <p class="hrd-card__sub">Live presence across the company · {{ data.today_attendance?.date || 'Today' }} ({{ data.today_attendance?.attendance_rate || 0 }}% presence rate)</p>
                        </div>
                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px; font-size: 12.5px" @click="goAttendance()">
                            Open Register →
                        </button>
                    </div>
                    <div class="hrd-card__body">
                        <div v-if="data.today_attendance?.total > 0" class="att-tiles-grid" style="grid-template-columns: repeat(4, minmax(0, 1fr))">
                            <button type="button" class="att-tile att-tile--p" @click="goAttendance({ status: 'P' })">
                                <span class="att-tile__val">{{ data.today_attendance.present }}</span>
                                <span class="att-tile__lbl">Present</span>
                            </button>
                            <button type="button" class="att-tile att-tile--l" @click="goAttendance({ status: 'L' })">
                                <span class="att-tile__val">{{ data.today_attendance.late }}</span>
                                <span class="att-tile__lbl">Late</span>
                            </button>
                            <button type="button" class="att-tile att-tile--a" @click="goAttendance({ status: 'A' })">
                                <span class="att-tile__val">{{ data.today_attendance.absent }}</span>
                                <span class="att-tile__lbl">Absent</span>
                            </button>
                            <button type="button" class="att-tile att-tile--le" @click="goAttendance({ status: 'LE' })">
                                <span class="att-tile__val">{{ data.today_attendance.leave }}</span>
                                <span class="att-tile__lbl">On Leave</span>
                            </button>
                            <button type="button" class="att-tile att-tile--h" @click="goAttendance({ status: 'H' })">
                                <span class="att-tile__val">{{ data.today_attendance.holiday }}</span>
                                <span class="att-tile__lbl">Holiday</span>
                            </button>
                            <button type="button" class="att-tile att-tile--wo" @click="goAttendance({ status: 'WO' })">
                                <span class="att-tile__val">{{ data.today_attendance.weekly_off }}</span>
                                <span class="att-tile__lbl">Weekly Off</span>
                            </button>
                            <button type="button" class="att-tile att-tile--e" @click="goAttendance({ status: 'E' })">
                                <span class="att-tile__val">{{ data.today_attendance.exempted }}</span>
                                <span class="att-tile__lbl">Exempted</span>
                            </button>
                            <button type="button" class="att-tile" @click="goAttendance()">
                                <span class="att-tile__val" style="color: #5b52e5">{{ data.today_attendance.total }}</span>
                                <span class="att-tile__lbl">Total Marked</span>
                            </button>
                        </div>
                        <div v-else class="empty-state" style="padding: 24px">
                            <strong>Today's attendance has not been synced yet</strong>
                            <span>Open Attendance Register to sync BioTime, import CSV punches, or generate today's sheet.</span>
                        </div>
                    </div>
                </div>

                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="building" :size="16" /> Attendance by Department</h2>
                            <p class="hrd-card__sub">Today's presence per department</p>
                        </div>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <table>
                            <thead><tr><th>Department</th><th class="number">Present</th><th class="number">Absent</th><th style="width: 110px">Rate</th></tr></thead>
                            <tbody>
                                <tr v-for="row in data.department_attendance" :key="'da-' + row.id" class="hrd-row-click" @click="goAttendance({ department_id: row.id })">
                                    <td><strong>{{ row.name }}</strong></td>
                                    <td class="number" style="color: #16a34a; font-weight: 700">{{ row.present }}</td>
                                    <td class="number" style="color: #dc2626; font-weight: 700">{{ row.absent }}</td>
                                    <td>
                                        <div class="hr-comp-meter" style="min-width: 80px">
                                            <div class="hr-comp-track"><div class="hr-comp-fill high" :style="{ width: row.rate + '%' }"></div></div>
                                            <small style="color: #6c7589">{{ row.rate }}%</small>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Compliance Center (SAG-ERP Signature Feature, Upgraded) -->
            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="shield" :size="17" /> HR Compliance Center</h2>
                        <p class="hrd-card__sub">Statutory ID validity, probation reviews, contract renewals &amp; workforce data hygiene</p>
                    </div>
                    <span class="status" :class="data.compliance.tone" style="padding: 5px 12px; font-size: 12.5px">
                        {{ data.compliance.score }}% · {{ data.compliance.grade }}
                    </span>
                </div>
                <div class="hrd-card__body">
                    <div class="hrd-compliance-grid">
                        <!-- Radial SVG Score Gauge -->
                        <div class="hrd-gauge-box">
                            <div class="hrd-gauge-wrap">
                                <svg width="156" height="156" viewBox="0 0 156 156" style="transform: rotate(-90deg)">
                                    <circle cx="78" cy="78" :r="gaugeRadius" fill="none" stroke="#e5e7eb" stroke-width="13" />
                                    <circle
                                        cx="78"
                                        cy="78"
                                        :r="gaugeRadius"
                                        fill="none"
                                        :stroke="gaugeColor"
                                        stroke-width="13"
                                        stroke-linecap="round"
                                        :stroke-dasharray="gaugeCircumference"
                                        :stroke-dashoffset="gaugeOffset"
                                        style="transition: stroke-dashoffset 0.6s ease"
                                    />
                                </svg>
                                <div class="hrd-gauge-center">
                                    <strong>{{ data.compliance.score }}%</strong>
                                    <span>{{ data.compliance.grade }}</span>
                                </div>
                            </div>
                            <p class="hrd-gauge-note">
                                Composite score of CNIC &amp; document validity, probation timeliness, contract renewals, shift &amp; bank data hygiene.
                            </p>
                        </div>

                        <!-- Clickable Issue Breakdown -->
                        <div class="hrd-issues-grid">
                            <button
                                v-for="item in data.compliance.issues"
                                :key="item.key"
                                type="button"
                                class="hrd-issue-btn"
                                @click="handleIssueClick(item)"
                            >
                                <span class="hrd-issue__dot" :class="'hrd-issue__dot--' + item.severity">
                                    <AppIcon :name="item.count > 0 ? 'alert' : 'shield'" :size="16" />
                                </span>
                                <span class="hrd-issue__meta">
                                    <strong>{{ item.label }}</strong>
                                    <span>{{ item.hint }}</span>
                                </span>
                                <span class="hrd-issue__count" :class="'hrd-issue__count--' + item.severity">{{ item.count }}</span>
                            </button>
                        </div>
                    </div>

                    <!-- Dual Watchlists (Probation Reviews Due + CNIC/Contract Watchlist) -->
                    <div class="hrd-watchlists">
                        <div class="hrd-watchlist">
                            <div class="hrd-watchlist__head">
                                <h5><AppIcon name="award" :size="14" /> Probation Reviews Due</h5>
                                <span class="status warning">{{ data.compliance.probation_watchlist.length }}</span>
                            </div>
                            <div v-if="data.compliance.probation_watchlist.length" class="table-wrap">
                                <table>
                                    <thead><tr><th>Employee</th><th>Role / Dept</th><th class="number">Review Due</th></tr></thead>
                                    <tbody>
                                        <tr
                                            v-for="e in data.compliance.probation_watchlist"
                                            :key="'pr-' + e.employee_id"
                                            class="hrd-row-click"
                                            @click="router.push(`/hr/employees/${e.employee_id}`)"
                                        >
                                            <td><strong>{{ e.employee_name }}</strong><small>{{ e.employee_code }}</small></td>
                                            <td><strong>{{ e.designation }}</strong><small>{{ e.department }}</small></td>
                                            <td class="number">
                                                <span class="status" :class="e.days_left <= 7 ? 'danger' : 'warning'">
                                                    {{ e.due_date }} · {{ e.days_left < 0 ? `${Math.abs(e.days_left)}d overdue` : `${e.days_left}d` }}
                                                </span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div v-else class="empty-state" style="padding: 20px">All probation confirmations are up to date.</div>
                        </div>

                        <div class="hrd-watchlist">
                            <div class="hrd-watchlist__head">
                                <h5><AppIcon name="file" :size="14" /> CNIC, Contract &amp; Document Expiries</h5>
                                <span class="status danger">{{ data.alerts.filter((a) => a.category !== 'PROBATION').length }}</span>
                            </div>
                            <div v-if="data.alerts.filter((a) => a.category !== 'PROBATION').length" class="table-wrap">
                                <table>
                                    <thead><tr><th>Employee</th><th>Item</th><th class="number">Expiry</th></tr></thead>
                                    <tbody>
                                        <tr
                                            v-for="(a, idx) in data.alerts.filter((x) => x.category !== 'PROBATION')"
                                            :key="'al-' + idx"
                                            class="hrd-row-click"
                                            @click="router.push(`/hr/employees/${a.employee_id}`)"
                                        >
                                            <td><strong>{{ a.employee_name }}</strong><small>{{ a.employee_code }}</small></td>
                                            <td><strong>{{ a.category }}</strong><small>{{ a.title }}</small></td>
                                            <td class="number">
                                                <span class="status" :class="a.severity === 'WARNING' ? 'warning' : 'danger'">
                                                    {{ a.due_date }} · {{ a.days_left < 0 ? `${Math.abs(a.days_left)}d overdue` : `${a.days_left}d` }}
                                                </span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div v-else class="empty-state" style="padding: 20px">No CNICs, contracts, or documents expiring within 45 days.</div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Workforce Movement + Employment Status Donut -->
            <section class="hrd-grid-8-4">
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="report" :size="16" /> Workforce Movement · {{ data.workforce_movement.year }}</h2>
                            <p class="hrd-card__sub">Monthly onboarding hires vs exits across the calendar year</p>
                        </div>
                        <div class="hrd-chips">
                            <span class="hrd-chip hrd-chip--success">+{{ data.workforce_movement.hired_ytd }} hired</span>
                            <span class="hrd-chip hrd-chip--danger">-{{ data.workforce_movement.exits_ytd }} exits</span>
                            <span class="hrd-chip" :class="data.workforce_movement.net_ytd >= 0 ? 'hrd-chip--primary' : 'hrd-chip--danger'">
                                Net {{ data.workforce_movement.net_ytd >= 0 ? '+' : '' }}{{ data.workforce_movement.net_ytd }}
                            </span>
                        </div>
                    </div>
                    <div class="hrd-card__body">
                        <div class="hrd-movement-chart">
                            <div v-for="m in data.workforce_movement.months" :key="m.month" class="hrd-m-col">
                                <div class="hrd-m-bars">
                                    <div
                                        class="hrd-m-bar hrd-m-bar--hired"
                                        :title="`${m.label}: ${m.hired} hired`"
                                        :style="{ height: m.hired ? Math.max(12, Math.round((m.hired / maxMovementVal) * 155)) + 'px' : '3px', opacity: m.hired ? 1 : 0.2 }"
                                    ></div>
                                    <div
                                        class="hrd-m-bar hrd-m-bar--exited"
                                        :title="`${m.label}: ${m.exited} exited`"
                                        :style="{ height: m.exited ? Math.max(12, Math.round((m.exited / maxMovementVal) * 155)) + 'px' : '3px', opacity: m.exited ? 1 : 0.2 }"
                                    ></div>
                                </div>
                                <span>{{ m.label }}</span>
                            </div>
                        </div>
                        <div style="display: flex; justify-content: flex-end; gap: 16px; margin-top: 10px; font-size: 12.5px; color: #6c7589">
                            <span style="display: inline-flex; align-items: center; gap: 6px"><i style="width: 10px; height: 10px; border-radius: 3px; background: #4f46e5; display: inline-block"></i> Hires</span>
                            <span style="display: inline-flex; align-items: center; gap: 6px"><i style="width: 10px; height: 10px; border-radius: 3px; background: #dc2626; display: inline-block"></i> Exits</span>
                        </div>
                    </div>
                </div>

                <!-- Employment Status Donut -->
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="customer" :size="16" /> Employment Status</h2>
                            <p class="hrd-card__sub">Click any standing to filter directory</p>
                        </div>
                    </div>
                    <div class="hrd-card__body">
                        <div class="hrd-donut-wrap">
                            <svg width="150" height="150" viewBox="0 0 150 150" style="transform: rotate(-90deg)">
                                <circle cx="75" cy="75" r="56" fill="none" stroke="#f1f5f9" stroke-width="18" />
                                <circle
                                    v-for="seg in statusSegments"
                                    :key="seg.key"
                                    cx="75"
                                    cy="75"
                                    r="56"
                                    fill="none"
                                    :stroke="seg.color"
                                    stroke-width="18"
                                    :stroke-dasharray="`${seg.dash} ${seg.gap}`"
                                    :stroke-dashoffset="-seg.offset"
                                />
                            </svg>
                            <div class="hrd-donut-center">
                                <strong>{{ data.summary.total }}</strong>
                                <span>Total Staff</span>
                            </div>
                        </div>
                        <div class="hrd-legend">
                            <button type="button" class="hrd-legend__row" @click="goEmployees()">
                                <span class="hrd-legend__dot" style="background: #5b52e5"></span>
                                <span>All Employees</span>
                                <strong>{{ data.summary.total }}</strong>
                                <span class="hrd-legend__pct">100%</span>
                            </button>
                            <button
                                v-for="seg in statusSegments"
                                :key="'leg-' + seg.key"
                                type="button"
                                class="hrd-legend__row"
                                @click="goEmployees({ status: seg.key })"
                            >
                                <span class="hrd-legend__dot" :style="{ background: seg.color }"></span>
                                <span>{{ seg.label }}</span>
                                <strong>{{ seg.count }}</strong>
                                <span class="hrd-legend__pct">{{ pct(seg.count, data.summary.total) }}%</span>
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Workforce Composition & Department Directory -->
            <section class="hrd-grid-5-7">
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="award" :size="16" /> Workforce Mix</h2>
                            <p class="hrd-card__sub">Gender diversity &amp; contract distribution</p>
                        </div>
                    </div>
                    <div class="hrd-card__body">
                        <div style="margin-bottom: 16px">
                            <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: #6c7589; margin-bottom: 8px">
                                Gender Representation
                            </div>
                            <div v-for="g in data.gender_breakdown" :key="g.gender" class="hr-dept-bar-row">
                                <div class="hr-dept-bar-head">
                                    <strong>{{ g.gender }}</strong>
                                    <span>{{ g.count }} ({{ pct(g.count, data.summary.active_headcount) }}%)</span>
                                </div>
                                <div class="hr-bar-track">
                                    <div
                                        class="hr-bar-fill"
                                        :style="{
                                            width: pct(g.count, data.summary.active_headcount) + '%',
                                            background: g.gender === 'FEMALE' ? 'linear-gradient(90deg,#ec4899,#8b5cf6)' : 'linear-gradient(90deg,#4f46e5,#06b6d4)',
                                        }"
                                    ></div>
                                </div>
                            </div>
                        </div>

                        <div>
                            <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: #6c7589; margin-bottom: 8px">
                                Employment Types
                            </div>
                            <div class="hr-pill-group">
                                <button
                                    v-for="t in data.employment_types"
                                    :key="t.type"
                                    type="button"
                                    class="hr-pill-stat"
                                    style="cursor: pointer; text-align: left; border-color: #e4e7ec"
                                    @click="goEmployees({ employment_type: t.type })"
                                >
                                    <span>{{ t.type }}</span>
                                    <strong>{{ t.count }}</strong>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Department Directory -->
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="building" :size="16" /> Department Workforce Directory</h2>
                            <p class="hrd-card__sub">Click any department to filter its employees</p>
                        </div>
                        <RouterLink v-if="can('hr.settings')" to="/hr/settings" class="text-link">Configure →</RouterLink>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Department</th>
                                        <th>Head of Dept (HOD)</th>
                                        <th class="number">Active Staff</th>
                                        <th style="width: 170px">Share</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr
                                        v-for="dept in data.departments"
                                        :key="dept.id"
                                        class="hrd-row-click"
                                        @click="goEmployees({ department_id: dept.id })"
                                    >
                                        <td><strong>{{ dept.name }}</strong><small>{{ dept.code }}</small></td>
                                        <td>{{ dept.hod_name || 'Unassigned' }}</td>
                                        <td class="number"><strong>{{ dept.headcount }}</strong></td>
                                        <td>
                                            <div class="hr-comp-meter">
                                                <div class="hr-comp-track">
                                                    <div class="hr-comp-fill high" :style="{ width: Math.max(dept.share_percent, dept.headcount ? 5 : 0) + '%', background: 'linear-gradient(90deg,#5b52e5,#06b6d4)' }"></div>
                                                </div>
                                                <small style="min-width: 34px; text-align: right; color: #6c7589">{{ dept.share_percent }}%</small>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Recent Hires -->
            <section class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title"><AppIcon name="customer" :size="16" /> Recent Hires &amp; Team Roster</h2>
                        <p class="hrd-card__sub">Click any employee to open their full 360° profile dossier</p>
                    </div>
                    <RouterLink to="/hr/employees" class="text-link">View full directory →</RouterLink>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Employee</th>
                                    <th>Department &amp; Designation</th>
                                    <th>Location</th>
                                    <th>Joined</th>
                                    <th>Profile Health</th>
                                    <th class="number">Base Salary</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!data.recent_hires.length">
                                    <td colspan="7" class="empty-state">No employees onboarded yet.</td>
                                </tr>
                                <tr
                                    v-for="emp in data.recent_hires"
                                    :key="emp.id"
                                    class="hrd-row-click"
                                    @click="router.push(`/hr/employees/${emp.id}`)"
                                >
                                    <td>
                                        <div class="hr-emp-cell">
                                            <div class="hr-avatar">
                                                <img v-if="emp.photo_url" :src="emp.photo_url" :alt="emp.name" />
                                                <template v-else>{{ initials(emp.name) }}</template>
                                            </div>
                                            <div>
                                                <strong>{{ emp.name }}</strong>
                                                <small>{{ emp.employee_code }}</small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <strong>{{ emp.designation_ref?.title || emp.designation || '—' }}</strong>
                                        <small>{{ emp.department?.name || 'Unassigned' }}</small>
                                    </td>
                                    <td>{{ emp.location?.name || '—' }}</td>
                                    <td>{{ emp.joining_date ? emp.joining_date.slice(0, 10) : '—' }}</td>
                                    <td>
                                        <div class="hr-comp-meter">
                                            <div class="hr-comp-track">
                                                <div
                                                    class="hr-comp-fill"
                                                    :class="emp.profile_completion >= 80 ? 'high' : emp.profile_completion >= 50 ? 'mid' : 'low'"
                                                    :style="{ width: (emp.profile_completion || 0) + '%' }"
                                                ></div>
                                            </div>
                                            <small style="color: #6c7589">{{ emp.profile_completion || 0 }}%</small>
                                        </div>
                                    </td>
                                    <td class="number"><strong>{{ fmtMoney(emp.base_salary_minor) }}</strong></td>
                                    <td><span class="status" :class="statusBadge(emp.status)">{{ emp.status }}</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </template>
    </div>
</template>
