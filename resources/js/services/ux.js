import { reactive } from 'vue';

export const toastState = reactive({
    items: [],
});

export const networkState = reactive({
    pendingCount: 0,
    routeLoading: false,
});

let nextId = 1;

export function pushToast({ type = 'info', title = '', message = '', duration = 3600 } = {}) {
    if (!message && !title) return;
    const id = nextId++;
    const item = { id, type, title, message, duration };
    toastState.items.push(item);
    if (toastState.items.length > 4) {
        toastState.items.shift();
    }
    if (duration > 0) {
        setTimeout(() => dismissToast(id), duration);
    }
}

export function dismissToast(id) {
    const idx = toastState.items.findIndex((t) => t.id === id);
    if (idx !== -1) toastState.items.splice(idx, 1);
}

export const toast = {
    success(message, title = 'Completed') {
        pushToast({ type: 'success', title, message, duration: 3400 });
    },
    error(message, title = 'Action Required') {
        pushToast({ type: 'error', title, message, duration: 4800 });
    },
    info(message, title = 'Notice') {
        pushToast({ type: 'info', title, message, duration: 3200 });
    },
};
