<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from './services/api';
import { theme, toggleTheme } from './services/theme';
import { toast } from './services/ux';
import AppIcon from './components/common/AppIcon.vue';
import SidebarNavItem from './components/common/SidebarNavItem.vue';
import CommandPalette from './components/common/CommandPalette.vue';
import ToastHost from './components/common/ToastHost.vue';
import TopProgressBar from './components/common/TopProgressBar.vue';
import {
    authCompanies,
    authPermissions,
    authToken,
    authUser,
    clearAuth,
    currentCompany,
    currentFinancialYear,
    selectCompany,
    setAuth,
} from './services/auth';

const route = useRoute();
const router = useRouter();
const mobileOpen = ref(false);
const collapsed = ref(false);
const cmdOpen = ref(false);
const quickOpen = ref(false);
const sidebarQuery = ref('');
const logged = computed(() => route.path !== '/login' && Boolean(authToken.value));
const user = authUser;
const permissionList = authPermissions;
const company = ref({
    company_name: currentCompany.value?.name || 'Enterprise ERP',
    company_tagline: 'Unified HRMS, Payroll & Finance',
});
const companyMark = computed(
    () => company.value.company_name?.replace(/[^a-z0-9]/gi, '').slice(0, 2).toUpperCase() || 'CO'
);

