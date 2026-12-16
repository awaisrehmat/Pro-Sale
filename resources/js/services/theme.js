import { ref } from 'vue';

const STORAGE_KEY = 'erp_theme';

function resolveInitialTheme() {
    if (typeof window === 'undefined') return 'light';
    const saved = localStorage.getItem(STORAGE_KEY);
    if (saved === 'dark' || saved === 'light') return saved;
    return 'light';
}

export const theme = ref(resolveInitialTheme());

export function applyTheme(value) {
    const next = value === 'dark' ? 'dark' : 'light';
    theme.value = next;
    if (typeof document !== 'undefined') {
        document.documentElement.classList.toggle('dark-layout', next === 'dark');
        document.documentElement.setAttribute('data-theme', next);
    }
    if (typeof localStorage !== 'undefined') {
        localStorage.setItem(STORAGE_KEY, next);
    }
}

export function toggleTheme() {
    applyTheme(theme.value === 'dark' ? 'light' : 'dark');
}

export function initTheme() {
    applyTheme(theme.value);
}
