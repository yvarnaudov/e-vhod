<script setup>
import { Link } from '@inertiajs/vue3';

// The top of a page, for the layout's `header` slot: an optional way back, the title, a line under it and the page's actions.
defineProps({ backHref: String, backLabel: String });
</script>

<template>
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
            <Link v-if="backHref" :href="backHref" class="inline-flex min-h-8 items-center gap-1 text-sm font-medium text-link hover:underline">
                <svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5l-5 5 5 5" /></svg>{{ backLabel }}
            </Link>
            <h1 class="page-title flex flex-wrap items-center gap-x-3 gap-y-1" :class="backHref ? 'mt-1' : ''"><slot /></h1>
            <p v-if="$slots.meta" class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-sm text-ink-2"><slot name="meta" /></p>
        </div>
        <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2"><slot name="actions" /></div>
    </div>
</template>

<style scoped>
.page-title { min-width: 0; overflow-wrap: break-word; }
</style>