const menuSections = [
    {
        section: null,
        items: [
            {
                key: 'dashboards',
                label: 'Dashboards',
                icon: 'dashboard',
                children: [
                    { key: 'dash-hr', label: 'HR Dashboard', to: '/hr', permission: 'hr.view' },
                    { key: 'dash-payroll', label: 'Payroll Dashboard', to: '/payroll/dashboard', permission: 'payroll.manage' },
                    { key: 'dash-proc', label: 'Procurement Dashboard', to: '/procurement/dashboard', permission: 'procurement.manage' },
                    { key: 'dash-sales', label: 'Sales Dashboard', to: '/sales/dashboard', permission: 'sales.view' },
                    { key: 'dash-acc', label: 'Finance Dashboard', to: '/accounting/dashboard', permission: 'gl.view' },
                    { key: 'dash-biz', label: 'Business Dashboard', to: '/', permission: 'dashboard.view' },
                ],
            },
        ],
    },
    {
        section: 'Human Resource',
        items: [
            {
                key: 'recruitment',
                label: 'Recruitment',
                icon: 'briefcase',
                children: [
                    { key: 'rec-jobs', label: 'Job Openings', to: '/hr/recruitment', permission: 'hr.view' },
                    { key: 'rec-candidates', label: 'Candidates & Pipeline', to: '/hr/recruitment?tab=candidates', permission: 'hr.view' },
                    { key: 'rec-interviews', label: '3-Round Interviews', to: '/hr/recruitment?tab=interviews', permission: 'hr.view' },
                ],
            },
            {
                key: 'hrms',
                label: 'HRMS',
                icon: 'customer',
                children: [
                    { key: 'hr-employees', label: 'Employee Details', to: '/hr/employees', permission: 'hr.view' },
                    { key: 'hr-warnings', label: 'Warnings', to: '/hr/warnings', permission: 'hr.view' },
                    { key: 'hr-evaluations', label: 'Performance Evaluations', to: '/hr/evaluations', permission: 'hr.view' },
                    {
                        key: 'hr-attendance-group',
                        label: 'Attendance',
                        children: [
                            { key: 'hr-att-logs', label: 'Attendance Logs', to: '/hr/attendance', permission: 'hr.attendance' },
                            { key: 'hr-att-rosters', label: 'Scheduling', to: '/hr/rosters', permission: 'hr.attendance' },
                            { key: 'hr-att-adj', label: 'Time Adjustments', to: '/hr/attendance?tab=adjustments', permission: 'hr.attendance' },
                            { key: 'hr-att-ot', label: 'Overtime Approvals', to: '/hr/attendance?tab=overtime', permission: 'hr.attendance' },
                            { key: 'hr-att-gp', label: 'Grace Periods', to: '/hr/attendance?tab=grace', permission: 'hr.attendance' },
                        ],
                    },
                    {
                        key: 'hr-leaves-group',
                        label: 'Leaves Details',
                        children: [
                            { key: 'hr-leave-apps', label: 'Leave Applications', to: '/hr/leaves', permission: 'hr.leaves' },
                            { key: 'hr-leave-bal', label: 'Leave Balances', to: '/hr/leaves?tab=balances', permission: 'hr.leaves' },
                        ],
                    },
                    { key: 'hr-settlements', label: 'Final Settlements', to: '/hr/final-settlements', permission: 'hr.view' },
                    { key: 'hr-reports', label: 'HR Reports', to: '/hr/reports', permission: 'hr.reports' },
                    { key: 'hr-org', label: 'Organization Chart', to: '/hr/org-chart', permission: 'hr.view' },
                    { key: 'hr-ess', label: 'My HR Portal', to: '/my-hr', permission: 'hr.ess' },
                ],
            },
            {
                key: 'payroll',
                label: 'Payroll',
                icon: 'payment',
                children: [
                    { key: 'payroll-sessions', label: 'Payroll Sessions', to: '/payroll/sessions', permission: 'payroll.manage' },
                    { key: 'payroll-salaries', label: 'Employee Salaries', to: '/payroll/salaries', permission: 'payroll.manage' },
                    { key: 'payroll-increments', label: 'Salary Increments', to: '/payroll/salaries?tab=revisions', permission: 'payroll.manage' },
                    { key: 'payroll-pipeline', label: 'Salary Processing', to: '/payroll', permission: 'payroll.manage' },
                    { key: 'payroll-held', label: 'Held / Pending Salaries', to: '/payroll?stage=pending', permission: 'payroll.manage' },
                    { key: 'payroll-adj', label: 'Allowances & Bonuses', to: '/payroll?tab=adjustments', permission: 'payroll.manage' },
                    { key: 'payroll-loans', label: 'Loans & Salary Advances', to: '/payroll?tab=loans', permission: 'payroll.manage' },
                ],
            },
            {
                key: 'hr-fuel',
                label: 'Fuel',
                icon: 'fuel',
                children: [
                    { key: 'fuel-allowances', label: 'Fuel Allowances & Quotas', to: '/hr/fuel', permission: 'hr.view' },
                    { key: 'fuel-bills', label: 'Fuel Bills & Claims', to: '/hr/fuel?tab=bills', permission: 'hr.view' },
                    { key: 'fuel-rates', label: 'Market Fuel Rates', to: '/hr/fuel?tab=rates', permission: 'hr.view' },
                ],
            },
            {
                key: 'hr-config',
                label: 'HR Configurations',
                icon: 'settings',
                children: [
                    { key: 'hrc-policies', label: 'HR Policies & Rules', to: '/hr/settings?tab=policies', permission: 'hr.settings' },
                    { key: 'hrc-dept', label: 'Departments & HODs', to: '/hr/settings', permission: 'hr.settings' },
                    { key: 'hrc-desig', label: 'Designations', to: '/hr/settings?tab=designations', permission: 'hr.settings' },
                    { key: 'hrc-loc', label: 'Locations', to: '/hr/settings?tab=locations', permission: 'hr.settings' },
                    { key: 'hrc-shifts', label: 'Shifts & Grace', to: '/hr/settings?tab=shifts', permission: 'hr.settings' },
                    { key: 'hrc-leaves', label: 'Leave Types & Holidays', to: '/hr/settings?tab=leaves', permission: 'hr.settings' },
                    { key: 'hrc-tax', label: 'Tax Slabs', to: '/hr/settings?tab=tax', permission: 'hr.settings' },
                    { key: 'hrc-bio', label: 'BioTime Devices', to: '/hr/settings?tab=biometric', permission: 'hr.settings' },
                ],
            },
        ],
    },
    {
        section: 'Procurement',
        items: [
            {
                key: 'purchase-group',
                label: 'Purchase',
                icon: 'purchase',
                children: [
                    { key: 'proc-req', label: 'Purchase Requisitions', to: '/procurement/requisitions', permission: 'procurement.manage' },
                    { key: 'proc-quotes', label: 'Vendor Quotations & L1', to: '/procurement/quotations', permission: 'procurement.manage' },
                    { key: 'proc-po', label: 'Purchase Orders & GRN', to: '/procurement', permission: 'procurement.manage' },
                    { key: 'proc-returns', label: 'Purchase Returns', to: '/procurement/returns', permission: 'procurement.manage' },
                    { key: 'proc-purchases', label: 'Purchases', to: '/purchases', permission: 'purchases.view' },
                    { key: 'proc-suppliers', label: 'Suppliers', to: '/suppliers', permission: 'suppliers.view' },
                    { key: 'proc-pay-vouchers', label: 'Payment Vouchers', to: '/payment-vouchers', permission: 'payments.view' },
                ],
            },
            {
                key: 'inventory-group',
                label: 'Inventory',
                icon: 'product',
                children: [
                    { key: 'inv-products', label: 'Products', to: '/products', permission: 'products.view' },
                    { key: 'inv-issuances', label: 'Material Issuances', to: '/procurement/issuances', permission: 'procurement.manage' },
                    { key: 'inv-stock', label: 'Stock Ledger', to: '/stock-movements', permission: 'stock.view' },
                    { key: 'adm-products', label: 'Product Settings', to: '/product-settings', permission: 'settings.manage' },
                ],
            },
            {
                key: 'proc-reports',
                label: 'Procurement Reports',
                icon: 'report',
                to: '/procurement/reports',
                permission: 'procurement.manage',
            },
        ],
    },
    {
        section: 'Sales',
        items: [
            {
                key: 'sales-group',
                label: 'Sales & Customers',
                icon: 'sale',
                children: [
                    { key: 'sales-quotes', label: 'Sales Quotations', to: '/sales/quotations', permission: 'sales.view' },
                    { key: 'sales-orders', label: 'Sales Orders', to: '/sales/orders', permission: 'sales.view' },
                    { key: 'sales-list', label: 'Sales Invoices', to: '/sales', permission: 'sales.view' },
                    { key: 'sales-returns', label: 'Sales Returns', to: '/sales/returns', permission: 'sales.view' },
                    { key: 'sales-customers', label: 'Customers', to: '/customers', permission: 'customers.view' },
                    { key: 'sales-receipts', label: 'Receipt Vouchers', to: '/receipt-vouchers', permission: 'payments.view' },
                ],
            },
            { key: 'sales-reports', label: 'Sales Reports', icon: 'report', to: '/sales/reports', permission: 'sales.view' },
            { key: 'biz-reports', label: 'Business Reports', icon: 'report', to: '/reports', permission: 'reports.view' },
        ],
    },
    {
        section: 'Accounts',
        items: [
            {
                key: 'accounting-group',
                label: 'Accounting',
                icon: 'ledger',
                children: [
                    { key: 'acc-gl', label: 'General Ledger', to: '/general-ledger', permission: 'gl.view' },
                    { key: 'acc-coa', label: 'Chart of Accounts', to: '/chart-of-accounts', permission: 'gl.view' },
                    { key: 'acc-bank-rec', label: 'Bank Reconciliation', to: '/accounting/bank-reconciliation', permission: 'gl.view' },
                    { key: 'acc-exp', label: 'Expenses', to: '/expenses', permission: 'expenses.view' },
                ],
            },
            {
                key: 'acc-statements',
                label: 'Financial Statements',
                icon: 'report',
                children: [
                    { key: 'stmt-tb', label: 'Trial Balance', to: '/accounting/statements?tab=trial-balance', permission: 'gl.view' },
                    { key: 'stmt-pl', label: 'Income Statement (P&L)', to: '/accounting/statements?tab=income-statement', permission: 'gl.view' },
                    { key: 'stmt-bs', label: 'Balance Sheet', to: '/accounting/statements?tab=balance-sheet', permission: 'gl.view' },
                    { key: 'stmt-cf', label: 'Cash Flow Statement', to: '/accounting/statements?tab=cash-flow', permission: 'gl.view' },
                ],
            },
            {
                key: 'acc-subledgers',
                label: 'Sub-Ledgers & Recon',
                icon: 'ledger',
                to: '/accounting/subledgers',
                permission: 'gl.view',
            },
            {
                key: 'acc-fixed-assets',
                label: 'Fixed Assets & Dep.',
                icon: 'product',
                children: [
                    { key: 'fa-register', label: 'Asset Register & Book', to: '/accounting/fixed-assets', permission: 'gl.view' },
                    { key: 'fa-depreciation', label: 'Monthly Depreciation', to: '/accounting/fixed-assets?tab=depreciation', permission: 'gl.view' },
                    { key: 'fa-disposals', label: 'Disposals & Retirements', to: '/accounting/fixed-assets?tab=disposals', permission: 'gl.view' },
                ],
            },
            {
                key: 'acc-projects',
                label: 'Project Management',
                icon: 'briefcase',
                children: [
                    { key: 'prj-list', label: 'Projects & P&L Book', to: '/accounting/projects', permission: 'gl.view' },
                    { key: 'prj-ledger', label: 'Cost & Revenue Ledger', to: '/accounting/projects?tab=ledger', permission: 'gl.view' },
                    { key: 'prj-milestones', label: 'Milestones & Billing', to: '/accounting/projects?tab=milestones', permission: 'gl.view' },
                ],
            },
            {
                key: 'period-control',
                label: 'Period Control',
                icon: 'calendar',
                children: [
                    { key: 'acc-periods', label: 'Fiscal Periods', to: '/fiscal-periods', permission: 'fiscal_periods.manage' },
                    { key: 'acc-years', label: 'Fiscal Years', to: '/fiscal-years', permission: 'financial_years.manage' },
                ],
            },
        ],
    },
    {
        section: 'Administration',
        items: [
            {
                key: 'admin-group',
                label: 'Admin Settings',
                icon: 'shield',
                children: [
                    { key: 'adm-users', label: 'User Administration', to: '/users', permission: 'users.manage' },
                    { key: 'adm-activity', label: 'Activity Logs', to: '/admin/activity-logs', permission: 'users.manage' },
                    { key: 'adm-company', label: 'Company Settings', to: '/company-settings', permission: 'settings.manage' },
                    { key: 'adm-companies', label: 'Companies', to: '/companies', permission: 'companies.manage' },
                ],
            },
        ],
    },
];

