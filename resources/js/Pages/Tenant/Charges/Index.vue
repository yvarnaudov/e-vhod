<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FilterPanel from '@/Components/FilterPanel.vue';
import ReasonForm from '@/Components/ReasonForm.vue';
import Pager from '@/Components/Pager.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { onMounted, onUnmounted, reactive, ref } from 'vue';
import { money, fdate, fperiod } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ charges: Object, filters: Object, statuses: Array, totals: Object, can: Object });

const currency = usePage().props.auth.tenant.currency;
const filter = reactive({ period: props.filters.period ?? '', status: props.filters.status ?? '', overdue: props.filters.overdue ?? false });
const allPeriods = ref(filter.period === 'all');

const apply = () => router.get(route('tenant.charges.index'), Object.fromEntries(Object.entries({ ...filter, period: allPeriods.value ? 'all' : filter.period }).filter(([, v]) => v).map(([k, v]) => [k, v === true ? 1 : v])), { preserveState: true });

const generate = () => router.post(route('tenant.charges.generate'), { period: filter.period });

const voiding = ref(null);
const confirmVoid = (reason) => router.post(route('tenant.charges.void', { charge: voiding.value.id }), { reason }, { preserveScroll: true, onSuccess: () => { voiding.value = null; } });

// Both layouts are in the page and CSS shows one; the void form belongs to the one that is showing, so it is mounted once.
const wide = ref(false);
let query;
const follow = () => (wide.value = query.matches);
onMounted(() => { query = window.matchMedia('(min-width: 80rem)'); follow(); query.addEventListener('change', follow); });
onUnmounted(() => query?.removeEventListener('change', follow));

// Mobile first: the base styles are the phone layout, `sm:` and `md:` widen it.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted disabled:bg-paper-3 disabled:text-muted sm:h-10';
const chip = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium';
const statusTone = { open: 'bg-paper-3 text-ink', partial: 'bg-warn-tint text-warn-ink', paid: 'bg-success-tint text-success-ink', void: 'bg-paper-3 text-muted' };
const canVoid = (c) => props.can.generate && c.status !== 'void' && c.paid === '0.00';
</script>

