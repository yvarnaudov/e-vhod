<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TransactionActions from '@/Components/Bank/TransactionActions.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { useMinWidth } from '@/media';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ account: Object, transactions: Object, filters: Object, units: Array, funds: Array, categories: Array, suppliers: Array, statuses: Array, can: Object });

const errors = () => usePage().props.errors;
const f = reactive({ status: 'unmatched', from: '', to: '', q: '', ...props.filters });
const apply = () => router.get(route('tenant.bank-transactions.index', { bankAccount: props.account.id }), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true });

// One layout at a time (cards on a phone, a table from md), so every movement and every button exists once on the page.
const wide = useMinWidth(48);
const statusTone = { unmatched: 'warn', matched: 'success', ignored: 'muted' };
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const link = 'text-[0.8125rem] font-medium text-link hover:underline';
</script>

<template>
    <Head :title="`${account.bank_name}, ${t('bank.open')}`" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.bank-accounts.index')" :back-label="t('bank.title')">
                {{ account.bank_name }}
                <span class="figure text-base font-normal text-ink-2">{{ money(account.balance, account.currency) }}</span>
                <template #meta><span>{{ account.building }}</span><span class="figure">{{ account.iban }}</span></template>
                <template v-if="can.match" #actions><SecondaryLink :href="route('tenant.bank.import', { account: account.id })">{{ t('bank.import') }}</SecondaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:flex lg:flex-wrap lg:items-end" @submit.prevent="apply">
                <input v-model="f.q" type="search" :placeholder="t('bank.search')" :aria-label="t('bank.search')" :class="[field, 'col-span-2 sm:col-span-4 lg:w-56']" />
                <SelectInput v-model="f.status" :aria-label="t('bank.status')" class="col-span-2 sm:col-span-2 lg:!w-auto" @change="apply">
                    <option value="all">{{ t('bank.status') }}: {{ t('bank.all') }}</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
                </SelectInput>
                <DateInput v-model="f.from" :aria-label="t('units.valid_from')" :class="[field, 'lg:w-auto']" @change="apply" />
                <DateInput v-model="f.to" :aria-label="t('units.valid_to')" :class="[field, 'lg:w-auto']" @change="apply" />
            </form>

            <InputError :message="errors().transaction || errors().unit_id || errors().expense_id" />

            <!-- Phone: one card per movement. -->
            <ul v-if="!wide" class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <li v-if="!transactions.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="tx in transactions.data" :key="tx.id" class="px-4 py-3" :class="{ 'opacity-70': tx.status !== 'unmatched' }">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-medium text-ink">{{ tx.counterparty }}</p>
                            <p class="break-words text-sm text-ink-2">{{ tx.reference }}</p>
                        </div>
                        <span class="figure shrink-0 text-base font-semibold" :class="tx.incoming ? 'text-success-ink' : 'text-error'">{{ money(tx.amount, account.currency) }}</span>
                    </div>
                    <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-2">
                        <span class="figure">{{ fdate(tx.booked_on) }}</span>
                        <StatusChip :tone="statusTone[tx.status] ?? 'neutral'">{{ tx.status_label }}</StatusChip>
                        <Link v-if="tx.matched_payment_id" :href="route('tenant.payments.show', { payment: tx.matched_payment_id })" :class="link">{{ t('bank.view_payment') }}</Link>
                        <Link v-if="tx.matched_expense_id" :href="route('tenant.expenses.show', { expense: tx.matched_expense_id })" :class="link">{{ t('bank.view_expense') }}</Link>
                    </p>
                    <p v-if="tx.iban" class="figure mt-0.5 break-all text-[0.8125rem] text-muted">{{ tx.iban }}</p>
                    <TransactionActions class="mt-2" :tx="tx" :units="units" :funds="funds" :categories="categories" :suppliers="suppliers" :can="can" />
                </li>
            </ul>

            <!-- From md: the table. -->
            <div v-else class="overflow-x-auto rounded-lg bg-paper-2 shadow-panel">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('bank.date') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('bank.amount') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('bank.counterparty') }}, {{ t('bank.reference') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('bank.status') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('bank.suggestion') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!transactions.data.length"><td colspan="5" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="tx in transactions.data" :key="tx.id" class="align-top" :class="{ 'opacity-70': tx.status !== 'unmatched' }">
                            <td class="figure whitespace-nowrap px-4 py-3 text-ink-2">{{ fdate(tx.booked_on) }}</td>
                            <td class="figure whitespace-nowrap px-4 py-3 text-right font-medium" :class="tx.incoming ? 'text-success-ink' : 'text-error'">{{ money(tx.amount, account.currency) }}</td>
                            <td class="px-4 py-3"><p class="font-medium text-ink">{{ tx.counterparty }}</p><p class="text-ink-2">{{ tx.reference }}</p><p v-if="tx.iban" class="figure text-[0.8125rem] text-muted">{{ tx.iban }}</p></td>
                            <td class="px-4 py-3">
                                <StatusChip :tone="statusTone[tx.status] ?? 'neutral'">{{ tx.status_label }}</StatusChip>
                                <Link v-if="tx.matched_payment_id" :href="route('tenant.payments.show', { payment: tx.matched_payment_id })" :class="['mt-1 block', link]">{{ t('bank.view_payment') }}</Link>
                                <Link v-if="tx.matched_expense_id" :href="route('tenant.expenses.show', { expense: tx.matched_expense_id })" :class="['mt-1 block', link]">{{ t('bank.view_expense') }}</Link>
                            </td>
                            <td class="min-w-72 px-4 py-3"><TransactionActions :tx="tx" :units="units" :funds="funds" :categories="categories" :suppliers="suppliers" :can="can" /></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="transactions" />
        </div>
    </AuthenticatedLayout>
</template>