function filterNodes(nodes, searchTerm = '') {
    return nodes
        .map((node) => {
            if (Array.isArray(node.children)) {
                const kids = filterNodes(node.children, searchTerm);
                return kids.length ? { ...node, children: kids } : null;
            }
            const allowed = !node.permission || permissionList.value.includes(node.permission);
            if (!allowed) return null;
            if (searchTerm && !node.label.toLowerCase().includes(searchTerm)) return null;
            return node;
        })
        .filter(Boolean);
}

const visibleMenu = computed(() => {
    const q = sidebarQuery.value.trim().toLowerCase();
    const flat = [];
    for (const group of menuSections) {
        const items = filterNodes(group.items, q);
        if (!items.length) continue;
        if (group.section) {
            flat.push({ key: `sec-${group.section}`, type: 'section', label: group.section });
        }
        flat.push(...items);
    }
    return flat;
});

watch(sidebarQuery, (val) => {
    if (val.trim()) {
        for (const node of allRootItems) {
            openKeys[node.key] = true;
            if (Array.isArray(node.children)) {
                node.children.forEach((c) => {
                    if (Array.isArray(c.children)) openKeys[c.key] = true;
                });
            }
        }
    }
});

// Flatten permitted routes with breadcrumb trail for Command Palette (⌘K)
const commandItems = computed(() => {
    const list = [];
    const walk = (nodes, sectionLabel, trail) => {
        for (const node of nodes) {
            if (Array.isArray(node.children)) {
                walk(node.children, sectionLabel || node.label, [...trail, node.label]);
            } else if (node.to && (!node.permission || permissionList.value.includes(node.permission))) {
                list.push({
                    label: node.label,
                    to: node.to,
                    section: sectionLabel || 'Navigation',
                    trail: trail.join(' › '),
                });
            }
        }
    };
    for (const group of menuSections) {
        walk(group.items, group.section, group.section ? [group.section] : []);
    }
    return list;
});

