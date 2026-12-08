<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { money } from '@/money';
import { t } from '@/i18n';

defineProps({ campaigns: Array, can: Object });

const currency = usePage().props.auth.tenant.currency;
const statusTone = { draft: 'neutral', active: 'accent', closed: 'success', cancelled: 'muted' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
const bar = (p) => ({ transform: `scaleX(${Math.min(100, p) / 100})` });
</script>

<template>
    <Head :title="t('campaigns.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('campaigns.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.campaigns.create')">{{ t('campaigns.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p class="text-sm text-ink-2">{{ t('campaigns.intro') }}</p>

            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!campaigns.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="c in campaigns" :key="c.id" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.campaigns.show', { campaign: c.id })" :class="['min-h-6 font-medium text-ink', link]">{{ c.name }}</Link>
                        <StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip>
                    </div>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-sm text-ink-2"><span>{{ t('campaigns.target') }} <span class="figure text-ink">{{ money(c.target, currency) }}</span></span></p>
                    <div v-if="c.progress" class="mt-2">
                        <div class="h-2 overflow-hidden rounded-full bg-paper-3" aria-hidden="true"><div class="h-full origin-left rounded-full bg-success-ink" :style="bar(c.progress.percent)"></div></div>
                        <p class="mt-1 text-[0.8125rem] text-ink-2"><span class="figure">{{ money(c.progress.collected, currency) }}</span> / <span class="figure">{{ money(c.progress.charged, currency) }}</span> <span class="figure">({{ c.progress.percent }}%)</span></p>
                    </div>
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('campaigns.name') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('campaigns.status') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('campaigns.target') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('campaigns.progress') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!campaigns.length"><td colspan="4" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="c in campaigns" :key="c.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="px-4 py-2.5 font-medium"><Link :href="route('tenant.campaigns.show', { campaign: c.id })" :class="['text-ink', link]">{{ c.name }}</Link></td>
                            <td class="px-4 py-2.5"><StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip></td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right font-medium text-ink">{{ money(c.target, currency) }}</td>
                            <td class="w-64 px-4 py-2.5">
                                <template v-if="c.progress">
                                    <div class="h-2 overflow-hidden rounded-full bg-paper-3" aria-hidden="true"><div class="h-full origin-left rounded-full bg-success-ink" :style="bar(c.progress.percent)"></div></div>
                                    <p class="mt-1 text-[0.8125rem] text-ink-2"><span class="figure">{{ money(c.progress.collected, currency) }}</span> / <span class="figure">{{ money(c.progress.charged, currency) }}</span> <span class="figure">({{ c.progress.percent }}%)</span></p>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
