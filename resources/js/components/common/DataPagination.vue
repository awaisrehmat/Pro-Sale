<script setup>
import { computed } from 'vue';

const props = defineProps({
    page: { type: Number, default: 1 },
    lastPage: { type: Number, default: 1 },
    total: { type: Number, default: 0 },
    perPage: { type: Number, default: 15 },
    from: { type: Number, default: null },
    to: { type: Number, default: null },
    perPageOptions: { type: Array, default: () => [10, 15, 25, 50, 100] },
    showPerPage: { type: Boolean, default: true },
    loading: { type: Boolean, default: false },
});

const emit = defineEmits(['page-change', 'per-page-change']);

const safeLast = computed(() => Math.max(1, Number(props.lastPage || 1)));
const safePage = computed(() => Math.min(Math.max(1, Number(props.page || 1)), safeLast.value));
const safeTotal = computed(() => Math.max(0, Number(props.total || 0)));

const rangeFrom = computed(() => {
    if (safeTotal.value === 0) return 0;
    if (props.from !== null && props.from !== undefined) return props.from;
    return (safePage.value - 1) * props.perPage + 1;
});

const rangeTo = computed(() => {
    if (safeTotal.value === 0) return 0;
    if (props.to !== null && props.to !== undefined) return props.to;
    return Math.min(safeTotal.value, safePage.value * props.perPage);
});

const visiblePages = computed(() => {
    const totalP = safeLast.value;
    const cur = safePage.value;
    if (totalP <= 7) {
        return Array.from({ length: totalP }, (_, i) => i + 1);
    }
    const pages = [1];
    const start = Math.max(2, cur - 1);
    const end = Math.min(totalP - 1, cur + 1);
    if (start > 2) pages.push('…');
    for (let p = start; p <= end; p++) pages.push(p);
    if (end < totalP - 1) pages.push('…');
    pages.push(totalP);
    return pages;
});

function go(p) {
    const target = Math.min(Math.max(1, Number(p)), safeLast.value);
    if (target === safePage.value || props.loading) return;
    emit('page-change', target);
}

function onPerPage(e) {
    const val = Number(e.target.value);
    if (val > 0) emit('per-page-change', val);
}
</script>

<template>
    <div v-if="safeTotal > 0" class="dp-bar" role="navigation" aria-label="Table Pagination">
        <div class="dp-info">
            Showing <strong>{{ rangeFrom }}–{{ rangeTo }}</strong> of <strong>{{ safeTotal.toLocaleString() }}</strong>
        </div>

        <div class="dp-controls">
            <label v-if="showPerPage" class="dp-size">
                <span>Rows:</span>
                <select :value="perPage" :disabled="loading" @change="onPerPage">
                    <option v-for="opt in perPageOptions" :key="opt" :value="opt">{{ opt }}</option>
                </select>
            </label>

            <div class="dp-pages">
                <button
                    type="button"
                    class="dp-btn"
                    :disabled="loading || safePage <= 1"
                    @click="go(safePage - 1)"
                >
                    ‹ Prev
                </button>

                <template v-for="(p, idx) in visiblePages" :key="`${p}-${idx}`">
                    <span v-if="p === '…'" class="dp-ellipsis">…</span>
                    <button
                        v-else
                        type="button"
                        class="dp-btn dp-num"
                        :class="{ active: p === safePage }"
                        :disabled="loading"
                        @click="go(p)"
                    >
                        {{ p }}
                    </button>
                </template>

                <button
                    type="button"
                    class="dp-btn"
                    :disabled="loading || safePage >= safeLast"
                    @click="go(safePage + 1)"
                >
                    Next ›
                </button>
            </div>
        </div>
    </div>
</template>