<template>
    <Head :title="t('charges.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('charges.title') }}
                <template v-if="can.generate" #actions><PrimaryLink :href="route('tenant.charges.create')">{{ t('charges.add_manual') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <FilterPanel :active="[allPeriods, filter.status, filter.overdue].filter(Boolean).length" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <div>
                    <label for="charges-period" class="mb-1 block text-sm text-ink-2">{{ t('charges.period') }}</label>
                    <DateInput id="charges-period" v-model="filter.period" type="month" :disabled="allPeriods" :class="[field, 'lg:w-auto']" @change="apply" />
                </div>
                <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:self-end"><input v-model="allPeriods" type="checkbox" class="size-5 rounded" @change="apply" /> {{ t('charges.all_periods') }}</label>
                <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:self-end"><input v-model="filter.overdue" type="checkbox" class="size-5 rounded" @change="apply" /> {{ t('charges.only_overdue') }}</label>
                <select v-model="filter.status" :aria-label="t('charges.status')" :class="[field, 'sm:self-end lg:w-auto']" @change="apply">
                    <option value="">{{ t('charges.status') }}: {{ t('charges.all') }}</option>
                    <option value="unpaid">{{ t('charges.unpaid') }}</option>
                    <option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
                </select>
            </FilterPanel>
            <PrimaryButton v-if="can.generate && !allPeriods" type="button" class="w-full sm:w-auto" @click="generate">{{ t('charges.generate_all') }}</PrimaryButton>

            <dl class="grid grid-cols-3 divide-x divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <div class="px-3 py-3 sm:px-5 sm:py-4">
                    <dt class="text-sm text-ink-2">{{ t('charges.accrued') }}</dt>
                    <dd class="figure mt-1 text-base font-semibold sm:text-2xl">{{ money(totals.amount, currency) }}</dd>
                </div>
                <div class="px-3 py-3 sm:px-5 sm:py-4">
                    <dt class="text-sm text-ink-2">{{ t('charges.paid') }}</dt>
                    <dd class="figure mt-1 text-base font-semibold text-success-ink sm:text-2xl">{{ money(totals.paid, currency) }}</dd>
                </div>
                <div class="px-3 py-3 sm:px-5 sm:py-4">
                    <dt class="text-sm text-ink-2">{{ t('charges.outstanding') }}</dt>
                    <dd class="figure mt-1 text-base font-semibold sm:text-2xl">{{ money(totals.outstanding, currency) }}</dd>
                </div>
            </dl>

            <!-- Phone: one card per charge. -->
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel xl:hidden">
                <li v-if="!charges.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="c in charges.data" :key="c.id">
                    <div class="px-4 py-3" :class="{ 'opacity-60': c.status === 'void' }">
                        <div class="flex items-start justify-between gap-3">
                            <Link :href="route('tenant.units.show', { unit: c.unit_id })" class="min-w-0 font-medium text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link">
                                {{ c.unit }}
                            </Link>
                            <span class="figure shrink-0 text-lg font-semibold">{{ money(c.outstanding, currency) }}</span>
                        </div>
                        <p class="mt-1 text-sm text-ink-2">{{ c.description }}</p>
                        <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                            <div><dt class="text-[0.8125rem] text-muted">{{ t('charges.period') }}</dt><dd class="figure">{{ fperiod(c.period) }}</dd></div>
                            <div><dt class="text-[0.8125rem] text-muted">{{ t('charges.amount') }}</dt><dd class="figure">{{ money(c.amount, currency) }}</dd></div>
                            <div><dt class="text-[0.8125rem] text-muted">{{ t('charges.due') }}</dt><dd class="figure" :class="c.overdue ? 'text-error' : ''">{{ fdate(c.due_date) }}</dd></div>
                            <div><dt class="text-[0.8125rem] text-muted">{{ t('charges.status') }}</dt><dd class="mt-0.5 flex flex-wrap gap-1"><span :class="[chip, statusTone[c.status] ?? statusTone.open]">{{ c.status_label }}</span><span v-if="c.overdue" :class="[chip, 'bg-error-tint text-error']">{{ t('charges.overdue') }}</span></dd></div>
                        </dl>
                        <div v-if="canVoid(c)" class="mt-1 flex justify-end">
                            <button type="button" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" @click="voiding = c">{{ t('charges.void') }}</button>
                        </div>
                    </div>
                    <ReasonForm v-if="voiding?.id === c.id && !wide" :summary="`${c.unit}, ${c.description}`" :placeholder="t('charges.void_reason')" :action="t('charges.void')" @confirm="confirmVoid" @cancel="voiding = null" />
                </li>
            </ul>

            <!-- From xl: the table. -->
            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel xl:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('charges.period') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('charges.unit') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('charges.description') }}</th>
                            <th scope="col" class="px-3 py-3 text-right font-medium">{{ t('charges.amount') }}</th>
                            <th scope="col" class="px-3 py-3 text-right font-medium">{{ t('charges.outstanding') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('charges.due') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('charges.status') }}</th>
                            <th v-if="can.generate" scope="col" class="px-3 py-3"><span class="sr-only">{{ t('charges.void') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!charges.data.length"><td :colspan="can.generate ? 8 : 7" class="px-3 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <template v-for="c in charges.data" :key="c.id">
                            <tr class="transition-colors duration-(--dur-micro) hover:bg-paper" :class="{ 'opacity-60': c.status === 'void' }">
                                <td class="figure whitespace-nowrap px-3 py-2.5 text-ink-2">{{ fperiod(c.period) }}</td>
                                <td class="px-3 py-2.5"><Link :href="route('tenant.units.show', { unit: c.unit_id })" class="text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link">{{ c.unit }}</Link></td>
                                <td class="px-3 py-2.5 text-ink">{{ c.description }}</td>
                                <td class="figure whitespace-nowrap px-3 py-2.5 text-right">{{ money(c.amount, currency) }}</td>
                                <td class="figure whitespace-nowrap px-3 py-2.5 text-right font-medium">{{ money(c.outstanding, currency) }}</td>
                                <td class="whitespace-nowrap px-3 py-2.5"><span class="figure" :class="c.overdue ? 'text-error' : 'text-ink-2'">{{ fdate(c.due_date) }}</span><span v-if="c.overdue" :class="[chip, 'ms-2 bg-error-tint text-error']">{{ t('charges.overdue') }}</span></td>
                                <td class="px-3 py-2.5"><span :class="[chip, statusTone[c.status] ?? statusTone.open]">{{ c.status_label }}</span></td>
                                <td v-if="can.generate" class="px-3 py-1 text-right"><button v-if="canVoid(c)" type="button" class="inline-flex min-h-9 items-center rounded-md px-3 text-sm font-medium text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" @click="voiding = c">{{ t('charges.void') }}</button></td>
                            </tr>
                            <tr v-if="voiding?.id === c.id && wide"><td :colspan="can.generate ? 8 : 7" class="p-0"><ReasonForm :summary="`${c.unit}, ${c.description}`" :placeholder="t('charges.void_reason')" :action="t('charges.void')" @confirm="confirmVoid" @cancel="voiding = null" /></td></tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="charges" />

        </div>
    </AuthenticatedLayout>
</template>
