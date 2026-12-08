<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link } from '@inertiajs/vue3';
import { fdate } from '@/money';
import { t } from '@/i18n';

defineProps({ surveys: Object });
</script>

<template>
    <Head :title="t('portal.surveys')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('portal.surveys') }}</PageHeader></template>

        <div class="max-w-7xl space-y-3 px-4 py-6 sm:space-y-4 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!surveys.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('portal.no_surveys') }}</p>
            <Link v-for="s in surveys.data" :key="s.id" :href="route('tenant.portal.surveys.show', { survey: s.id })" class="block rounded-lg bg-paper-2 p-4 shadow-panel transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:p-5">
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <h2 class="min-w-0 break-words font-semibold text-ink">{{ s.title }}</h2>
                    <StatusChip v-if="s.todo" tone="warn">{{ t('portal.survey_todo', { count: s.todo }) }}</StatusChip>
                    <StatusChip v-else-if="s.state === 'open'" tone="success">{{ t('portal.survey_answered') }}</StatusChip>
                    <StatusChip v-if="s.state === 'closed'" tone="muted">{{ s.state_label }}</StatusChip>
                </div>
                <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span>{{ s.building }}</span><span v-if="s.closes_at && s.state === 'open'" class="figure">{{ t('portal.survey_closes', { date: fdate(s.closes_at) }) }}</span></p>
            </Link>
            <Pager :paginator="surveys" />
        </div>
    </AuthenticatedLayout>
</template>
