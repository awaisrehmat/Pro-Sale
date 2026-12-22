<script setup>
import { computed } from 'vue';
import { networkState } from '../../services/ux';

const active = computed(() => networkState.pendingCount > 0 || networkState.routeLoading);
</script>

<template>
    <div class="ux-progress-track" :class="{ 'is-active': active }" aria-hidden="true">
        <div class="ux-progress-bar"></div>
    </div>
</template>
