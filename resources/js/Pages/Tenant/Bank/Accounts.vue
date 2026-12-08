<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { money } from '@/money';
import { t } from '@/i18n';

defineProps({ accounts: Array, reconciliation: Array, can: Object });

const currency = usePage().props.auth.tenant.currency;
</script>

<template>
    <Head :title="t('bank.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('bank.title') }}
                <template #actions>
                    <SecondaryLink v-if="can.import" :href="route('tenant.bank.import')">{{ t('bank.import') }}</SecondaryLink>
                    <PrimaryLink v-if="can.manage" :href="route('tenant.bank-accounts.create')">{{ t('bank.add') }}</PrimaryLink>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!accounts.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('common.empty') }}</p>

            <ul v-else class="space-y-3 sm:space-y-4">
                <li v-for="a in accounts" :key="a.id" class="rounded-lg bg-paper-2 p-4 shadow-panel sm:p-5">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div class="min-w-0">
                            <p class="flex flex-wrap items-center gap-x-2 gap-y-1"><span class="item-title font-semibold text-ink">{{ a.bank_name }}</span><StatusChip v-if="a.is_default" tone="accent">{{ t('bank.is_default') }}</StatusChip></p>
                            <p class="text-sm text-ink-2">{{ a.building }}</p>
                            <p class="figure mt-2 break-words text-sm font-medium text-ink">{{ a.iban }}</p>
                            <p class="text-sm text-ink-2">{{ a.account_holder }}</p>
                            <p v-if="!a.holder_ok" class="mt-1 text-sm text-warn-ink">{{ t('bank.holder_warning') }}</p>
                            <p v-if="a.shares_building" class="mt-1 text-sm text-ink-2">{{ t('bank.shared_account_note') }}</p>
                        </div>
                        <div class="sm:text-end">
                            <p class="text-sm text-ink-2">{{ t('bank.balance') }}</p>
                            <p class="figure text-2xl font-semibold text-ink">{{ money(a.balance, a.currency) }}</p>
                        </div>
                    </div>
                    <div class="-mx-3 mt-3 flex flex-wrap items-center border-t border-rule pt-2">
                        <Link :href="route('tenant.bank-transactions.index', { bankAccount: a.id })" class="inline-flex min-h-11 items-center gap-2 rounded-md px-3 text-sm font-medium text-link hover:bg-paper-3 sm:min-h-9">
                            {{ t('bank.open') }}<StatusChip v-if="a.unmatched" tone="warn">{{ a.unmatched }} {{ t('bank.unmatched') }}</StatusChip>
                        </Link>
                        <template v-if="can.manage">
                            <Link :href="route('tenant.bank-accounts.edit', { bankAccount: a.id })" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-ink hover:bg-paper-3 sm:min-h-9">{{ t('common.edit') }}</Link>
                        </template>
                    </div>
                </li>
            </ul>

            <Panel v-for="r in reconciliation" :key="r.building" :title="t('bank.reconciliation')">
                <p class="-mt-1 mb-3 text-sm text-ink-2">{{ r.building }}</p>
                <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                    <div class="flex items-baseline justify-between gap-3"><dt class="text-ink-2">{{ t('bank.bank_balance') }}</dt><dd class="figure font-medium">{{ money(r.bank, currency) }}</dd></div>
                    <div class="flex items-baseline justify-between gap-3"><dt class="text-ink-2">{{ t('bank.funds_balance') }}</dt><dd class="figure font-medium">{{ money(r.funds, currency) }}</dd></div>
                    <div class="flex items-baseline justify-between gap-3"><dt class="text-ink-2">{{ t('bank.advances') }}</dt><dd class="figure font-medium">{{ money(r.advances, currency) }}</dd></div>
                    <div class="flex items-baseline justify-between gap-3"><dt class="text-ink-2">{{ t('bank.unmatched_in') }}</dt><dd class="figure font-medium">{{ money(r.unmatched_in, currency) }}</dd></div>
                    <div class="flex items-baseline justify-between gap-3"><dt class="text-ink-2">{{ t('bank.unmatched_out') }}</dt><dd class="figure font-medium">{{ money(r.unmatched_out, currency) }}</dd></div>
                    <div v-if="r.epay_in_transit" class="flex items-baseline justify-between gap-3"><dt class="text-ink-2">{{ t('bank.epay_in_transit') }}</dt><dd class="figure font-medium">{{ money(r.epay_in_transit, currency) }}</dd></div>
                    <div class="flex items-baseline justify-between gap-3 border-t border-rule pt-2 sm:col-span-2"><dt class="font-medium text-ink">{{ t('bank.difference') }}</dt><dd class="figure text-base font-semibold" :class="r.balanced ? 'text-success-ink' : 'text-error'">{{ money(r.difference, currency) }}</dd></div>
                </dl>
                <p class="mt-2 text-sm" :class="r.balanced ? 'text-success-ink' : 'text-warn-ink'">{{ r.balanced ? t('bank.balanced') : t('bank.not_balanced') }}</p>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.item-title { min-width: 0; overflow-wrap: break-word; }
</style>