const quickCreateItems = computed(() =>
    [
        { label: 'New Sales Invoice', sub: 'Direct O2C invoice & receipt', to: '/sales/new', permission: 'sales.create' },
        { label: 'Sales Quotations', sub: 'Prepare customer price proposal', to: '/sales/quotations', permission: 'sales.create' },
        { label: 'Purchase Requisition', sub: 'Raise departmental demand', to: '/procurement/requisitions', permission: 'procurement.manage' },
        { label: 'Purchase Order / GRN', sub: '3-Way Match workspace', to: '/procurement', permission: 'procurement.manage' },
        { label: 'Record Expense', sub: 'Post operating expense to GL', to: '/expenses', permission: 'expenses.create' },
        { label: 'Manual GL Journal', sub: 'Double-entry journal voucher', to: '/general-ledger', permission: 'gl.manual_journal' },
        { label: 'Post Job Opening', sub: 'Open recruitment vacancy in ATS', to: '/hr/recruitment', permission: 'hr.manage' },
        { label: 'Add Employee', sub: 'Onboard staff in HRMS', to: '/hr/employees?new=1', permission: 'hr.manage' },
    ].filter((i) => !i.permission || permissionList.value.includes(i.permission))
);

const breadcrumbTrail = computed(() => {
    const match = commandItems.value.find((item) => {
        const [path, qs] = item.to.split('?');
        if (path !== route.path) return false;
        if (!qs) return !route.query.tab && !route.query.stage;
        const params = new URLSearchParams(qs);
        for (const [k, v] of params.entries()) {
            if (String(route.query[k] || '') !== v) return false;
        }
        return true;
    });
    return match?.trail || company.value.company_name;
});

