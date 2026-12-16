<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api from '../services/api';
import { can, setAuth } from '../services/auth';
import { theme, toggleTheme } from '../services/theme';
import AppIcon from '../components/common/AppIcon.vue';

const router = useRouter();
const email = ref('');
const password = ref('');
const error = ref('');
const loading = ref(false);
const showPassword = ref(false);

const company = ref({
    company_name: 'Enterprise ERP',
    company_tagline: 'Unified HRMS, Payroll, Supply Chain & Finance',
    company_address: '',
    company_logo_url: null,
});

const modules = [
    {
        icon: 'customer',
        tone: 'indigo',
        title: 'HRMS & 360° Profiles',
        desc: 'Employee dossiers, org hierarchy & document compliance',
    },
    {
        icon: 'calendar',
        tone: 'sky',
        title: 'Attendance & Rosters',
        desc: 'Shift scheduling, grace banks & biometric punch sync',
    },
    {
        icon: 'payment',
        tone: 'emerald',
        title: 'Enterprise Payroll',
        desc: '5-stage approvals, progressive tax & bank advice exports',
    },
    {
        icon: 'report',
        tone: 'violet',
        title: 'Leave Management',
        desc: 'HOD → HR approval chain with live attendance integration',
    },
    {
        icon: 'purchase',
        tone: 'amber',
        title: 'Procurement & Sales',
        desc: '3-way matching, customer invoicing & live stock control',
    },
    {
        icon: 'expense',
        tone: 'rose',
        title: 'Double-Entry Ledger',
        desc: 'Immutable audit trail, sub-ledgers & fiscal period locking',
    },
];

const highlights = [
    'Multi-Company Ready',
    'Role-Based Permissions',
    'Fiscal Period Controls',
    'Immutable Audit Trail',
];

const displayName = computed(() => {
    const raw = (company.value.company_name || '').trim();
    if (!raw || raw.toLowerCase() === 'laravel' || raw.toLowerCase() === 'stock manager') {
        return 'Enterprise ERP';
    }
    return raw;
});

const displayTagline = computed(() => {
    const raw = (company.value.company_tagline || '').trim();
    if (!raw || raw.toLowerCase() === 'procurement, sales and inventory') {
        return 'Unified HRMS, Payroll, Supply Chain & Finance';
    }
    return raw;
});

watch(
    displayName,
    (name) => {
        document.title = `Sign In · ${name}`;
    },
    { immediate: true }
);

onMounted(async () => {
    try {
        const { data } = await api.get('/company-profile');
        if (data?.data) {
            company.value = { ...company.value, ...data.data };
        }
    } catch {}
});

