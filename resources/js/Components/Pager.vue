<script setup>
import { Link } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ paginator: Object });

// Both pagination shapes: the plain paginator and the resource collection (meta + links).
const last = (p) => p.last_page ?? p.meta?.last_page ?? 1;
const prev = (p) => p.prev_page_url ?? p.links?.prev ?? null;
const next = (p) => p.next_page_url ?? p.links?.next ?? null;

const pageLink = 'inline-flex min-h-11 items-center rounded-md border border-rule-2 bg-paper-2 px-4 text-sm font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule sm:min-h-10';
</script>

<template>
    <nav v-if="last(paginator) > 1" class="flex justify-between gap-3">
        <Link v-if="prev(paginator)" :href="prev(paginator)" :class="pageLink">{{ t('common.previous') }}</Link><span v-else />
        <Link v-if="next(paginator)" :href="next(paginator)" :class="pageLink">{{ t('common.next') }}</Link>
    </nav>
</template>