function handleThemeToggle() {
    toggleTheme();
    toast.info(`Switched to ${theme.value === 'dark' ? 'Dark' : 'Light'} Mode`, 'Appearance');
}

function goQuick(to) {
    quickOpen.value = false;
    router.push(to);
}

function onDocClick(e) {
    if (quickOpen.value && !e.target.closest?.('.ux-quick-wrap')) {
        quickOpen.value = false;
    }
}

const allRootItems = menuSections.flatMap((g) => g.items);
const openKeys = reactive({ hrms: true });

function toggleKey(key) {
    if (collapsed.value) collapsed.value = false;
    openKeys[key] = !openKeys[key];
}

function expandForCurrentRoute(nodes, ancestors = []) {
    for (const node of nodes) {
        if (node.to) {
            const [path, qs] = node.to.split('?');
            let match = route.path === path || (path === '/hr/employees' && route.path.startsWith('/hr/employees'));
            if (match && qs) {
                const params = new URLSearchParams(qs);
                for (const [k, v] of params.entries()) {
                    if (String(route.query[k] || '') !== v) match = false;
                }
            }
            if (match) {
                ancestors.forEach((k) => {
                    openKeys[k] = true;
                });
                return true;
            }
        }
        if (Array.isArray(node.children)) {
            if (expandForCurrentRoute(node.children, [...ancestors, node.key])) {
                return true;
            }
        }
    }
    return false;
}

watch(
    () => [route.path, route.query.tab, route.query.stage],
    () => expandForCurrentRoute(allRootItems),
    { immediate: true }
);

