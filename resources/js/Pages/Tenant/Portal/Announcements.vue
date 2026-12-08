<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ announcements: Object });
</script>

<template>
    <Head :title="t('portal.announcements')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('portal.announcements') }}</PageHeader></template>

        <div class="max-w-7xl space-y-3 px-4 py-6 sm:space-y-4 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!announcements.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('portal.no_announcements') }}</p>
            <Link v-for="a in announcements.data" :key="a.id" :href="route('tenant.portal.announcements.show', { announcement: a.id })" class="block rounded-lg bg-paper-2 p-4 shadow-panel transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:p-5">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <h2 class="item-title font-semibold text-ink">{{ a.title }}</h2>
                    <StatusChip v-if="a.pinned" tone="accent">{{ t('portal.pinned') }}</StatusChip>
                    <StatusChip v-if="!a.read" tone="warn">{{ t('portal.new') }}</StatusChip>
                </div>
                <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span class="figure">{{ a.at }}</span><span v-if="a.building">{{ a.building }}</span></p>
                <p class="mt-2 text-sm text-ink-2">{{ a.excerpt }}</p>
            </Link>
            <Pager :paginator="announcements" />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.item-title { min-width: 0; overflow-wrap: break-word; }
</style>
