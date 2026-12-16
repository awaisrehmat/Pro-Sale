<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';
import PayrollSessionBar from '../../components/payroll/PayrollSessionBar.vue';

const router = useRouter();
const loading = ref(true);
const error = ref('');
const selectedSessionId = ref(null);

const data = ref({
    summary: {
        active_payroll_staff: 0,
        monthly_base_commitment_minor: 0,
        ytd_gross_minor: 0,
        ytd_net_minor: 0,
        ytd_tax_minor: 0,
        ytd_loan_recovered_minor: 0,
        active_loans_count: 0,
        active_loans_exposure_minor: 0,
        held_salaries_count: 0,
        held_salaries_minor: 0,
        runs_count: 0,
        latest_stage: null,
    },
    monthly_trend: [],
    department_costs: [],
    payment_modes: { bank_count: 0, bank_minor: 0, cash_count: 0, cash_minor: 0 },
    held_items: [],
});

const fmtMoney = (minor) =>
    'PKR ' + Number((minor || 0) / 100).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 0 });

const maxTrendGross = computed(() => Math.max(1, ...(data.value.monthly_trend || []).map((m) => m.gross_minor || 0)));
const maxDeptBase = computed(() => Math.max(1, ...(data.value.department_costs || []).map((d) => d.monthly_base_minor || 0)));

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const params = selectedSessionId.value ? { payroll_session_id: selectedSessionId.value } : {};
        const res = await api.get('/payroll/dashboard', { params });
        data.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load payroll dashboard.';
    } finally {
        loading.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="hrms-page">
        <section class="hrd-toolbar">
            <div class="hrd-toolbar__intro">
                <div class="hrd-toolbar__icon"><AppIcon name="payment" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Payroll Analytics Dashboard</h1>
                    <p class="hrd-toolbar__sub">Monthly payroll commitments, FBR tax withholdings, department costs, loan exposure &amp; held salaries</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/payroll/salaries" class="hrd-btn-ghost"><AppIcon name="customer" :size="14" /> Employee Salaries</RouterLink>
                <RouterLink to="/payroll?tab=adjustments" class="hrd-btn-ghost"><AppIcon name="award" :size="14" /> Pay Components</RouterLink>
                <RouterLink to="/payroll?tab=loans" class="hrd-btn-ghost"><AppIcon name="ledger" :size="14" /> Employee Loans</RouterLink>
                <RouterLink to="/payroll" class="hrd-btn-primary"><AppIcon name="payment" :size="14" /> Open 5-Stage Pipeline</RouterLink>
            </div>
        </section>

        <PayrollSessionBar v-model="selectedSessionId" @changed="load" />

        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading hrd-card">
            <span class="spinner dark"></span>
            <span>Loading payroll intelligence...</span>
        </div>

        <template v-else>
            <!-- 6 KPI Stat Cards -->
            <section class="hrd-kpis">
                <button type="button" class="hrd-kpi hrd-kpi--primary" @click="router.push('/payroll')">
                    <span class="hrd-kpi__icon"><AppIcon name="payment" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.monthly_base_commitment_minor) }}</span>
                        <span class="hrd-kpi__label">Monthly Commitment</span>
                        <span class="hrd-kpi__hint">{{ data.summary.active_payroll_staff }} active payroll staff</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--success" @click="router.push('/payroll')">
                    <span class="hrd-kpi__icon"><AppIcon name="ledger" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.ytd_net_minor) }}</span>
                        <span class="hrd-kpi__label">FY Net Disbursed</span>
                        <span class="hrd-kpi__hint">across {{ data.summary.runs_count }} payroll run(s)</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--indigo" @click="router.push('/payroll')">
                    <span class="hrd-kpi__icon"><AppIcon name="shield" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.ytd_tax_minor) }}</span>
                        <span class="hrd-kpi__label">FY Tax Withheld</span>
                        <span class="hrd-kpi__hint">FBR progressive slabs</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--warning" @click="router.push('/payroll?tab=loans')">
                    <span class="hrd-kpi__icon"><AppIcon name="briefcase" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.active_loans_exposure_minor) }}</span>
                        <span class="hrd-kpi__label">Loan Exposure</span>
                        <span class="hrd-kpi__hint">{{ data.summary.active_loans_count }} active employee loan(s)</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--info" @click="router.push('/payroll?tab=loans')">
                    <span class="hrd-kpi__icon"><AppIcon name="award" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.ytd_loan_recovered_minor) }}</span>
                        <span class="hrd-kpi__label">Loans Recovered</span>
                        <span class="hrd-kpi__hint">via monthly payroll runs</span>
                    </span>
                </button>
                <button type="button" class="hrd-kpi hrd-kpi--danger" @click="router.push('/payroll?stage=pending')">
                    <span class="hrd-kpi__icon"><AppIcon name="alert" :size="19" /></span>
                    <span class="hrd-kpi__meta">
                        <span class="hrd-kpi__value">{{ fmtMoney(data.summary.held_salaries_minor) }}</span>
                        <span class="hrd-kpi__label">Held Salaries</span>
                        <span class="hrd-kpi__hint">{{ data.summary.held_salaries_count }} employee(s) awaiting release</span>
                    </span>
                </button>
            </section>

            <!-- Monthly Payroll Trend + Bank vs Cash Split -->
            <section class="hrd-grid-8-4">
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="report" :size="16" /> Monthly Payroll Trend (Gross vs Net)</h2>
                            <p class="hrd-card__sub">Fiscal year salary runs posted &amp; distributed</p>
                        </div>
                    </div>
                    <div class="hrd-card__body">
                        <div v-if="!data.monthly_trend.length" class="empty-state" style="padding: 36px">
                            <strong>No payroll runs generated in the current Fiscal Year yet</strong>
                            <span>Click "Open 5-Stage Pipeline" to generate your first monthly payroll run.</span>
                        </div>
                        <div v-else class="hrd-movement-chart" :style="{ gridTemplateColumns: `repeat(${Math.max(data.monthly_trend.length, 4)}, minmax(0, 1fr))` }">
                            <div v-for="m in data.monthly_trend" :key="m.id" class="hrd-m-col">
                                <div class="hrd-m-bars">
                                    <div
                                        class="hrd-m-bar hrd-m-bar--hired"
                                        style="width: 18px"
                                        :title="`${m.label} Gross: ${fmtMoney(m.gross_minor)}`"
                                        :style="{ height: Math.max(14, Math.round((m.gross_minor / maxTrendGross) * 155)) + 'px' }"
                                    ></div>
                                    <div
                                        class="hrd-m-bar"
                                        style="width: 18px; background: linear-gradient(180deg, #22c55e 0%, #16a34a 100%)"
                                        :title="`${m.label} Net: ${fmtMoney(m.net_minor)}`"
                                        :style="{ height: Math.max(14, Math.round((m.net_minor / maxTrendGross) * 155)) + 'px' }"
                                    ></div>
                                </div>
                                <span>{{ m.label }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="payment" :size="16" /> Disbursement Mode Split</h2>
                            <p class="hrd-card__sub">Bank Transfer vs Cash payroll routing</p>
                        </div>
                    </div>
                    <div class="hrd-card__body">
                        <div class="ep-salary-tiles" style="grid-template-columns: 1fr; margin-bottom: 0">
                            <div class="ep-sal-tile indigo">
                                <span>Bank Transfer ({{ data.payment_modes.bank_count }} staff)</span>
                                <strong>{{ fmtMoney(data.payment_modes.bank_minor) }}</strong>
                            </div>
                            <div class="ep-sal-tile green">
                                <span>Cash Disbursement ({{ data.payment_modes.cash_count }} staff)</span>
                                <strong>{{ fmtMoney(data.payment_modes.cash_minor) }}</strong>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Department Payroll Costs + Held Salaries -->
            <section class="hrd-grid-8-4">
                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="building" :size="16" /> Department Payroll Commitment</h2>
                            <p class="hrd-card__sub">Monthly base salary + stipend allocation by department</p>
                        </div>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <table>
                            <thead><tr><th>Department</th><th class="number">Staff</th><th class="number">Monthly Cost</th><th style="width: 180px">Share</th></tr></thead>
                            <tbody>
                                <tr v-for="d in data.department_costs" :key="d.id">
                                    <td><strong>{{ d.name }}</strong><small>{{ d.code }}</small></td>
                                    <td class="number">{{ d.headcount }}</td>
                                    <td class="number"><strong>{{ fmtMoney(d.monthly_base_minor) }}</strong></td>
                                    <td>
                                        <div class="hr-comp-meter">
                                            <div class="hr-comp-track">
                                                <div class="hr-comp-fill high" :style="{ width: Math.round((d.monthly_base_minor / maxDeptBase) * 100) + '%', background: 'linear-gradient(90deg,#7367f0,#06b6d4)' }"></div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="hrd-card">
                    <div class="hrd-card__head">
                        <div>
                            <h2 class="hrd-card__title"><AppIcon name="alert" :size="16" /> Held / Pending Salaries</h2>
                            <p class="hrd-card__sub">Deferred payouts awaiting release</p>
                        </div>
                        <RouterLink to="/payroll?stage=pending" class="text-link">Release →</RouterLink>
                    </div>
                    <div class="hrd-card__body hrd-card__body--flush">
                        <div v-if="!data.held_items.length" class="empty-state" style="padding: 28px">No salaries currently on hold.</div>
                        <table v-else>
                            <thead><tr><th>Employee</th><th>Run</th><th class="number">Net Held</th></tr></thead>
                            <tbody>
                                <tr v-for="h in data.held_items" :key="h.id">
                                    <td><strong>{{ h.employee?.name }}</strong><small>{{ h.hold_reason || 'On hold' }}</small></td>
                                    <td>{{ h.payroll_run?.run_number }}</td>
                                    <td class="number"><strong>{{ fmtMoney(h.net_salary_minor) }}</strong></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </template>
    </div>
</template>
