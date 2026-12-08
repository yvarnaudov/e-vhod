<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head } from '@inertiajs/vue3';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

defineProps({ unit: Object, charges: Array, payments: Array, currency: String });

// Mobile first: cards on a phone, tables from `md:`.
const statusTone = { open: 'neutral', partial: 'warn', paid: 'success', void: 'muted' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="unit.label" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.portal.home')" :back-label="t('portal.back')">
                {{ unit.label }}
                <template #meta><span>{{ unit.building }}</span></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel :title="t('portal.charges')" flush>
                <p v-if="!charges.length" class="px-4 pb-4 text-sm text-ink-2 sm:px-6">{{ t('portal.no_charges') }}</p>
                <template v-else>
                    <ul class="divide-y divide-rule border-t border-rule md:hidden">
                        <li v-for="c in charges" :key="c.id" class="px-4 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <span class="text-sm text-ink">{{ c.description }}</span>
                                <span class="figure shrink-0 font-semibold" :class="c.overdue ? 'text-error' : 'text-ink'">{{ money(c.outstanding, currency) }}</span>
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                <span class="figure" :class="c.overdue ? 'text-error' : 'text-ink-2'">{{ fdate(c.due_date) }}</span>
                                <span class="figure text-ink-2">{{ t('portal.amount') }} {{ money(c.amount, currency) }}</span>
                                <StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip>
                            </div>
                        </li>
                    </ul>
                    <div class="hidden overflow-x-auto border-t border-rule md:block">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <thead class="bg-paper-3 text-left text-ink-2"><tr>
                                <th scope="col" class="px-6 py-2.5 font-medium">{{ t('portal.description') }}</th>
                                <th scope="col" class="px-3 py-2.5 font-medium">{{ t('portal.due_date') }}</th>
                                <th scope="col" class="px-3 py-2.5 text-right font-medium">{{ t('portal.amount') }}</th>
                                <th scope="col" class="px-3 py-2.5 text-right font-medium">{{ t('portal.left') }}</th>
                                <th scope="col" class="px-6 py-2.5 font-medium">{{ t('portal.status') }}</th>
                            </tr></thead>
                            <tbody class="divide-y divide-rule">
                                <tr v-for="c in charges" :key="c.id">
                                    <td class="px-6 py-2.5 text-ink">{{ c.description }}</td>
                                    <td class="figure whitespace-nowrap px-3 py-2.5" :class="c.overdue ? 'text-error' : 'text-ink-2'">{{ fdate(c.due_date) }}</td>
                                    <td class="figure whitespace-nowrap px-3 py-2.5 text-right text-ink-2">{{ money(c.amount, currency) }}</td>
                                    <td class="figure whitespace-nowrap px-3 py-2.5 text-right font-medium" :class="c.overdue ? 'text-error' : 'text-ink'">{{ money(c.outstanding, currency) }}</td>
                                    <td class="px-6 py-2.5"><StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </Panel>

            <Panel :title="t('portal.payments')" flush>
                <p v-if="!payments.length" class="px-4 pb-4 text-sm text-ink-2 sm:px-6">{{ t('portal.no_payments') }}</p>
                <template v-else>
                    <ul class="divide-y divide-rule border-t border-rule md:hidden">
                        <li v-for="p in payments" :key="p.id" class="px-4 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <a :href="route('tenant.portal.receipt', { payment: p.id })" target="_blank" rel="noopener" :class="['figure min-h-6 font-medium text-ink', link]">{{ p.receipt_number }}</a>
                                <span class="figure shrink-0 font-semibold">{{ money(p.amount, currency) }}</span>
                            </div>
                            <p class="mt-1 flex flex-wrap gap-x-3 text-sm text-ink-2"><span class="figure">{{ fdate(p.received_on) }}</span><span>{{ p.method_label }}</span></p>
                        </li>
                    </ul>
                    <div class="hidden overflow-x-auto border-t border-rule md:block">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <thead class="bg-paper-3 text-left text-ink-2"><tr>
                                <th scope="col" class="px-6 py-2.5 font-medium">{{ t('portal.date') }}</th>
                                <th scope="col" class="px-3 py-2.5 font-medium">{{ t('portal.method') }}</th>
                                <th scope="col" class="px-3 py-2.5 text-right font-medium">{{ t('portal.amount') }}</th>
                                <th scope="col" class="px-6 py-2.5 font-medium">{{ t('portal.receipt') }}</th>
                            </tr></thead>
                            <tbody class="divide-y divide-rule">
                                <tr v-for="p in payments" :key="p.id">
                                    <td class="figure whitespace-nowrap px-6 py-2.5 text-ink-2">{{ fdate(p.received_on) }}</td>
                                    <td class="px-3 py-2.5 text-ink-2">{{ p.method_label }}</td>
                                    <td class="figure whitespace-nowrap px-3 py-2.5 text-right font-medium text-ink">{{ money(p.amount, currency) }}</td>
                                    <td class="px-6 py-2.5"><a :href="route('tenant.portal.receipt', { payment: p.id })" target="_blank" rel="noopener" :class="['figure text-ink', link]">{{ p.receipt_number }}</a></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
