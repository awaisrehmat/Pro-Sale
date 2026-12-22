import { computed, ref, watch } from 'vue';

/**
 * Client-side reactive pagination helper for any array-backed table.
 * Accepts a getter or ref returning an array and returns sliced page items + DataPagination bindings.
 */
export function useClientPagination(itemsSource, initialPerPage = 15) {
    const page = ref(1);
    const perPage = ref(initialPerPage);

    const allItems = computed(() => {
        const val = typeof itemsSource === 'function' ? itemsSource() : itemsSource.value;
        return Array.isArray(val) ? val : [];
    });

    const total = computed(() => allItems.value.length);
    const lastPage = computed(() => Math.max(1, Math.ceil(total.value / Math.max(1, perPage.value))));

    watch([total, perPage], () => {
        if (page.value > lastPage.value) {
            page.value = lastPage.value;
        }
    });

    const pagedItems = computed(() => {
        const start = (page.value - 1) * perPage.value;
        return allItems.value.slice(start, start + perPage.value);
    });

    function setPage(p) {
        page.value = Math.min(Math.max(1, Number(p || 1)), lastPage.value);
    }

    function setPerPage(size) {
        perPage.value = Math.max(1, Number(size || initialPerPage));
        page.value = 1;
    }

    function reset() {
        page.value = 1;
    }

    return {
        page,
        perPage,
        total,
        lastPage,
        pagedItems,
        setPage,
        setPerPage,
        reset,
    };
}
