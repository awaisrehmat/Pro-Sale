<script setup>
import { ref } from 'vue';
import { RouterLink } from 'vue-router';

const props = defineProps({
    node: { type: Object, required: true },
    depth: { type: Number, default: 0 },
});

const expanded = ref(true);

const initials = (name) =>
    (name || 'EM')
        .split(/\s+/)
        .map((p) => p[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();
</script>

<template>
    <div class="org-branch">
        <div class="org-node-card">
            <div style="display: flex; justify-content: center">
                <div class="hr-avatar" style="width: 44px; height: 44px; font-size: 13px">
                    <img v-if="node.photo_url" :src="node.photo_url" :alt="node.name" />
                    <template v-else>{{ initials(node.name) }}</template>
                </div>
            </div>
            <RouterLink :to="`/hr/employees/${node.id}`" style="text-decoration: none">
                <strong>{{ node.name }}</strong>
            </RouterLink>
            <small>{{ node.designation }}</small>
            <span class="org-node-dept">{{ node.department }} · {{ node.employee_code }}</span>
            <div v-if="node.children && node.children.length" style="margin-top: 9px">
                <button
                    type="button"
                    class="hrd-btn-ghost"
                    style="padding: 3px 9px; font-size: 12px; border-radius: 999px"
                    @click="expanded = !expanded"
                >
                    {{ expanded ? 'Hide' : 'Show' }} {{ node.children.length }} report{{ node.children.length > 1 ? 's' : '' }}
                </button>
            </div>
        </div>

        <div v-if="expanded && node.children && node.children.length" class="org-children">
            <div v-for="child in node.children" :key="child.id" class="org-child-wrap">
                <OrgChartNode :node="child" :depth="depth + 1" />
            </div>
        </div>
    </div>
</template>
