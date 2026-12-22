<script setup>
import { dismissToast, toastState } from '../../services/ux';
</script>

<template>
    <div class="ux-toast-stack" role="status" aria-live="polite">
        <TransitionGroup name="ux-toast">
            <div v-for="t in toastState.items" :key="t.id" class="ux-toast" :class="`ux-toast--${t.type}`">
                <div class="ux-toast__icon">
                    <svg v-if="t.type === 'success'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 6 9 17l-5-5" />
                    </svg>
                    <svg v-else-if="t.type === 'error'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10" /><path d="M12 8v4M12 16h.01" />
                    </svg>
                    <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10" /><path d="M12 16v-4M12 8h.01" />
                    </svg>
                </div>
                <div class="ux-toast__body">
                    <strong v-if="t.title">{{ t.title }}</strong>
                    <p>{{ t.message }}</p>
                </div>
                <button type="button" class="ux-toast__close" aria-label="Dismiss" @click="dismissToast(t.id)">✕</button>
            </div>
        </TransitionGroup>
    </div>
</template>
