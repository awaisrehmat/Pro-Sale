<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';

const loading = ref(true);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const emp = ref(null);
const activeTab = ref('overview'); // overview | attendance | leaves | docs

const attendance = ref({ records: [], adjustments: [] });
const leaves = ref({ year: new Date().getFullYear(), balances: [], requests: [] });
const discipline = ref({ warnings: [], evaluations: [] });
const finalSettlements = ref([]);
const fuelData = ref({ quota: null, bills: [] });
const showEssFuelModal = ref(false);
const essFuelForm = reactive({
    bill_date: new Date().toISOString().slice(0, 10),
    receipt_no: '',
    station: '',
    odometer_km: '',
    liters: 20,
    amount: '',
    narration: '',
});
const ackModal = reactive({
    open: false,
    kind: 'warning', // warning | evaluation
    target: null,
    remarks: '',
});

const showAdjModal = ref(false);
const adjForm = reactive({
    attendance_date: new Date().toISOString().slice(0, 10),
    adjustment_type: 'BOTH',
    requested_check_in: '09:00',
    requested_check_out: '18:00',
    reason: '',
});

const showLeaveModal = ref(false);
const leaveForm = reactive({
    leave_type_id: '',
    from_date: new Date().toISOString().slice(0, 10),
    to_date: new Date().toISOString().slice(0, 10),
    is_half_day: false,
    reason: '',
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtDate = (d) => (d ? String(d).slice(0, 10) : '—');
const fmtTime = (t) => (t ? String(t).slice(11, 16) || String(t).slice(0, 5) : '—');

const eligibleLeaveTypes = computed(() =>
    (leaves.value.balances || [])
        .map((b) => ({
            id: b.leave_type_id,
            code: b.leave_type?.code,
            name: b.leave_type?.name,
            remaining: Number(b.remaining_days ?? b.allocated_days - b.used_days),
        }))
        .filter((x) => x.id)
);

const attStatusBadge = (s) => {
    if (s === 'P' || s === 'E') return 'success';
    if (s === 'L' || s === 'HD') return 'warning';
    if (s === 'A') return 'danger';
    if (s === 'H' || s === 'WO' || s === 'LE') return 'info';
    return 'neutral';
};

const reqBadge = (s) =>
    s === 'APPROVED' ? 'success' : s === 'REJECTED' || s === 'CANCELLED' ? 'danger' : 'warning';

async function loadAll() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/hr/me');
        emp.value = res.data.data;

        const [attRes, lvRes, discRes, fsRes, fuelRes] = await Promise.all([
            api.get('/hr/me/attendance').catch(() => ({ data: { data: { records: [], adjustments: [] } } })),
            api.get('/hr/me/leaves').catch(() => ({ data: { data: { year: new Date().getFullYear(), balances: [], requests: [] } } })),
            api.get('/hr/me/discipline').catch(() => ({ data: { data: { warnings: [], evaluations: [] } } })),
            api.get('/hr/me/final-settlements').catch(() => ({ data: { data: [] } })),
            api.get('/hr/me/fuel').catch(() => ({ data: { data: { quota: null, bills: [] } } })),
        ]);
        attendance.value = attRes.data.data || { records: [], adjustments: [] };
        leaves.value = lvRes.data.data || { year: new Date().getFullYear(), balances: [], requests: [] };
        discipline.value = discRes.data.data || { warnings: [], evaluations: [] };
        finalSettlements.value = fsRes.data.data || [];
        fuelData.value = fuelRes.data.data || { quota: null, bills: [] };
    } catch (e) {
        error.value = e.response?.data?.message || 'Your user account is not linked to an employee profile yet.';
    } finally {
        loading.value = false;
    }
}

