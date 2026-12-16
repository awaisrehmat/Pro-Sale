<script setup>
import { onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import api from '../../services/api';
import AppIcon from '../../components/common/AppIcon.vue';
import OrgChartNode from '../../components/hr/OrgChartNode.vue';

const loading = ref(true);
const error = ref('');
const chart = ref({ total_active: 0, roots: [] });

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/hr/org-chart');
        chart.value = res.data.data;
    } catch (e) {
        error.value = e.response?.data?.message || 'Unable to load organization chart.';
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
                <div class="hrd-toolbar__icon"><AppIcon name="building" :size="22" /></div>
                <div>
                    <h1 class="hrd-toolbar__title">Organization Chart</h1>
                    <p class="hrd-toolbar__sub">Live interactive reporting hierarchy across {{ chart.total_active }} active employees</p>
                </div>
            </div>
            <div class="hrd-toolbar__actions">
                <RouterLink to="/hr" class="hrd-btn-ghost"><AppIcon name="dashboard" :size="14" /> HR Dashboard</RouterLink>
                <RouterLink to="/hr/employees" class="hrd-btn-primary"><AppIcon name="customer" :size="14" /> Employee Directory</RouterLink>
            </div>
        </section>

        <div v-if="error" class="error">{{ error }}</div>

        <div v-if="loading" class="dashboard-loading hrd-card">
            <span class="spinner dark"></span>
            <span>Building organizational hierarchy...</span>
        </div>

        <section v-else class="hrd-card">
            <div class="hrd-card__head">
                <div>
                    <h2 class="hrd-card__title">Reporting Structure Tree</h2>
                    <p class="hrd-card__sub">Click any employee name to open their 360° profile, or expand/collapse reporting branches</p>
                </div>
                <span class="status info">{{ chart.roots.length }} top-level node(s)</span>
            </div>
            <div class="hrd-card__body">
                <div v-if="!chart.roots.length" class="empty-state">
                    <strong>No active employees found</strong>
                    <span>Onboard employees and assign reporting managers to build your org chart.</span>
                </div>
                <div v-else class="org-tree-canvas">
                    <div style="display: flex; justify-content: center; gap: 36px; flex-wrap: nowrap; min-width: max-content">
                        <OrgChartNode v-for="root in chart.roots" :key="root.id" :node="root" />
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>
