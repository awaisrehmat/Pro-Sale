<script setup>
import { computed } from 'vue';
import AppIcon from '../common/AppIcon.vue';

const props = defineProps({
    // 'gen' | 'hr' | 'fin' | 'dis' | 'pending'
    active: { type: String, default: 'gen' },
    // { gen: bool, hr: bool, fin: bool, dis: bool, pending: bool }
    state: { type: Object, default: () => ({}) },
    counts: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['select']);

const baseSteps = [
    { key: 'gen', no: 1, title: 'Salary Generation', icon: 'file', hint: 'Review ded/OT & proceed' },
    { key: 'hr', no: 2, title: 'HR Approval', icon: 'shield', hint: 'Verify & send to Finance' },
    { key: 'fin', no: 3, title: 'Finance Approval', icon: 'ledger', hint: 'Sync dues & post GL' },
    { key: 'dis', no: 4, title: 'Salary Distribution', icon: 'payment', hint: 'All / Bank / Cash payout' },
    { key: 'pending', no: 5, title: 'Pending Salaries', icon: 'alert', hint: 'Held salary release' },
];

const activeIndex = computed(() => {
    const idx = baseSteps.findIndex((s) => s.key === props.active);
    return idx === -1 ? 0 : idx;
});

const steps = computed(() =>
    baseSteps.map((s, idx) => {
        const isActive = s.key === props.active;
        const isCurrent = Boolean(props.state?.[s.key]);
        const count = Number(props.counts?.[s.key] ?? 0);
        return {
            ...s,
            idx,
            isActive,
            isCurrent,
            count,
            statusLabel: count > 0 ? `${count} employee${count === 1 ? '' : 's'}` : isActive ? 'No pending rows' : s.hint,
        };
    })
);
</script>

<template>
    <div class="pf-wrap">
        <ol class="pf-track" role="list" aria-label="5-Stage Payroll Processing Pipeline">
            <li
                v-for="step in steps"
                :key="step.key"
                class="pf-step"
                :class="{ 'is-active': step.isActive, 'is-current': step.isCurrent, 'is-done': step.idx < activeIndex }"
            >
                <span v-if="step.idx !== 0" class="pf-line" :class="{ filled: step.idx <= activeIndex }" aria-hidden="true"></span>
                <button type="button" class="pf-node" @click="emit('select', step.key)">
                    <span v-if="step.isCurrent" class="pf-badge">
                        <span class="pf-badge-dot"></span>{{ step.count || 'Action' }}
                    </span>
                    <span v-else-if="step.count > 0" class="pf-count-tag">{{ step.count }}</span>

                    <span class="pf-icon">
                        <AppIcon :name="step.icon" :size="18" />
                    </span>

                    <span class="pf-text">
                        <span class="pf-index">Step {{ step.no }}</span>
                        <span class="pf-title">{{ step.title }}</span>
                        <span class="pf-status">{{ step.statusLabel }}</span>
                    </span>
                </button>
            </li>
        </ol>
    </div>
</template>

<style scoped>
.pf-wrap {
    background: var(--hr-surface, #ffffff);
    border: 1px solid var(--hr-border, #eaecf2);
    border-radius: 14px;
    padding: 16px 12px 14px;
    box-shadow: var(--hr-shadow, 0 4px 18px rgba(20, 27, 45, 0.05));
    margin-bottom: 18px;
    overflow-x: auto;
}
.pf-track {
    display: flex;
    align-items: stretch;
    list-style: none;
    margin: 0;
    padding: 0;
    min-width: 680px;
}
.pf-step {
    position: relative;
    flex: 1 1 0;
    display: flex;
    justify-content: center;
}
.pf-line {
    position: absolute;
    top: 30px;
    right: 50%;
    width: 100%;
    height: 3px;
    background: var(--hr-border, #eaecf2);
    z-index: 0;
}
.pf-line.filled {
    background: linear-gradient(90deg, #7367f0, #5b52e5);
    opacity: 0.65;
}
.pf-node {
    position: relative;
    z-index: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 7px;
    padding: 8px 10px;
    border: 1px solid transparent;
    border-radius: 12px;
    background: transparent;
    color: var(--hr-text, #1e2433);
    cursor: pointer;
    box-shadow: none;
    width: 100%;
    max-width: 185px;
    transition: background 0.16s ease, border-color 0.16s ease, transform 0.16s ease;
}
.pf-node:hover {
    background: rgba(115, 103, 240, 0.08);
    transform: translateY(-1px);
}
.pf-step.is-active .pf-node {
    background: rgba(115, 103, 240, 0.1);
    border-color: rgba(115, 103, 240, 0.35);
}
.pf-icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    background: var(--hr-surface-alt, #f8f9fc);
    border: 1.5px solid var(--hr-border, #eaecf2);
    color: var(--hr-muted, #6c7589);
    display: grid;
    place-items: center;
    transition: all 0.16s ease;
}
.pf-step.is-active .pf-icon,
.pf-step.is-done .pf-icon {
    background: linear-gradient(135deg, #7367f0 0%, #5b52e5 100%);
    border-color: transparent;
    color: #fff;
    box-shadow: 0 6px 16px rgba(115, 103, 240, 0.35);
}
.pf-step.is-current:not(.is-active) .pf-icon {
    border-color: #f59e0b;
    color: #d97706;
    background: rgba(245, 158, 11, 0.12);
}
.pf-badge {
    position: absolute;
    top: 2px;
    right: 6px;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 7px;
    border-radius: 999px;
    background: rgba(245, 158, 11, 0.16);
    color: #d97706;
    font-size: 11.5px;
    font-weight: 800;
}
.pf-badge-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #f59e0b;
    animation: pfPulse 1.4s infinite;
}
.pf-count-tag {
    position: absolute;
    top: 2px;
    right: 8px;
    padding: 2px 7px;
    border-radius: 999px;
    background: rgba(115, 103, 240, 0.14);
    color: #7367f0;
    font-size: 12px;
    font-weight: 800;
}
.pf-text { text-align: center; }
.pf-index { display: block; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; color: #7367f0; }
.pf-title { display: block; font-size: 13.5px; font-weight: 800; color: var(--hr-text, #1e2433); margin-top: 2px; }
.pf-status { display: block; font-size: 12px; color: var(--hr-muted, #6c7589); margin-top: 2px; }
@keyframes pfPulse {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: 0.45; transform: scale(1.3); }
}
</style>
