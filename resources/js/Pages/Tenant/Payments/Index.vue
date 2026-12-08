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

const props = defineProps({ payments: Object, filters: Object, methods: Array, total: String, can: Object });

const currency = usePage().props.auth.tenant.currency;
const f = reactive({ method: '', status: '', from: '', to: '', q: '', ...props.filters });

const apply = () => router.get(route('tenant.payments.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });

// Mobile first: the base styles are the phone layout, `sm:` and `lg:` widen it.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const chip = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium';
</script>

<template>
    <Head :title="t('payments.title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1>{{ t('payments.title') }}</h1>
                <PrimaryLink v-if="can.record" :href="route('tenant.payments.create')">{{ t('payments.add') }}</PrimaryLink>
            </div>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <FilterPanel :active="[f.method, f.status, f.from, f.to].filter(Boolean).length" class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <template #search><input v-model="f.q" type="search" :placeholder="t('payments.search')" :aria-label="t('payments.search')" :class="[field, 'min-w-0 flex-1 sm:col-span-3 lg:w-56 lg:flex-none']" /></template>
                <select v-model="f.method" :aria-label="t('payments.all_methods')" :class="[field, 'lg:w-auto']" @change="apply"><option value="">{{ t('payments.all_methods') }}</option><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></select>
                <select v-model="f.status" :aria-label="t('payments.any_status')" :class="[field, 'lg:w-auto']" @change="apply">
                    <option value="">{{ t('payments.any_status') }}</option><option value="active">{{ t('payments.active_only') }}</option><option value="void">{{ t('payments.void_only') }}</option>
                </select>
                <div><label for="pay-from" class="mb-1 block text-sm text-ink-2">{{ t('payments.from') }}</label><DateInput id="pay-from" v-model="f.from" :class="[field, 'lg:w-auto']" @change="apply" /></div>
                <div><label for="pay-to" class="mb-1 block text-sm text-ink-2">{{ t('payments.to') }}</label><DateInput id="pay-to" v-model="f.to" :class="[field, 'lg:w-auto']" @change="apply" /></div>
            </FilterPanel>

            <dl class="rounded-lg bg-paper-2 px-4 py-3 shadow-panel sm:px-5 sm:py-4">
                <dt class="text-sm text-ink-2">{{ t('payments.total_label') }}</dt>
                <dd class="figure mt-1 text-2xl font-semibold text-success-ink">{{ money(total, currency) }}</dd>
            </dl>

            <!-- Phone: one card per payment. -->
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel md:hidden">
                <li v-if="!payments.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="p in payments.data" :key="p.id" class="px-4 py-3" :class="{ 'opacity-60': p.void }">
                    <div class="flex items-start justify-between gap-3">
                        <Link :href="route('tenant.payments.show', { payment: p.id })" class="figure min-h-6 font-medium text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link" :class="{ 'line-through': p.void }">{{ p.receipt_number }}</Link>
                        <span class="figure shrink-0 text-lg font-semibold" :class="{ 'line-through': p.void }">{{ money(p.amount, p.currency) }}</span>
                    </div>
                    <Link :href="route('tenant.units.show', { unit: p.unit_id })" class="mt-0.5 block text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link">{{ p.unit }}</Link>
                    <p v-if="p.reference" class="mt-1 text-sm text-ink-2">{{ p.reference }}</p>
                    <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-ink-2">
                        <span class="figure">{{ fdate(p.received_on) }}</span>
                        <span :class="[chip, 'bg-paper-3 text-ink']">{{ p.method_label }}</span>
                        <span v-if="p.void" :class="[chip, 'bg-error-tint text-error']">{{ t('payments.void') }}</span>
                    </div>
                </li>
            </ul>

            <!-- From md: the table. -->
            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel md:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('payments.number') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('payments.date') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('payments.unit') }}</th>
                            <th scope="col" class="px-3 py-3 text-right font-medium">{{ t('payments.amount') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('payments.method') }}</th>
                            <th scope="col" class="px-3 py-3 font-medium">{{ t('payments.reference') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!payments.data.length"><td colspan="6" class="px-3 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="p in payments.data" :key="p.id" class="transition-colors duration-(--dur-micro) hover:bg-paper" :class="{ 'opacity-60': p.void }">
                            <td class="figure whitespace-nowrap px-3 py-2.5 font-medium"><Link :href="route('tenant.payments.show', { payment: p.id })" class="text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link" :class="{ 'line-through': p.void }">{{ p.receipt_number }}</Link></td>
                            <td class="figure whitespace-nowrap px-3 py-2.5 text-ink-2">{{ fdate(p.received_on) }}</td>
                            <td class="px-3 py-2.5"><Link :href="route('tenant.units.show', { unit: p.unit_id })" class="text-ink underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link">{{ p.unit }}</Link></td>
                            <td class="figure whitespace-nowrap px-3 py-2.5 text-right font-medium" :class="{ 'line-through': p.void }">{{ money(p.amount, p.currency) }}</td>
                            <td class="px-3 py-2.5"><span :class="[chip, 'bg-paper-3 text-ink']">{{ p.method_label }}</span><span v-if="p.void" :class="[chip, 'ms-2 bg-error-tint text-error']">{{ t('payments.void') }}</span></td>
                            <td class="px-3 py-2.5 text-ink-2">{{ p.reference }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="payments" />
        </div>
    </AuthenticatedLayout>
</template>
