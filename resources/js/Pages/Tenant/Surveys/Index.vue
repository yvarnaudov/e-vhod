<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link } from '@inertiajs/vue3';
import { fdate } from '@/money';
import { t } from '@/i18n';

defineProps({ surveys: Object, can: Object });

const tone = { draft: 'neutral', open: 'success', closed: 'muted' };
</script>

<template>
    <Head :title="t('surveys.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('surveys.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.surveys.create')">{{ t('surveys.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!surveys.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('common.empty') }}</p>
            <ul class="space-y-3">
                <li v-for="s in surveys.data" :key="s.id">
                    <Link :href="route('tenant.surveys.show', { survey: s.id })" class="block rounded-lg bg-paper-2 p-4 shadow-panel transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:p-5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <h2 class="min-w-0 break-words font-semibold text-ink">{{ s.title }}</h2>
                            <span class="flex flex-wrap gap-1">
                                <StatusChip :tone="tone[s.state] ?? 'neutral'">{{ s.state_label }}</StatusChip>
                                <StatusChip>{{ s.anonymous ? t('surveys.anonymous_chip') : t('surveys.named_chip') }}</StatusChip>
                            </span>
                        </div>
                        <p class="mt-2 flex flex-wrap gap-x-3 gap-y-0.5 text-[0.8125rem] text-muted">
                            <span>{{ s.building }}</span>
                            <span v-if="s.units !== null" class="figure">{{ t('surveys.participation_count', { answered: s.answered, units: s.units }) }}</span>
                            <span v-if="s.closes_at && s.state !== 'closed'" class="figure">{{ t('surveys.closes', { date: fdate(s.closes_at) }) }}</span>
                            <span class="figure">{{ fdate(s.created_at) }}</span>
                        </p>
                    </Link>
                </li>
            </ul>

            <Pager :paginator="surveys" />
        </div>
    </AuthenticatedLayout>
</template>