function flattenLeaves(nodes) {
    return nodes.flatMap((n) => (Array.isArray(n.children) ? flattenLeaves(n.children) : [n]));
}
const allLeaves = flattenLeaves(allRootItems);
const title = computed(() => {
    const exact = allLeaves.find((n) => {
        const [path, qs] = (n.to || '').split('?');
        if (path !== route.path) return false;
        if (!qs) return !route.query.tab && !route.query.stage;
        const params = new URLSearchParams(qs);
        for (const [k, v] of params.entries()) {
            if (String(route.query[k] || '') !== v) return false;
        }
        return true;
    });
    if (exact) return exact.label;
    if (route.path === '/hr/evaluations' && route.query.tab === 'templates') return 'KPI Evaluation Templates';
    if (route.path.startsWith('/hr/employees/')) return 'Employee 360° Profile';
    return company.value.company_name;
});

watch(
    () => [title.value, company.value.company_name, logged.value],
    ([pageTitle, companyName, isLogged]) => {
        if (!isLogged) return;
        const cleanBrand =
            !companyName || companyName.toLowerCase() === 'laravel' || companyName.toLowerCase() === 'stock manager'
                ? 'Enterprise ERP'
                : companyName;
        document.title = pageTitle && pageTitle !== cleanBrand ? `${pageTitle} · ${cleanBrand}` : cleanBrand;
    },
    { immediate: true }
);

async function logout() {
    try {
        await api.post('/logout');
    } finally {
        clearAuth();
        router.push('/login');
    }
}

async function changeCompany(event) {
    const selected = authCompanies.value.find((item) => String(item.id) === event.target.value);
    if (!selected) return;
    selectCompany(selected);
    company.value = { company_name: selected.name, company_tagline: 'Business operations' };
    try {
        const { data } = await api.get('/user');
        setAuth({ token: authToken.value, ...data.data });
        company.value = data.data.company_profile || company.value;
    } catch {}
    router.go(0);
}

onMounted(async () => {
    document.addEventListener('click', onDocClick);
    try {
        const { data } = await api.get('/company-profile');
        company.value = data.data;
    } catch {}
    if (!authToken.value) return;
    try {
        const { data } = await api.get('/user');
        setAuth({ token: authToken.value, ...data.data });
        company.value = data.data.company_profile || company.value;
    } catch {}
});

onBeforeUnmount(() => {
    document.removeEventListener('click', onDocClick);
});
</script>

