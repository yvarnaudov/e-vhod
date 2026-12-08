<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Pager from '@/Components/Pager.vue';
import FilterPanel from '@/Components/FilterPanel.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ expenses: Object, filters: Object, categories: Array, suppliers: Array, statuses: Array, total: String, pending: Number, can: Object });

const currency = usePage().props.auth.tenant.currency;
const f = reactive({ category: '', supplier: '', status: '', from: '', to: '', ...props.filters });
const apply = () => router.get(route('tenant.expenses.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });

// Mobile first: the base styles are the phone layout, `sm:` and `lg:` widen it.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
const chip = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium';
const tone = { draft: 'bg-warn-tint text-warn-ink', approved: 'bg-paper-3 text-ink', paid: 'bg-success-tint text-success-ink', void: 'bg-paper-3 text-muted' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('expenses.title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1>{{ t('expenses.title') }}</h1>
                <PrimaryLink v-if="can.manage" :href="route('tenant.expenses.create')">{{ t('expenses.add') }}</PrimaryLink>
            </div>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <FilterPanel :active="[f.category, f.supplier, f.status, f.from, f.to].filter(Boolean).length" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <select v-model="f.category" :aria-label="t('expenses.category')" :class="[field, 'col-span-2 sm:col-span-1 lg:w-auto']" @change="apply"><option value="">{{ t('expenses.category') }}: {{ t('expenses.all') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                <select v-model="f.supplier" :aria-label="t('expenses.supplier')" :class="[field, 'col-span-2 sm:col-span-1 lg:w-auto']" @change="apply"><option value="">{{ t('expenses.supplier') }}: {{ t('expenses.all') }}</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                <select v-model="f.status" :aria-label="t('expenses.status')" :class="[field, 'col-span-2 sm:col-span-1 lg:w-auto']" @change="apply"><option value="">{{ t('expenses.status') }}: {{ t('expenses.all') }}</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option></select>
                <div><label for="exp-from" class="mb-1 block text-sm text-ink-2">{{ t('expenses.from') }}</label><DateInput id="exp-from" v-model="f.from" :class="[field, 'lg:w-auto']" @change="apply" /></div>
                <div><label for="exp-to" class="mb-1 block text-sm text-ink-2">{{ t('expenses.to') }}</label><DateInput id="exp-to" v-model="f.to" :class="[field, 'lg:w-auto']" @change="apply" /></div>
            </FilterPanel>

            <dl class="flex flex-wrap items-end justify-between gap-x-6 gap-y-2 rounded-lg bg-paper-2 px-4 py-3 shadow-panel sm:px-5 sm:py-4">
                <div>
                    <dt class="text-sm text-ink-2">{{ t('expenses.total_label') }}</dt>
                    <dd class="figure mt-1 text-2xl font-semibold">{{ money(total, currency) }}</dd>
                </div>
                <dd v-if="pending" :class="[chip, 'bg-warn-tint text-warn-ink']">{{ t('expenses.pending', { count: pending }) }}</dd>
            </dl>

            <!-- Phone: one card per expense. -->
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!expenses.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="e in expenses.data" :key="e.id" class="px-4 py-3" :class="{ 'opacity-60': e.status === 'void' }">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.expenses.show', { expense: e.id })" :class="['min-h-6 font-medium text-ink', link]">{{ e.category }}</Link>
                        <span class="figure shrink-0 text-lg font-semibold">{{ money(e.amount, e.currency) }}</span>
                    </div>
                    <p v-if="e.supplier" class="mt-0.5 text-sm text-ink">{{ e.supplier }}</p>
                    <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-ink-2">
                        <span class="figure">{{ fdate(e.incurred_on) }}</span>
                        <span :class="[chip, tone[e.status] ?? tone.approved]">{{ e.status_label }}</span>
                        <span v-if="e.missing_decision" class="text-warn-ink">{{ t('expenses.no_decision') }}</span>
                    </div>
                </li>
            </ul>

            <!-- From md: the table. -->
            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('expenses.incurred_on') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('expenses.category') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('expenses.supplier') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('expenses.amount') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('expenses.status') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!expenses.data.length"><td colspan="5" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="e in expenses.data" :key="e.id" class="transition-colors duration-(--dur-micro) hover:bg-paper" :class="{ 'opacity-60': e.status === 'void' }">
                            <td class="figure whitespace-nowrap px-4 py-2.5"><Link :href="route('tenant.expenses.show', { expense: e.id })" :class="['text-ink', link]">{{ fdate(e.incurred_on) }}</Link></td>
                            <td class="px-4 py-2.5 text-ink">{{ e.category }}</td>
                            <td class="px-4 py-2.5 text-ink-2">{{ e.supplier }}</td>
                            <td class="figure whitespace-nowrap px-4 py-2.5 text-right font-medium">{{ money(e.amount, e.currency) }}</td>
                            <td class="px-4 py-2.5"><span :class="[chip, tone[e.status] ?? tone.approved]">{{ e.status_label }}</span><span v-if="e.missing_decision" class="ms-2 text-[0.8125rem] text-warn-ink">{{ t('expenses.no_decision') }}</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="expenses" />
        </div>
    </AuthenticatedLayout>
</template>
