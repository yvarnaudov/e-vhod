<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { money } from '@/money';
import { t } from '@/i18n';

defineProps({ schedules: Array, can: Object });

const currency = usePage().props.auth.tenant.currency;
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('fees.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('fees.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.fee-schedules.create')">{{ t('fees.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!schedules.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="s in schedules" :key="s.id" class="px-4 py-3" :class="{ 'opacity-60': !s.active }">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.fee-schedules.show', { fee_schedule: s.id })" :class="['min-h-6 font-medium text-ink', link]">{{ s.name }}</Link>
                        <span class="figure shrink-0 text-lg font-semibold">{{ money(s.amount, currency) }}</span>
                    </div>
                    <p class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-2"><span>{{ s.method }}</span><span>{{ s.frequency }}</span><StatusChip v-if="!s.active" tone="muted">{{ t('fees.inactive') }}</StatusChip></p>
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('fees.name') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('fees.method') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('fees.amount') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('fees.frequency') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!schedules.length"><td colspan="4" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="s in schedules" :key="s.id" class="transition-colors duration-(--dur-micro) hover:bg-paper" :class="{ 'opacity-60': !s.active }">
                            <td class="px-4 py-2.5 font-medium">
                                <Link :href="route('tenant.fee-schedules.show', { fee_schedule: s.id })" :class="['text-ink', link]">{{ s.name }}</Link>
                                <StatusChip v-if="!s.active" tone="muted" class="ms-2">{{ t('fees.inactive') }}</StatusChip>
                            </td>
                            <td class="px-4 py-2.5 text-ink-2">{{ s.method }}</td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right font-medium text-ink">{{ money(s.amount, currency) }}</td>
                            <td class="px-4 py-2.5 text-ink-2">{{ s.frequency }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