<template>
    <TopProgressBar />
    <ToastHost />
    <CommandPalette
        v-if="logged"
        :open="cmdOpen"
        :items="commandItems"
        @open="cmdOpen = true"
        @close="cmdOpen = false"
        @toggle-sidebar="collapsed = !collapsed"
    />
    <div v-if="logged" class="app-shell" :class="{ 'sidebar-collapsed': collapsed }">
        <div v-if="mobileOpen" class="sidebar-backdrop" @click="mobileOpen = false"></div>
        <aside :class="{ open: mobileOpen }">
            <div class="brand">
                <div class="brand-left">
                    <div class="brand-mark" :class="{ 'has-logo': company.company_logo_url }">
                        <img v-if="company.company_logo_url" :src="company.company_logo_url" :alt="`${company.company_name} logo`" />
                        <template v-else>{{ companyMark }}</template>
                    </div>
                    <div class="brand-text">
                        <strong>{{ company.company_name }}</strong>
                        <span>{{ company.company_tagline || 'Enterprise ERP' }}</span>
                    </div>
                </div>
                <button
                    type="button"
                    class="sb-collapse-btn"
                    :title="collapsed ? 'Expand sidebar' : 'Collapse sidebar'"
                    @click="collapsed = !collapsed"
                >
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4">
                        <circle cx="12" cy="12" r="9" />
                        <circle v-if="!collapsed" cx="12" cy="12" r="3" fill="currentColor" />
                    </svg>
                </button>
            </div>
            <div v-if="!collapsed" class="ux-sb-search">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <circle cx="11" cy="11" r="8" /><path d="m21 21-4.3-4.3" />
                </svg>
                <input v-model="sidebarQuery" type="text" placeholder="Filter menu..." aria-label="Filter navigation menu" />
                <button v-if="sidebarQuery" type="button" class="ux-sb-search-clear" @click="sidebarQuery = ''">✕</button>
            </div>
            <nav class="sb-tree">
                <SidebarNavItem
                    v-for="node in visibleMenu"
                    :key="node.key"
                    :item="node"
                    :depth="0"
                    :open-keys="openKeys"
                    @toggle="toggleKey"
                    @navigate="mobileOpen = false"
                />
            </nav>
            <div class="sidebar-footer">
                <div class="user-chip">
                    <span>{{ user?.name?.slice(0, 1).toUpperCase() || 'U' }}</span>
                    <div>
                        <strong>{{ user?.name || 'User' }}</strong>
                        <small>{{ user?.roles?.[0]?.name || 'Assigned user' }}</small>
                    </div>
                </div>
                <button class="icon-button" title="Log out" @click="logout"><AppIcon name="logout" /></button>
            </div>
        </aside>
        <div class="workspace">
            <header class="topbar">
                <button class="mobile-menu" @click="mobileOpen = true"><AppIcon name="menu" :size="20" /></button>
                <div class="ux-topbar-title">
                    <span class="eyebrow">{{ breadcrumbTrail }}</span>
                    <strong>{{ title }}</strong>
                </div>
                <div class="topbar-actions">
                    <button type="button" class="ux-cmd-trigger" title="Quick Jump (Ctrl+K)" @click="cmdOpen = true">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                            <circle cx="11" cy="11" r="8" /><path d="m21 21-4.3-4.3" />
                        </svg>
                        <span>Quick Jump</span>
                        <kbd>⌘K</kbd>
                    </button>

                    <div v-if="quickCreateItems.length" class="ux-quick-wrap">
                        <button
                            type="button"
                            class="ux-quick-btn"
                            title="Quick Create"
                            @click.stop="quickOpen = !quickOpen"
                        >
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4">
                                <path d="M12 5v14M5 12h14" />
                            </svg>
                            <span>New</span>
                        </button>
                        <Transition name="ux-fade">
                            <div v-if="quickOpen" class="ux-quick-menu">
                                <div class="ux-quick-menu__head">Quick Launch</div>
                                <button
                                    v-for="item in quickCreateItems"
                                    :key="item.to"
                                    type="button"
                                    class="ux-quick-item"
                                    @click="goQuick(item.to)"
                                >
                                    <strong>{{ item.label }}</strong>
                                    <small>{{ item.sub }}</small>
                                </button>
                            </div>
                        </Transition>
                    </div>

                    <button
                        type="button"
                        class="theme-toggle-btn"
                        :title="theme === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode'"
                        @click="handleThemeToggle"
                    >
                        <svg v-if="theme === 'dark'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="4" />
                            <path d="M12 2v2M12 20v2m-7.07-15.07 1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41" />
                        </svg>
                        <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z" />
                        </svg>
                    </button>
                    <select v-if="authCompanies.length > 1" class="company-switcher" :value="currentCompany?.id" @change="changeCompany">
                        <option v-for="item in authCompanies" :key="item.id" :value="item.id">{{ item.name }}</option>
                    </select>
                    <span v-if="currentFinancialYear" class="financial-year-chip"><AppIcon name="calendar" :size="13" />FY {{ currentFinancialYear.name }}</span>
                    <span class="ux-status-pill"><span class="live-dot"></span>Online</span>
                </div>
            </header>
            <main>
                <RouterView v-slot="{ Component, route: r }">
                    <Transition name="ux-page" mode="out-in">
                        <div :key="r.path" class="ux-page-stage">
                            <component :is="Component" />
                        </div>
                    </Transition>
                </RouterView>
            </main>
        </div>
    </div>
    <RouterView v-else />
</template>
