<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ contracts: Array, filters: Object, states: Array, can: Object });

const currency = usePage().props.auth.tenant.currency;
const apply = (key, value) => router.get(route('tenant.contracts.index'), { ...props.filters, [key]: value || undefined }, { preserveState: true, replace: true });
const tone = { expiring: 'warn', expired: 'error', active: 'success', open_ended: 'muted' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('contracts.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('contracts.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.contracts.create')">{{ t('contracts.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:flex">
                <SelectInput :model-value="filters.state ?? ''" :aria-label="t('contracts.state')" class="lg:!w-auto" @change="apply('state', $event.target.value)">
                    <option value="">{{ t('contracts.all_states') }}</option>
                    <option v-for="s in states" :key="s.value" :value="s.value">{{ s.label }}</option>
                </SelectInput>
            </div>

            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!contracts.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="c in contracts" :key="c.id" class="px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.contracts.show', { contract: c.id })" :class="['min-h-6 font-medium text-ink', link]">{{ c.subject }}</Link>
                        <StatusChip :tone="tone[c.state] ?? 'neutral'">{{ c.state_label }}</StatusChip>
                    </div>
                    <p class="mt-0.5 flex flex-wrap gap-x-3 text-sm text-ink-2"><span>{{ c.supplier }}</span></p>
                    <p class="mt-1 flex flex-wrap items-center gap-x-3 text-sm text-ink-2">
                        <span v-if="c.ends_on">{{ t('contracts.ends_on') }} <span class="figure text-ink">{{ fdate(c.ends_on) }}</span><template v-if="c.state === 'expiring'"> ({{ t('contracts.days_left', { days: c.days_left }) }})</template></span>
                        <span v-if="c.amount" class="figure font-medium text-ink">{{ money(c.amount, currency) }}</span>
                    </p>
                </li>
            </ul>

            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('contracts.subject') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('contracts.supplier') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('contracts.ends_on') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('contracts.state') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('contracts.amount') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!contracts.length"><td colspan="5" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="c in contracts" :key="c.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="px-4 py-2.5 font-medium"><Link :href="route('tenant.contracts.show', { contract: c.id })" :class="['text-ink', link]">{{ c.subject }}</Link></td>
                            <td class="px-4 py-2.5 text-ink-2">{{ c.supplier }}</td>
                            <td class="px-4 py-2.5 text-ink-2"><span v-if="c.ends_on" class="figure">{{ fdate(c.ends_on) }}</span><span v-if="c.state === 'expiring'" class="ms-1 text-[0.8125rem] text-muted">({{ t('contracts.days_left', { days: c.days_left }) }})</span></td>
                            <td class="px-4 py-2.5"><StatusChip :tone="tone[c.state] ?? 'neutral'">{{ c.state_label }}</StatusChip></td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right font-medium text-ink">{{ c.amount ? money(c.amount, currency) : '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
