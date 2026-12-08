<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({
    href: {
        type: String,
        required: true,
    },
    icon: {
        type: String,
        default: null,
    },
});
</script>

<template>
    <Link
        :href="href"
        class="flex min-h-11 w-full items-center px-4 text-start text-sm text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule sm:min-h-10"
    >
        <svg v-if="icon" class="me-3 size-5 shrink-0 text-ink-2" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icon" /></svg>
        <slot />
    </Link>
</template>