async function submit() {
    error.value = '';
    loading.value = true;
    try {
        const { data } = await api.post('/login', {
            email: email.value,
            password: password.value,
        });
        setAuth(data.data);
        const landing = can('hr.view')
            ? '/hr'
            : can('dashboard.view')
              ? '/'
              : can('hr.ess')
                ? '/my-hr'
                : '/';
        await router.push(landing);
    } catch (e) {
        error.value =
            e.response?.data?.errors?.email?.[0] ||
            e.response?.data?.message ||
            'Invalid email or password. Please try again.';
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div class="erp-auth-shell">
        <!-- Left Executive Showcase Hero -->
        <section class="erp-auth-hero">
            <div class="erp-auth-orb erp-auth-orb--one"></div>
            <div class="erp-auth-orb erp-auth-orb--two"></div>
            <div class="erp-auth-grid-bg"></div>

            <header class="erp-auth-hero__top">
                <div class="erp-auth-brand">
                    <div class="erp-auth-logo" :class="{ 'has-img': company.company_logo_url }">
                        <img
                            v-if="company.company_logo_url"
                            :src="company.company_logo_url"
                            :alt="`${displayName} logo`"
                        />
                        <svg v-else viewBox="0 0 64 64" fill="none" aria-hidden="true">
                            <rect x="13" y="34" width="9" height="17" rx="3" fill="#FFFFFF" fill-opacity="0.72" />
                            <rect x="27.5" y="24" width="9" height="27" rx="3" fill="#FFFFFF" fill-opacity="0.92" />
                            <rect x="42" y="14" width="9" height="37" rx="3" fill="#FFFFFF" />
                            <circle cx="17.5" cy="20" r="4.5" fill="#34D399" />
                        </svg>
                    </div>
                    <div>
                        <strong>{{ displayName }}</strong>
                        <span>{{ displayTagline }}</span>
                    </div>
                </div>
                <span class="erp-auth-status-pill">
                    <i></i>
                    Enterprise Suite
                </span>
            </header>

            <div class="erp-auth-hero__body">
                <span class="erp-auth-kicker">UNIFIED COMMAND CENTER</span>
                <h1>
                    People, Payroll, Supply Chain &amp; Finance —
                    <span>Perfectly Synchronized.</span>
                </h1>
                <p class="erp-auth-lead">
                    Orchestrate every department from a single auditable platform with automated approvals,
                    workforce compliance, real-time inventory, and zero-drift double-entry accounting.
                </p>

                <div class="erp-auth-modules">
                    <article v-for="m in modules" :key="m.title" class="erp-auth-mod">
                        <div class="erp-auth-mod__ico" :class="`tone-${m.tone}`">
                            <AppIcon :name="m.icon" :size="16" />
                        </div>
                        <div>
                            <strong>{{ m.title }}</strong>
                            <span>{{ m.desc }}</span>
                        </div>
                    </article>
                </div>
            </div>

            <footer class="erp-auth-hero__foot">
                <div class="erp-auth-trust">
                    <span v-for="item in highlights" :key="item">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                            <polyline points="20 6 9 17 4 12" />
                        </svg>
                        {{ item }}
                    </span>
                </div>
                <small>{{ company.company_address || `${displayName} · All operations audited in real time` }}</small>
            </footer>
        </section>

        <!-- Right Sign-In Panel -->
        <section class="erp-auth-panel">
            <div class="erp-auth-panel__top">
                <div class="erp-auth-secure-tag">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="3" y="11" width="18" height="11" rx="2" />
                        <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                    </svg>
                    Secure Enterprise Portal
                </div>
                <button
                    type="button"
                    class="theme-toggle-btn"
                    :title="theme === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode'"
                    @click="toggleTheme"
                >
                    <svg v-if="theme === 'dark'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="4" />
                        <path d="M12 2v2M12 20v2m-7.07-15.07 1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
                    </svg>
                    <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z" />
                    </svg>
                </button>
            </div>

            <div class="erp-auth-card-wrap">
                <form class="erp-auth-card" @submit.prevent="submit">
                    <div class="erp-auth-card__head">
                        <div class="erp-auth-card__emblem">
                            <img
                                v-if="company.company_logo_url"
                                :src="company.company_logo_url"
                                :alt="`${displayName} logo`"
                            />
                            <svg v-else viewBox="0 0 64 64" fill="none" aria-hidden="true">
                                <rect x="13" y="34" width="9" height="17" rx="3" fill="#FFFFFF" fill-opacity="0.72" />
                                <rect x="27.5" y="24" width="9" height="27" rx="3" fill="#FFFFFF" fill-opacity="0.92" />
                                <rect x="42" y="14" width="9" height="37" rx="3" fill="#FFFFFF" />
                                <circle cx="17.5" cy="20" r="4.5" fill="#34D399" />
                            </svg>
                        </div>
                        <span class="erp-auth-card__eyebrow">WORKSPACE ACCESS</span>
                        <h2>Welcome back</h2>
                        <p>Sign in with your organization credentials to enter <strong>{{ displayName }}</strong>.</p>
                    </div>

                    <div v-if="error" class="erp-auth-error" role="alert">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="12" cy="12" r="10" />
                            <line x1="12" y1="8" x2="12" y2="12" />
                            <line x1="12" y1="16" x2="12.01" y2="16" />
                        </svg>
                        <span>{{ error }}</span>
                    </div>

                    <div class="erp-auth-field">
                        <label for="erp-login-email">Work Email</label>
                        <div class="erp-auth-input">
                            <svg class="erp-auth-input__ico" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="2" y="4" width="20" height="16" rx="2" />
                                <path d="m22 7-10 6L2 7" />
                            </svg>
                            <input
                                id="erp-login-email"
                                v-model.trim="email"
                                type="email"
                                autocomplete="username"
                                placeholder="name@company.com"
                                required
                            />
                        </div>
                    </div>

                    <div class="erp-auth-field">
                        <label for="erp-login-password">Password</label>
                        <div class="erp-auth-input">
                            <svg class="erp-auth-input__ico" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="11" width="18" height="11" rx="2" />
                                <path d="M7 11V7a5 5 0 0 1 10 0v4" />
                            </svg>
                            <input
                                id="erp-login-password"
                                v-model="password"
                                :type="showPassword ? 'text' : 'password'"
                                autocomplete="current-password"
                                placeholder="Enter your password"
                                required
                            />
                            <button
                                type="button"
                                class="erp-auth-eye"
                                :title="showPassword ? 'Hide password' : 'Show password'"
                                @click="showPassword = !showPassword"
                            >
                                <AppIcon name="eye" :size="16" />
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="erp-auth-submit" :disabled="loading">
                        <span v-if="loading" class="spinner"></span>
                        <span>{{ loading ? 'Authenticating…' : 'Sign in to Workspace' }}</span>
                        <svg v-if="!loading" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                            <line x1="5" y1="12" x2="19" y2="12" />
                            <polyline points="12 5 19 12 12 19" />
                        </svg>
                    </button>

                    <div class="erp-auth-card__foot">
                        <span>Protected by role-based access control &amp; encrypted sessions.</span>
                    </div>
                </form>
            </div>
        </section>
    </div>
</template>
