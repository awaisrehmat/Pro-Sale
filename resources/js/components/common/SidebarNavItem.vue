<script setup>
import { computed } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import AppIcon from './AppIcon.vue';

const props = defineProps({
    item: { type: Object, required: true },
    depth: { type: Number, default: 0 },
    openKeys: { type: Object, required: true },
});

const emit = defineEmits(['toggle', 'navigate']);
const route = useRoute();

const hasChildren = computed(() => Array.isArray(props.item.children) && props.item.children.length > 0);
const isOpen = computed(() => Boolean(props.openKeys[props.item.key]));

function matchesRoute(item) {
    if (item.to) {
        const [path, queryStr] = item.to.split('?');
        if (queryStr) {
            const params = new URLSearchParams(queryStr);
            if (route.path !== path) return false;
            for (const [k, v] of params.entries()) {
                if (String(route.query[k] || '') !== v) return false;
            }
            return true;
        }
        // For routes with sub-tabs without ?tab=/stage=, only active when no sub-tab query is set
        if (
            (path === '/hr/attendance' || path === '/hr/settings' || path === '/hr/leaves' || path === '/hr/fuel' || path === '/hr/recruitment' || path === '/payroll' || path === '/payroll/salaries' || path === '/accounting/fixed-assets' || path === '/accounting/projects') &&
            route.path === path &&
            (route.query.tab || route.query.stage)
        ) {
            return false;
        }
        if (path === '/hr/employees' && route.path.startsWith('/hr/employees')) {
            return true;
        }
        return route.path === path;
    }
    if (Array.isArray(item.children)) {
        return item.children.some((c) => matchesRoute(c));
    }
    return false;
}

const isActive = computed(() => !hasChildren.value && matchesRoute(props.item));
const hasActiveDescendant = computed(() => hasChildren.value && matchesRoute(props.item));
</script>

<template>
    <div v-if="item.type === 'section'" class="sb-section-header">{{ item.label }}</div>
    <div v-else class="sb-node" :class="[`sb-depth-${depth}`, { 'sb-is-open': isOpen, 'sb-has-active': hasActiveDescendant }]">
        <!-- Expandable Group / Nested Sub-Menu -->
        <button
            v-if="hasChildren"
            type="button"
            class="sb-trigger"
            :class="{ 'is-open': isOpen, 'has-active': hasActiveDescendant }"
            :style="{ paddingLeft: depth === 0 ? '11px' : `${14 + depth * 14}px` }"
            @click="emit('toggle', item.key)"
        >
            <span v-if="depth === 0 && item.icon" class="sb-icon">
                <AppIcon :name="item.icon" :size="15" />
            </span>
            <span v-else class="sb-bullet"></span>
            <span class="sb-label">{{ item.label }}</span>
            <svg class="sb-chevron" :class="{ open: isOpen }" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                <path d="m9 18 6-6-6-6" />
            </svg>
        </button>

        <!-- Leaf Navigation Link -->
        <RouterLink
            v-else
            :to="item.to"
            class="sb-link"
            :class="{ 'sb-active': isActive }"
            :style="{ paddingLeft: depth === 0 ? '11px' : `${14 + depth * 14}px` }"
            @click="emit('navigate')"
        >
            <span v-if="depth === 0 && item.icon" class="sb-icon">
                <AppIcon :name="item.icon" :size="15" />
            </span>
            <span v-else class="sb-bullet"></span>
            <span class="sb-label">{{ item.label }}</span>
        </RouterLink>

        <!-- Recursive Children -->
        <div v-if="hasChildren && isOpen" class="sb-children">
            <SidebarNavItem
                v-for="child in item.children"
                :key="child.key"
                :item="child"
                :depth="depth + 1"
                :open-keys="openKeys"
                @toggle="(k) => emit('toggle', k)"
                @navigate="emit('navigate')"
            />
        </div>
    </div>
</template>
