<script setup>
import { onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import { can } from '../../services/auth';
import AppIcon from '../../components/common/AppIcon.vue';

const loading = ref(true);
const error = ref('');
const data = ref({
    summary: {
        total: 0,
        active: 0,
        probation: 0,
        suspended: 0,
        exited: 0,
        active_headcount: 0,
        monthly_payroll_minor: 0,
        departments_count: 0,
        alerts_count: 0,
        ess_enabled_count: 0,
    },
    departments: [],
    employment_types: [],
    gender_breakdown: [],
    alerts: [],
    recent_hires: [],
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

const statusBadge = (status) => {
    if (status === 'ACTIVE') return 'success';
    if (status === 'PROBATION') return 'info';
    if (status === 'SUSPENDED') return 'warning';
    return 'danger';
};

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
    <div>
        <section class="hr-hero">
            <div>
                <span class="eyebrow">Human Capital Management</span>
                <h1>HR Executive Command Center</h1>
                <p>Real-time workforce headcount, department structure, compliance expiry alerts, and onboarding overview.</p>
            </div>
            <div class="page-actions">
                <RouterLink v-if="can('hr.manage')" to="/hr/employees?new=1" class="btn with-icon">
                    <AppIcon name="plus" :size="15" /> Onboard Employee
                </RouterLink>
                <RouterLink to="/hr/employees" class="btn secondary with-icon">
                    <AppIcon name="customer" :size="15" /> Employee Directory
                </RouterLink>
                <RouterLink v-if="can('hr.settings')" to="/hr/settings" class="btn secondary with-icon">
                    <AppIcon name="settings" :size="15" /> HR Setup
                </RouterLink>
            </div>
        </section>

        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading panel">
            <span class="spinner dark"></span>
            <span>Loading workforce analytics...</span>
        </div>

        <template v-else>
            <section class="hr-kpi-grid">
                <div class="hr-kpi-card">
                    <div class="metric-icon blue"><AppIcon name="customer" :size="17" /></div>
                    <div class="hr-kpi-copy">
                        <span>Active Workforce</span>
                        <strong>{{ data.summary.active_headcount }}</strong>
                        <small>{{ data.summary.active }} Confirmed · {{ data.summary.probation }} Probation</small>
                    </div>
                </div>
                <div class="hr-kpi-card">
                    <div class="metric-icon green"><AppIcon name="payment" :size="17" /></div>
                    <div class="hr-kpi-copy">
                        <span>Monthly Base Payroll</span>
                        <strong>{{ fmtMoney(data.summary.monthly_payroll_minor) }}</strong>
                        <small>Active base salary + stipends</small>
                    </div>
                </div>
                <div class="hr-kpi-card">
                    <div class="metric-icon violet"><AppIcon name="building" :size="17" /></div>
                    <div class="hr-kpi-copy">
                        <span>Departments</span>
                        <strong>{{ data.summary.departments_count }}</strong>
                        <small>{{ data.summary.ess_enabled_count }} ESS portal accounts</small>
                    </div>
                </div>
                <div class="hr-kpi-card">
                    <div class="metric-icon amber"><AppIcon name="alert" :size="17" /></div>
                    <div class="hr-kpi-copy">
                        <span>Compliance & Alerts</span>
                        <strong>{{ data.summary.alerts_count }}</strong>
                        <small>CNIC, documents, probation, contracts</small>
                    </div>
                </div>
                <div class="hr-kpi-card">
                    <div class="metric-icon blue"><AppIcon name="briefcase" :size="17" /></div>
                    <div class="hr-kpi-copy">
                        <span>Total Records</span>
                        <strong>{{ data.summary.total }}</strong>
                        <small>{{ data.summary.exited }} Exited · {{ data.summary.suspended }} Suspended</small>
                    </div>
                </div>
            </section>

            <section class="hr-grid-2">
                <!-- Department Headcount -->
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Workforce by Department</h2>
                            <p>Active headcount distribution and Head of Department (HOD) assignment</p>
                        </div>
                        <RouterLink v-if="can('hr.settings')" to="/hr/settings" class="text-link">Manage departments →</RouterLink>
                    </div>
                    <div v-if="!data.departments.length" class="empty-state">
                        <strong>No departments configured</strong>
                        <span>Create organizational departments in HR Setup.</span>
                    </div>
                    <div v-else>
                        <div v-for="dept in data.departments" :key="dept.id" class="hr-dept-bar-row">
                            <div class="hr-dept-bar-head">
                                <div>
                                    <strong>{{ dept.name }}</strong>
                                    <span style="margin-left: 8px">{{ dept.code }}</span>
                                    <span v-if="dept.hod_name" style="margin-left: 8px">· HOD: {{ dept.hod_name }}</span>
                                </div>
                                <div>
                                    <strong>{{ dept.headcount }}</strong>
                                    <span style="margin-left: 6px">({{ dept.share_percent }}%)</span>
                                </div>
                            </div>
                            <div class="hr-bar-track">
                                <div class="hr-bar-fill" :style="{ width: Math.max(dept.share_percent, dept.headcount ? 4 : 0) + '%' }"></div>
                            </div>
                        </div>
                    </div>

                    <div style="margin-top: 18px; padding-top: 14px; border-top: 1px solid #f0f2f5">
                        <div class="panel-head" style="margin-bottom: 10px">
                            <div>
                                <h2>Employment Mix & Diversity</h2>
                                <p>Breakdown across active staff</p>
                            </div>
                        </div>
                        <div class="hr-pill-group">
                            <div v-for="item in data.employment_types" :key="item.type" class="hr-pill-stat">
                                <span>{{ item.type }}</span>
                                <strong>{{ item.count }}</strong>
                            </div>
                            <div v-for="g in data.gender_breakdown" :key="g.gender" class="hr-pill-stat">
                                <span>{{ g.gender }}</span>
                                <strong>{{ g.count }}</strong>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Expiry & Compliance Alerts -->
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Action Required & Expiry Alerts</h2>
                            <p>Upcoming CNIC/document expiries (45 days), probation confirmations, and contract renewals</p>
                        </div>
                        <span class="attention-count">{{ data.alerts.length }}</span>
                    </div>
                    <div v-if="!data.alerts.length" class="healthy-stock">
                        <span>✓</span>
                        <div style="margin-left: 10px">
                            <strong>All HR compliance items are up to date</strong>
                            <small>No expiring CNICs, documents, contracts, or pending confirmations.</small>
                        </div>
                    </div>
                    <div v-else style="max-height: 380px; overflow: auto">
                        <div v-for="(alert, idx) in data.alerts" :key="idx" class="hr-alert-item" :class="alert.severity">
                            <div class="hr-alert-meta">
                                <strong>{{ alert.employee_name }} ({{ alert.employee_code }})</strong>
                                <span>{{ alert.title }} · Due {{ alert.due_date }}</span>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px">
                                <span
                                    class="status"
                                    :class="alert.severity === 'EXPIRED' || alert.severity === 'CRITICAL' ? 'danger' : 'warning'"
                                >
                                    {{ alert.days_left < 0 ? `${Math.abs(alert.days_left)}d overdue` : `${alert.days_left}d left` }}
                                </span>
                                <RouterLink :to="`/hr/employees/${alert.employee_id}`" class="btn secondary" style="padding: 5px 8px; font-size: 10px">
                                    Open
                                </RouterLink>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Recent Hires -->
            <section class="panel table-panel">
                <div class="panel-head">
                    <div>
                        <h2>Recent Hires & Team Roster</h2>
                        <p>Latest onboarded staff with department, location, and compensation details</p>
                    </div>
                    <RouterLink to="/hr/employees" class="text-link">View all employees →</RouterLink>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Department & Designation</th>
                                <th>Location</th>
                                <th>Type</th>
                                <th>Joining Date</th>
                                <th class="number">Base Salary</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!data.recent_hires.length">
                                <td colspan="8" class="empty-state">No employees found yet. Click "Onboard Employee" to add your first team member.</td>
                            </tr>
                            <tr v-for="emp in data.recent_hires" :key="emp.id">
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
                                <td>{{ emp.employment_type }}</td>
                                <td>{{ emp.joining_date ? emp.joining_date.slice(0, 10) : '—' }}</td>
                                <td class="number"><strong>{{ fmtMoney(emp.base_salary_minor) }}</strong></td>
                                <td><span class="status" :class="statusBadge(emp.status)">{{ emp.status }}</span></td>
                                <td class="number">
                                    <RouterLink :to="`/hr/employees/${emp.id}`" class="btn secondary" style="padding: 5px 9px; font-size: 10px">
                                        360° Profile
                                    </RouterLink>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>
    </div>
</template>