async function openMyPayslip(item) {
    try {
        const res = await api.get(`/hr/me/payslips/${item.id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open payslip PDF.';
    }
}

async function openEssWarningPdf(w) {
    try {
        const res = await api.get(`/hr/me/warnings/${w.id}/letter/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open warning letter PDF.';
    }
}

async function openEssEvalPdf(ev) {
    try {
        const res = await api.get(`/hr/me/evaluations/${ev.id}/report/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open appraisal scorecard PDF.';
    }
}

async function openEssSettlementPdf(fs, kind = 'statement') {
    const endpoint =
        kind === 'experience'
            ? `/hr/me/final-settlements/${fs.id}/experience-letter/pdf`
            : `/hr/me/final-settlements/${fs.id}/statement/pdf`;
    try {
        const res = await api.get(endpoint, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open final settlement document PDF.';
    }
}

async function openEssFuelPdf(bill) {
    try {
        const res = await api.get(`/hr/me/fuel/bills/${bill.id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }));
        window.open(url, '_blank');
    } catch {
        error.value = 'Unable to open fuel voucher PDF.';
    }
}

async function submitEssFuelBill() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await api.post('/hr/me/fuel/bills', {
            bill_date: essFuelForm.bill_date,
            narration: essFuelForm.narration || null,
            items: [
                {
                    receipt_no: essFuelForm.receipt_no || null,
                    station: essFuelForm.station || null,
                    odometer_km: essFuelForm.odometer_km ? Number(essFuelForm.odometer_km) : null,
                    liters: essFuelForm.liters ? Number(essFuelForm.liters) : null,
                    amount: essFuelForm.amount ? Number(essFuelForm.amount) : null,
                },
            ],
        });
        notice.value = res.data.message || 'Fuel claim submitted.';
        showEssFuelModal.value = false;
        essFuelForm.receipt_no = '';
        essFuelForm.narration = '';
        const fuelRes = await api.get('/hr/me/fuel');
        fuelData.value = fuelRes.data.data || { quota: null, bills: [] };
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to submit fuel claim.';
    } finally {
        busy.value = false;
    }
}

function promptEssAcknowledge(kind, item) {
    ackModal.kind = kind;
    ackModal.target = item;
    ackModal.remarks = '';
    ackModal.open = true;
}

async function submitEssAcknowledge() {
    if (!ackModal.target) return;
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        if (ackModal.kind === 'warning') {
            const res = await api.post(`/hr/me/warnings/${ackModal.target.id}/acknowledge`, {
                employee_response: ackModal.remarks || null,
            });
            notice.value = res.data.message || 'Warning letter acknowledged.';
        } else {
            const res = await api.post(`/hr/me/evaluations/${ackModal.target.id}/acknowledge`, {
                employee_comments: ackModal.remarks || null,
            });
            notice.value = res.data.message || 'Performance appraisal acknowledged.';
        }
        ackModal.open = false;
        const discRes = await api.get('/hr/me/discipline');
        discipline.value = discRes.data.data || { warnings: [], evaluations: [] };
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to record acknowledgement.';
    } finally {
        busy.value = false;
    }
}

async function submitTimeAdjustment() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            attendance_date: adjForm.attendance_date,
            adjustment_type: adjForm.adjustment_type,
            requested_check_in: adjForm.adjustment_type !== 'CHECK_OUT' ? adjForm.requested_check_in : null,
            requested_check_out: adjForm.adjustment_type !== 'CHECK_IN' ? adjForm.requested_check_out : null,
            reason: adjForm.reason,
        };
        const res = await api.post('/hr/me/time-adjustments', payload);
        notice.value = res.data.message || 'Time adjustment submitted for approval.';
        showAdjModal.value = false;
        adjForm.reason = '';
        const attRes = await api.get('/hr/me/attendance');
        attendance.value = attRes.data.data;
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to submit time adjustment.';
    } finally {
        busy.value = false;
    }
}

async function submitLeaveRequest() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const payload = {
            leave_type_id: Number(leaveForm.leave_type_id),
            from_date: leaveForm.from_date,
            to_date: leaveForm.is_half_day ? leaveForm.from_date : leaveForm.to_date,
            is_half_day: leaveForm.is_half_day,
            reason: leaveForm.reason,
        };
        const res = await api.post('/hr/me/leaves', payload);
        notice.value = res.data.message || 'Leave application submitted.';
        showLeaveModal.value = false;
        leaveForm.reason = '';
        const lvRes = await api.get('/hr/me/leaves');
        leaves.value = lvRes.data.data;
    } catch (e) {
        const errs = e.response?.data?.errors;
        error.value = errs ? Object.values(errs).flat().join(' ') : e.response?.data?.message || 'Unable to submit leave request.';
    } finally {
        busy.value = false;
    }
}

