<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { theme, toggleTheme } from '../../services/theme';
import { toast } from '../../services/ux';

const props = defineProps({
    open: { type: Boolean, default: false },
    items: { type: Array, default: () => [] },
});

const emit = defineEmits(['close', 'open', 'toggle-sidebar']);
const router = useRouter();
const inputRef = ref(null);
const query = ref('');
const activeIndex = ref(0);

const RECENT_KEY = 'erp_recent_routes_v1';
const recentPaths = ref([]);

function loadRecent() {
    try {
        const raw = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
        recentPaths.value = Array.isArray(raw) ? raw.slice(0, 5) : [];
    } catch {
        recentPaths.value = [];
    }
}

function recordRecent(to) {
    if (!to) return;
    const next = [to, ...recentPaths.value.filter((p) => p !== to)].slice(0, 5);
    recentPaths.value = next;
    try {
        localStorage.setItem(RECENT_KEY, JSON.stringify(next));
    } catch {}
}

const quickActions = computed(() => [
    {
        id: 'act-theme',
        label: theme.value === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode',
        section: 'Preferences',
        trail: 'Instant Appearance',
        kind: 'action',
        run: () => {
            toggleTheme();
            toast.info(`Switched to ${theme.value === 'dark' ? 'Dark' : 'Light'} Mode`, 'Theme Updated');
        },
    },
    {
        id: 'act-sidebar',
        label: 'Toggle Compact Sidebar',
        section: 'Preferences',
        trail: 'Workspace Layout',
        kind: 'action',
        run: () => emit('toggle-sidebar'),
    },
]);

const results = computed(() => {
    const q = query.value.trim().toLowerCase();
    const allNav = props.items.map((item) => ({ ...item, kind: 'route' }));

    if (!q) {
        const recent = recentPaths.value
            .map((path) => allNav.find((n) => n.to === path))
            .filter(Boolean)
            .map((n) => ({ ...n, section: 'Recently Visited' }));
        const dashboards = allNav.filter((n) => n.section === 'Dashboards');
        const rest = allNav.filter((n) => n.section !== 'Dashboards' && !recentPaths.value.includes(n.to)).slice(0, 10);
        return [...recent, ...dashboards, ...quickActions.value, ...rest];
    }

    const terms = q.split(/\s+/).filter(Boolean);
    const matches = [...allNav, ...quickActions.value].filter((entry) => {
        const haystack = `${entry.label} ${entry.section || ''} ${entry.trail || ''} ${entry.to || ''}`.toLowerCase();
        return terms.every((t) => haystack.includes(t));
    });
    return matches.slice(0, 18);
});

watch(
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            loadRecent();
            query.value = '';
            activeIndex.value = 0;
            await nextTick();
            inputRef.value?.focus();
        }
    }
);

watch(query, () => {
    activeIndex.value = 0;
});

function selectEntry(entry) {
    if (!entry) return;
    if (entry.kind === 'action' && typeof entry.run === 'function') {
        entry.run();
    } else if (entry.to) {
        recordRecent(entry.to);
        router.push(entry.to);
    }
    emit('close');
}

function onKeydown(e) {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        if (props.open) {
            emit('close');
        } else {
            emit('open');
        }
        return;
    }
    if (!props.open) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        emit('close');
    } else if (e.key === 'ArrowDown') {
        e.preventDefault();
        activeIndex.value = Math.min(results.value.length - 1, activeIndex.value + 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        activeIndex.value = Math.max(0, activeIndex.value - 1);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        selectEntry(results.value[activeIndex.value]);
    }
}

onMounted(() => {
    loadRecent();
    window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <Transition name="ux-fade">
        <div v-if="open" class="ux-cmd-backdrop" @click.self="$emit('close')">
            <div class="ux-cmd-dialog" role="dialog" aria-modal="true" aria-label="Command Palette">
                <div class="ux-cmd-search">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="8" /><path d="m21 21-4.3-4.3" />
                    </svg>
                    <input
                        ref="inputRef"
                        v-model="query"
                        type="text"
                        placeholder="Jump to any page, dashboard, report, or action..."
                        autocomplete="off"
                    />
                    <kbd>ESC</kbd>
                </div>

                <div class="ux-cmd-list">
                    <div v-if="!results.length" class="ux-cmd-empty">
                        No matching pages or actions for "<strong>{{ query }}</strong>".
                    </div>
                    <button
                        v-for="(entry, idx) in results"
                        :key="entry.id || entry.to || idx"
                        type="button"
                        class="ux-cmd-item"
                        :class="{ 'is-active': idx === activeIndex }"
                        @mouseenter="activeIndex = idx"
                        @click="selectEntry(entry)"
                    >
                        <div class="ux-cmd-item__left">
                            <span class="ux-cmd-dot" :class="entry.kind === 'action' ? 'is-action' : ''"></span>
                            <div>
                                <strong>{{ entry.label }}</strong>
                                <small>{{ entry.trail || entry.section }}</small>
                            </div>
                        </div>
                        <span class="ux-cmd-pill">{{ entry.section || 'Action' }}</span>
                    </button>
                </div>

                <div class="ux-cmd-foot">
                    <span><kbd>↑</kbd><kbd>↓</kbd> Navigate</span>
                    <span><kbd>↵</kbd> Open</span>
                    <span><kbd>⌘K</kbd> Toggle anywhere</span>
                </div>
            </div>
        </div>
    </Transition>
</template>
