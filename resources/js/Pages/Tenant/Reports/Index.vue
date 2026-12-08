<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ reports: Array });
</script>

<template>
    <Head :title="t('reports.title')" />

    <AuthenticatedLayout>
        <template #header><h1>{{ t('reports.title') }}</h1></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <ul class="grid gap-3 sm:grid-cols-2 sm:gap-4">
                <li v-for="r in reports" :key="r.type">
                    <Link :href="route('tenant.reports.show', { type: r.type })" class="block h-full rounded-lg bg-paper-2 p-4 shadow-panel transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:p-5">
                        <h2 class="report-title text-base font-semibold text-ink">{{ r.title }}</h2>
                        <p class="mt-1 text-sm text-ink-2">{{ r.description }}</p>
                    </Link>
                </li>
            </ul>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.report-title { min-width: 0; overflow-wrap: break-word; }
</style>