onMounted(loadAll);
</script>

<template>
    <div class="hrms-page">
        <div class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="customer" :size="20" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">My HR Portal</h1>
                    <p class="hrd-toolbar__sub">Your employment dossier, monthly payslips, attendance logs, time adjustments, leave applications &amp; loans</p>
                </div>
            </div>
            <div v-if="emp" class="hrd-toolbar__actions">
                <button type="button" class="hrd-btn-ghost" @click="showAdjModal = true"><AppIcon name="calendar" :size="14" /> Request Time Correction</button>
                <button type="button" class="hrd-btn-primary" @click="showLeaveModal = true"><AppIcon name="plus" :size="14" /> Apply for Leave</button>
            </div>
        </div>

        <div v-if="notice" class="success-message">{{ notice }}</div>
        <div v-if="error && emp" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading panel">
            <span class="spinner dark"></span>
            <span>Loading your employee profile...</span>
        </div>

        <div v-else-if="!emp" class="panel empty-state">
            <strong>{{ error || 'No employee profile linked to your login.' }}</strong>
            <span>Ask your HR administrator to link your user login to your employee record.</span>
        </div>

        <template v-else>
            <!-- Identity Hero -->
            <section class="hr-profile-banner">
                <div class="hr-profile-identity">
                    <div class="hr-avatar lg">
                        <img v-if="emp.photo_url" :src="emp.photo_url" :alt="emp.name" />
                        <template v-else>{{ emp.name.slice(0, 2).toUpperCase() }}</template>
                    </div>
                    <div>
                        <span class="eyebrow" style="color: #7dd3fc">{{ emp.employee_code }} · {{ emp.status }}</span>
                        <h1>{{ emp.name }}</h1>
                        <p>{{ emp.designation_ref?.title || emp.designation }} · {{ emp.department?.name || 'General' }} · {{ emp.location?.name || '' }}</p>
                        <div class="hr-profile-badges">
                            <span v-if="emp.shift">Shift: {{ emp.shift.name }} ({{ emp.shift.start_time }}–{{ emp.shift.end_time }})</span>
                            <span v-if="emp.reporting_manager">Reports to: {{ emp.reporting_manager.name }}</span>
                            <span>Joined: {{ fmtDate(emp.joining_date) }}</span>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Portal Tabs -->
            <div class="ep-pills">
                <button type="button" :class="{ active: activeTab === 'overview' }" @click="activeTab = 'overview'">Payslips &amp; Overview</button>
                <button type="button" :class="{ active: activeTab === 'attendance' }" @click="activeTab = 'attendance'">My Attendance ({{ attendance.records.length }})</button>
                <button type="button" :class="{ active: activeTab === 'leaves' }" @click="activeTab = 'leaves'">My Leaves ({{ leaves.requests.length }})</button>
                <button type="button" :class="{ active: activeTab === 'discipline' }" @click="activeTab = 'discipline'">
                    Appraisals &amp; Notices ({{ discipline.evaluations.length + discipline.warnings.length }})
                </button>
                <button type="button" :class="{ active: activeTab === 'fuel' }" @click="activeTab = 'fuel'">
                    My Fuel ({{ fuelData.bills.length }})
                </button>
                <button type="button" :class="{ active: activeTab === 'docs' }" @click="activeTab = 'docs'">Documents &amp; Loans</button>
            </div>

            <!-- TAB 1: Overview & Payslips -->
            <section v-if="activeTab === 'overview'" class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">My Monthly Payslips</h2>
                        <p class="hrd-card__sub">Download official FPDF payslips for your posted salary runs</p>
                    </div>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div v-if="!emp.payroll_items?.length" class="empty-state">No payroll slips available yet.</div>
                    <div v-else class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Run</th>
                                    <th>Period</th>
                                    <th class="number">Gross</th>
                                    <th class="number">Net Salary</th>
                                    <th>Payout Status</th>
                                    <th class="number">PDF</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in emp.payroll_items" :key="p.id">
                                    <td><strong>{{ p.payroll_run?.run_number }}</strong></td>
                                    <td>{{ p.payroll_run ? `${p.payroll_run.period_year}-${String(p.payroll_run.period_month).padStart(2, '0')}` : '—' }}</td>
                                    <td class="number">{{ fmtMoney(p.gross_salary_minor) }}</td>
                                    <td class="number"><strong>{{ fmtMoney(p.net_salary_minor) }}</strong></td>
                                    <td><span class="status" :class="p.payout_status === 'DISTRIBUTED' ? 'success' : p.payout_status === 'HELD' ? 'warning' : 'info'">{{ p.payout_status || 'POSTED' }}</span></td>
                                    <td class="number">
                                        <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openMyPayslip(p)">
                                            <AppIcon name="print" :size="13" /> Payslip PDF
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- TAB 2: My Attendance & Time Adjustments -->
            <div v-if="activeTab === 'attendance'" style="display: grid; gap: 16px">
                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">Recent Attendance Log</h2>
                            <p class="hrd-card__sub">Last 45 days of recorded check-ins, check-outs, and shift status</p>
                        </div>
                        <button type="button" class="hrd-btn-primary" @click="showAdjModal = true"><AppIcon name="plus" :size="14" /> Request Time Correction</button>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!attendance.records.length" class="empty-state">No attendance records logged yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Status</th>
                                        <th>Check In</th>
                                        <th>Check Out</th>
                                        <th class="number">Late (m)</th>
                                        <th class="number">Worked (m)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="r in attendance.records" :key="r.id">
                                        <td><strong>{{ fmtDate(r.attendance_date) }}</strong></td>
                                        <td><span class="status" :class="attStatusBadge(r.status)">{{ r.status }}</span></td>
                                        <td><span class="att-time-pill in">{{ fmtTime(r.check_in) }}</span></td>
                                        <td><span class="att-time-pill out">{{ fmtTime(r.check_out) }}</span></td>
                                        <td class="number">{{ r.late_minutes || 0 }}</td>
                                        <td class="number">{{ r.worked_minutes || 0 }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">My Time Adjustment Requests</h2>
                            <p class="hrd-card__sub">Track Manager &amp; HR approval status on missed-punch requests</p>
                        </div>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!attendance.adjustments.length" class="empty-state">No time adjustment requests submitted yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead><tr><th>Date</th><th>Type</th><th>Requested</th><th>Reason</th><th>Status</th></tr></thead>
                                <tbody>
                                    <tr v-for="a in attendance.adjustments" :key="a.id">
                                        <td><strong>{{ fmtDate(a.attendance_date) }}</strong></td>
                                        <td>{{ a.adjustment_type }}</td>
                                        <td>{{ a.requested_check_in || '—' }} / {{ a.requested_check_out || '—' }}</td>
                                        <td>{{ a.reason }}</td>
                                        <td><span class="status" :class="reqBadge(a.status)">{{ a.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>

            <!-- TAB 3: My Leaves & Balances -->
            <div v-if="activeTab === 'leaves'" style="display: grid; gap: 16px">
                <div class="ep-salary-tiles" v-if="leaves.balances.length">
                    <div v-for="b in leaves.balances" :key="b.id" class="ep-sal-tile indigo">
                        <span>{{ b.leave_type?.name || b.leave_type?.code }} ({{ leaves.year }})</span>
                        <strong>{{ Number(b.remaining_days ?? b.allocated_days - b.used_days) }} days left</strong>
                        <small style="color: var(--hr-muted)">Allocated {{ b.allocated_days }} · Used {{ b.used_days }}</small>
                    </div>
                </div>

                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">My Leave Applications</h2>
                            <p class="hrd-card__sub">Submit new leave applications and track HOD → HR approvals</p>
                        </div>
                        <button type="button" class="hrd-btn-primary" @click="showLeaveModal = true"><AppIcon name="plus" :size="14" /> Apply for Leave</button>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!leaves.requests.length" class="empty-state">No leave applications submitted yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead><tr><th>Ref #</th><th>Leave Type</th><th>Dates</th><th class="number">Days</th><th>Reason</th><th>Status</th></tr></thead>
                                <tbody>
                                    <tr v-for="lv in leaves.requests" :key="lv.id">
                                        <td><strong>{{ lv.request_number }}</strong></td>
                                        <td>{{ lv.leave_type?.name || '—' }}</td>
                                        <td>{{ fmtDate(lv.from_date) }} → {{ fmtDate(lv.to_date) }}</td>
                                        <td class="number"><strong>{{ lv.total_days }}</strong></td>
                                        <td>{{ lv.reason }}</td>
                                        <td><span class="status" :class="reqBadge(lv.status)">{{ lv.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>

            <!-- TAB: My Performance Appraisals & Disciplinary Notices -->
            <div v-if="activeTab === 'discipline'" style="display: grid; gap: 16px">
                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">My Performance Appraisals</h2>
                            <p class="hrd-card__sub">Finalized KPI scorecards, overall ratings, and employee acknowledgement</p>
                        </div>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!discipline.evaluations.length" class="empty-state">No finalized performance appraisals shared yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Ref #</th>
                                        <th>Review Cycle</th>
                                        <th>Reviewer</th>
                                        <th>Score &amp; Grade</th>
                                        <th>Status</th>
                                        <th class="number">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="ev in discipline.evaluations" :key="ev.id">
                                        <td><strong>{{ ev.evaluation_number }}</strong><small>{{ fmtDate(ev.evaluation_date) }}</small></td>
                                        <td><strong>{{ ev.cycle_label }}</strong><small>{{ ev.review_type }}</small></td>
                                        <td>{{ ev.reviewer?.name || 'HR Committee' }}</td>
                                        <td>
                                            <strong>{{ Number(ev.overall_score_percent || 0).toFixed(1) }}%</strong>
                                            <small>{{ String(ev.grade || '').replaceAll('_', ' ') }}</small>
                                        </td>
                                        <td><span class="status" :class="ev.status === 'ACKNOWLEDGED' ? 'success' : 'info'">{{ ev.status }}</span></td>
                                        <td class="number">
                                            <div class="row-actions" style="justify-content: flex-end">
                                                <button
                                                    v-if="ev.status === 'FINALIZED'"
                                                    type="button"
                                                    class="hrd-btn-primary"
                                                    style="padding: 5px 11px"
                                                    @click="promptEssAcknowledge('evaluation', ev)"
                                                >
                                                    Acknowledge
                                                </button>
                                                <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openEssEvalPdf(ev)">
                                                    <AppIcon name="print" :size="13" /> Scorecard PDF
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">My Disciplinary Notices</h2>
                            <p class="hrd-card__sub">Official warning letters and your written response / acknowledgement</p>
                        </div>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!discipline.warnings.length" class="empty-state">You have a clean disciplinary record — no warnings on file.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Warning #</th>
                                        <th>Stage</th>
                                        <th>Subject</th>
                                        <th>Issue Date</th>
                                        <th>Status</th>
                                        <th class="number">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="w in discipline.warnings" :key="w.id">
                                        <td><strong>{{ w.warning_number }}</strong></td>
                                        <td>
                                            <span class="status" :class="w.warning_level === 'FINAL_TERMINATION' ? 'danger' : w.warning_level === 'SECOND' ? 'info' : 'warning'">
                                                {{ String(w.warning_level || '').replaceAll('_', ' ') }}
                                            </span>
                                        </td>
                                        <td><strong>{{ w.subject }}</strong><small>{{ w.warning_reason?.name || 'General' }}</small></td>
                                        <td>{{ fmtDate(w.issue_date) }}</td>
                                        <td><span class="status" :class="w.status === 'ACKNOWLEDGED' ? 'success' : w.status === 'REVOKED' ? 'neutral' : 'warning'">{{ w.status }}</span></td>
                                        <td class="number">
                                            <div class="row-actions" style="justify-content: flex-end">
                                                <button
                                                    v-if="w.status === 'ISSUED'"
                                                    type="button"
                                                    class="hrd-btn-primary"
                                                    style="padding: 5px 11px"
                                                    @click="promptEssAcknowledge('warning', w)"
                                                >
                                                    Acknowledge
                                                </button>
                                                <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openEssWarningPdf(w)">
                                                    <AppIcon name="print" :size="13" /> Letter PDF
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>

            <!-- TAB: My Fuel Quota & Claims -->
            <div v-if="activeTab === 'fuel'" style="display: grid; gap: 16px">
                <div v-if="fuelData.quota" class="ep-salary-tiles" style="margin-bottom: 0">
                    <div class="ep-sal-tile indigo">
                        <span>Monthly Fuel Quota</span>
                        <strong>{{ fuelData.quota.allowed_liters }} L {{ fuelData.quota.fuel_type }}</strong>
                        <small>{{ fuelData.quota.vehicle_number || 'No vehicle linked' }}</small>
                    </div>
                    <div class="ep-sal-tile green">
                        <span>Remaining Quota</span>
                        <strong>{{ fuelData.quota.remaining_liters }} L</strong>
                        <small>Used {{ fuelData.quota.used_liters }} L in active session</small>
                    </div>
                    <div class="ep-sal-tile">
                        <span>Live Market Rate</span>
                        <strong>{{ fmtMoney(fuelData.quota.rate_per_liter_minor) }} / L</strong>
                        <small>Est. Value {{ fmtMoney(fuelData.quota.monthly_value_minor) }}</small>
                    </div>
                </div>

                <section class="hrd-card" style="margin-bottom: 0">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title">My Fuel Claims &amp; Bills</h2>
                            <p class="hrd-card__sub">Submit pump receipts against your monthly quota and download claim vouchers</p>
                        </div>
                        <button type="button" class="hrd-btn-primary" @click="showEssFuelModal = true">
                            <AppIcon name="plus" :size="14" /> Submit Fuel Claim
                        </button>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!fuelData.bills.length" class="empty-state">No fuel claims submitted yet.</div>
                        <div v-else class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Bill #</th>
                                        <th>Date</th>
                                        <th>Fuel</th>
                                        <th class="number">Liters</th>
                                        <th class="number">Amount</th>
                                        <th>Status</th>
                                        <th class="number">PDF</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="fb in fuelData.bills" :key="fb.id">
                                        <td><strong>{{ fb.bill_number }}</strong></td>
                                        <td>{{ fmtDate(fb.bill_date) }}</td>
                                        <td>{{ fb.fuel_type }}</td>
                                        <td class="number">{{ Number(fb.total_liters).toFixed(2) }} L</td>
                                        <td class="number"><strong>{{ fmtMoney(fb.total_amount_minor) }}</strong></td>
                                        <td><span class="status" :class="fb.status === 'PAID' || fb.status === 'APPROVED' ? 'success' : fb.status === 'REJECTED' ? 'danger' : 'warning'">{{ fb.status }}</span></td>
                                        <td class="number">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 4px 9px" @click="openEssFuelPdf(fb)">
                                                <AppIcon name="print" :size="13" /> Voucher
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>

            <!-- TAB 4: My Documents & Loans -->
            <section v-if="activeTab === 'docs'" class="hrd-card">
                <div class="hrd-card__head">
                    <div>
                        <h2 class="hrd-card__title">My Documents, Loans &amp; Salary Advances</h2>
                        <p class="hrd-card__sub">HR documents on file and active loan/advance remaining balances</p>
                    </div>
                </div>
                <div class="hrd-card__body hrd-card__body--flush">
                    <div v-if="!emp.documents?.length && !emp.loans?.length && !finalSettlements.length" class="empty-state">No documents, loans, or advances on file.</div>
                    <div v-else class="table-wrap">
                        <table>
                            <thead><tr><th>Category</th><th>Detail</th><th>Remaining / Action</th><th>Status</th></tr></thead>
                            <tbody>
                                <tr v-for="fs in finalSettlements" :key="'fs' + fs.id">
                                    <td><span class="status warning">FINAL SETTLEMENT</span></td>
                                    <td>
                                        <strong>{{ fs.settlement_number }} ({{ fs.exit_type }})</strong>
                                        <small>LWD {{ fmtDate(fs.last_working_date) }} · Net {{ fmtMoney(fs.net_payable_minor) }}</small>
                                    </td>
                                    <td>
                                        <div class="row-actions">
                                            <button type="button" class="hrd-btn-ghost" style="padding: 5px 10px" @click="openEssSettlementPdf(fs, 'statement')">
                                                <AppIcon name="print" :size="13" /> Statement PDF
                                            </button>
                                            <button
                                                v-if="fs.status === 'APPROVED' || fs.status === 'PAID'"
                                                type="button"
                                                class="hrd-btn-ghost"
                                                style="padding: 5px 10px"
                                                @click="openEssSettlementPdf(fs, 'experience')"
                                            >
                                                <AppIcon name="award" :size="13" /> Experience Certificate
                                            </button>
                                        </div>
                                    </td>
                                    <td><span class="status" :class="fs.status === 'PAID' ? 'success' : fs.status === 'APPROVED' ? 'info' : 'warning'">{{ fs.status }}</span></td>
                                </tr>
                                <tr v-for="doc in emp.documents" :key="'d' + doc.id">
                                    <td><span class="status info">{{ doc.document_type }}</span></td>
                                    <td><strong>{{ doc.title }}</strong><small>{{ doc.original_filename }}</small></td>
                                    <td>
                                        <a v-if="doc.file_url" :href="doc.file_url" target="_blank" class="hrd-btn-ghost" style="padding: 5px 10px">
                                            <AppIcon name="download" :size="13" /> Open File
                                        </a>
                                    </td>
                                    <td><span class="status success">ON FILE</span></td>
                                </tr>
                                <tr v-for="ln in emp.loans" :key="'l' + ln.id">
                                    <td>
                                        <span class="status" :class="ln.loan_type === 'SALARY_ADVANCE' ? 'warning' : 'info'">
                                            {{ ln.loan_type === 'SALARY_ADVANCE' ? 'SALARY ADVANCE' : 'LOAN' }}
                                        </span>
                                    </td>
                                    <td>
                                        <strong>{{ ln.loan_number }}</strong>
                                        <small>Principal {{ fmtMoney(ln.principal_minor) }} · Mode: {{ ln.repayment_mode || 'SALARY' }}</small>
                                    </td>
                                    <td><strong>Remaining: {{ fmtMoney(ln.remaining_minor) }}</strong></td>
                                    <td><span class="status" :class="ln.status === 'SETTLED' ? 'success' : ln.status === 'REVERSED' ? 'danger' : 'info'">{{ ln.status }}</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </template>

        <!-- Modal: Request Time Adjustment -->
        <div v-if="showAdjModal" class="modal-backdrop" @click.self="showAdjModal = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Self-Service Attendance</span><strong>Request Time Correction</strong></div>
                    <button type="button" class="icon-only secondary" @click="showAdjModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitTimeAdjustment">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Date *</label><input v-model="adjForm.attendance_date" type="date" required /></div>
                        <div class="field">
                            <label>Correction Type *</label>
                            <select v-model="adjForm.adjustment_type">
                                <option value="BOTH">Both Check-In &amp; Out</option>
                                <option value="CHECK_IN">Check-In Only</option>
                                <option value="CHECK_OUT">Check-Out Only</option>
                            </select>
                        </div>
                        <div v-if="adjForm.adjustment_type !== 'CHECK_OUT'" class="field"><label>Requested Check-In *</label><input v-model="adjForm.requested_check_in" type="time" required /></div>
                        <div v-if="adjForm.adjustment_type !== 'CHECK_IN'" class="field"><label>Requested Check-Out *</label><input v-model="adjForm.requested_check_out" type="time" required /></div>
                        <div class="field" style="grid-column: span 2"><label>Reason *</label><textarea v-model="adjForm.reason" rows="3" required placeholder="e.g. Missed biometric punch due to client visit"></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showAdjModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Submitting…' : 'Submit Request' }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal: Apply for Leave -->
        <div v-if="showLeaveModal" class="modal-backdrop" @click.self="showLeaveModal = false">
            <div class="detail-modal" style="max-width: 520px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Self-Service Leave</span><strong>Apply for Leave</strong></div>
                    <button type="button" class="icon-only secondary" @click="showLeaveModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitLeaveRequest">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field" style="grid-column: span 2">
                            <label>Leave Type *</label>
                            <select v-model="leaveForm.leave_type_id" required>
                                <option value="">Select leave type</option>
                                <option v-for="lt in eligibleLeaveTypes" :key="lt.id" :value="lt.id">
                                    {{ lt.name }} ({{ lt.code }}) — {{ lt.remaining }} days remaining
                                </option>
                            </select>
                        </div>
                        <div class="field"><label>From Date *</label><input v-model="leaveForm.from_date" type="date" required /></div>
                        <div class="field"><label>To Date *</label><input v-model="leaveForm.to_date" type="date" :disabled="leaveForm.is_half_day" required /></div>
                        <div class="field" style="grid-column: span 2">
                            <label style="display: inline-flex; align-items: center; gap: 7px; cursor: pointer">
                                <input v-model="leaveForm.is_half_day" type="checkbox" style="width: auto" />
                                Half-Day Leave (0.5 day)
                            </label>
                        </div>
                        <div class="field" style="grid-column: span 2"><label>Reason *</label><textarea v-model="leaveForm.reason" rows="3" required placeholder="Brief reason for leave"></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end">
                        <button type="button" class="hrd-btn-ghost" @click="showLeaveModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Submitting…' : 'Submit Leave Application' }}</button>
                    </div>
                </form>
            </div>
        </div>
        <!-- Modal: ESS Acknowledge Warning / Evaluation -->
        <div v-if="ackModal.open" class="modal-backdrop" @click.self="ackModal.open = false">
            <div class="detail-modal" style="max-width: 500px">
                <div class="modal-toolbar">
                    <div>
                        <span class="eyebrow">Employee Acknowledgement</span>
                        <strong>{{ ackModal.kind === 'warning' ? 'Acknowledge Warning Letter' : 'Acknowledge Performance Appraisal' }}</strong>
                    </div>
                    <button type="button" class="icon-only secondary" @click="ackModal.open = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitEssAcknowledge">
                    <div class="field">
                        <label>{{ ackModal.kind === 'warning' ? 'Your Written Response / Remarks (Optional)' : 'Your Appraisal Comments (Optional)' }}</label>
                        <textarea
                            v-model="ackModal.remarks"
                            rows="3"
                            placeholder="Add any feedback or remarks to attach to your official record..."
                        ></textarea>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 12px">
                        <button type="button" class="hrd-btn-ghost" @click="ackModal.open = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Submitting...' : 'Confirm Acknowledgement' }}</button>
                    </div>
                </form>
            </div>
        </div>
        <!-- Modal: ESS Submit Fuel Claim -->
        <div v-if="showEssFuelModal" class="modal-backdrop" @click.self="showEssFuelModal = false">
            <div class="detail-modal" style="max-width: 520px">
                <div class="modal-toolbar">
                    <div><span class="eyebrow">Self-Service Fuel</span><strong>Submit Fuel Receipt Claim</strong></div>
                    <button type="button" class="icon-only secondary" @click="showEssFuelModal = false"><AppIcon name="close" :size="14" /></button>
                </div>
                <form class="hr-modal-body" @submit.prevent="submitEssFuelBill">
                    <div class="form-grid" style="grid-template-columns: 1fr 1fr">
                        <div class="field"><label>Bill Date *</label><input v-model="essFuelForm.bill_date" type="date" required /></div>
                        <div class="field"><label>Receipt #</label><input v-model="essFuelForm.receipt_no" placeholder="RCP-881" /></div>
                        <div class="field"><label>Fuel Station</label><input v-model="essFuelForm.station" placeholder="PSO / Shell" /></div>
                        <div class="field"><label>Odometer (KM)</label><input v-model="essFuelForm.odometer_km" type="number" min="0" /></div>
                        <div class="field"><label>Liters *</label><input v-model.number="essFuelForm.liters" type="number" step="0.01" min="0.5" required /></div>
                        <div class="field"><label>Receipt Amount (PKR, optional)</label><input v-model="essFuelForm.amount" type="number" step="0.01" min="0" placeholder="Auto at live rate" /></div>
                        <div class="field" style="grid-column: span 2"><label>Purpose / Narration</label><textarea v-model="essFuelForm.narration" rows="2"></textarea></div>
                    </div>
                    <div class="form-actions" style="justify-content: flex-end; margin-top: 12px">
                        <button type="button" class="hrd-btn-ghost" @click="showEssFuelModal = false">Cancel</button>
                        <button type="submit" class="hrd-btn-primary" :disabled="busy">{{ busy ? 'Submitting...' : 'Submit Claim' }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
