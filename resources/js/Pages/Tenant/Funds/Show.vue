<script setup>
import DateInput from '@/Components/DateInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { money, fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ fund: Object, rows: Array, pagination: Object, others: Array, can: Object, today: String });

// The two staff actions open in a window over the ledger instead of sitting under it.
const modal = ref(null); // 'opening' | 'transfer' | null

const opening = useForm({ opening: props.fund.opening });
const openOpening = () => { opening.reset(); opening.clearErrors(); modal.value = 'opening'; };
const saveOpening = () => opening.put(route('tenant.funds.opening', { fund: props.fund.id }), { preserveScroll: true, onSuccess: () => (modal.value = null) });

const transfer = useForm({ to_fund_id: props.others[0]?.id ?? '', amount: '', occurred_on: props.today, reason: '' });
const openTransfer = () => { transfer.clearErrors(); modal.value = 'transfer'; };
const doTransfer = () => transfer.post(route('tenant.funds.transfer', { fund: props.fund.id }), { preserveScroll: true, onSuccess: () => { transfer.reset('amount', 'reason'); modal.value = null; } });

// Mobile first: cards on a phone, a table from `md:`.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
</script>

<template>
    <Head :title="fund.name" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.dashboard')" :back-label="t('dashboard.title')">
                {{ fund.name }}
                <span class="figure text-base font-normal text-ink-2">{{ money(fund.balance, fund.currency) }}</span>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel :title="t('ledger.title')" flush>
                <template v-if="can.manage" #actions>
                    <SecondaryButton type="button" @click="openOpening">{{ t('ledger.opening') }}</SecondaryButton>
                    <SecondaryButton v-if="others.length" type="button" @click="openTransfer">{{ t('ledger.transfer') }}</SecondaryButton>
                </template>
                <p v-if="!rows.length" class="border-t border-rule px-4 py-8 text-center text-sm text-ink-2">{{ t('common.empty') }}</p>
                <template v-else>
                    <ul class="divide-y divide-rule border-t border-rule md:hidden">
                        <li v-for="r in rows" :key="r.id" class="px-4 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <span class="text-sm text-ink">{{ r.description }}</span>
                                <span class="figure shrink-0 font-semibold" :class="r.in ? 'text-success-ink' : 'text-error'">{{ r.in ? money(r.in, fund.currency) : '−' + money(r.out, fund.currency) }}</span>
                            </div>
                            <p class="mt-1 flex flex-wrap items-center justify-between gap-x-3 text-sm text-ink-2">
                                <span class="flex gap-x-3"><span class="figure">{{ fdate(r.date) }}</span><span>{{ r.type_label }}</span></span>
                                <span>{{ t('ledger.balance') }} <span class="figure font-medium text-ink">{{ money(r.balance, fund.currency) }}</span></span>
                            </p>
                        </li>
                    </ul>
                    <div class="hidden overflow-x-auto border-t border-rule md:block">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <thead class="bg-paper-3 text-left text-ink-2"><tr>
                                <th scope="col" class="px-6 py-2.5 font-medium">{{ t('ledger.date') }}</th><th scope="col" class="px-3 py-2.5 font-medium">{{ t('ledger.type') }}</th><th scope="col" class="px-3 py-2.5 font-medium">{{ t('ledger.description') }}</th>
                                <th scope="col" class="px-3 py-2.5 text-right font-medium">{{ t('ledger.in') }}</th><th scope="col" class="px-3 py-2.5 text-right font-medium">{{ t('ledger.out') }}</th><th scope="col" class="px-6 py-2.5 text-right font-medium">{{ t('ledger.balance') }}</th>
                            </tr></thead>
                            <tbody class="divide-y divide-rule">
                                <tr v-for="r in rows" :key="r.id">
                                    <td class="figure whitespace-nowrap px-6 py-2 text-ink-2">{{ fdate(r.date) }}</td><td class="px-3 py-2 text-ink-2">{{ r.type_label }}</td><td class="px-3 py-2 text-ink">{{ r.description }}</td>
                                    <td class="figure whitespace-nowrap px-3 py-2 text-right text-success-ink">{{ r.in ? money(r.in, fund.currency) : '' }}</td>
                                    <td class="figure whitespace-nowrap px-3 py-2 text-right text-error">{{ r.out ? money(r.out, fund.currency) : '' }}</td>
                                    <td class="figure whitespace-nowrap px-6 py-2 text-right font-medium">{{ money(r.balance, fund.currency) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
                <nav v-if="pagination.last_page > 1" class="flex items-center justify-between gap-3 border-t border-rule px-4 py-3 sm:px-6">
                    <SecondaryLink v-if="pagination.page > 1" :href="route('tenant.funds.show', { fund: fund.id, page: pagination.page - 1 })">{{ t('common.previous') }}</SecondaryLink><span v-else />
                    <span class="figure text-sm text-ink-2">{{ t('ledger.page', { page: pagination.page, last: pagination.last_page }) }}</span>
                    <SecondaryLink v-if="pagination.page < pagination.last_page" :href="route('tenant.funds.show', { fund: fund.id, page: pagination.page + 1 })">{{ t('common.next') }}</SecondaryLink><span v-else />
                </nav>
            </Panel>
        </div>

        <Modal v-if="can.manage" :show="modal === 'opening'" max-width="md" :label="t('ledger.opening')" @close="modal = null">
            <form @submit.prevent="saveOpening">
                <div class="flex items-center justify-between gap-3 border-b border-rule px-4 py-1 pt-3 sm:px-6">
                    <h2 class="text-lg font-semibold text-ink">{{ t('ledger.opening') }}</h2>
                    <button type="button" class="-me-2 inline-flex size-11 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" :aria-label="t('common.close')" @click="modal = null">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                </div>
                <div class="px-4 py-4 sm:px-6 sm:py-5">
                    <input v-model="opening.opening" inputmode="decimal" :aria-label="t('ledger.opening')" :class="field" />
                    <InputError class="mt-2" :message="opening.errors.opening" />
                </div>
                <div class="flex justify-end gap-3 border-t border-rule bg-paper-2 px-4 py-3 sm:px-6">
                    <SecondaryButton type="button" @click="modal = null">{{ t('common.cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="opening.processing">{{ t('ledger.set_opening') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <Modal v-if="can.manage && others.length" :show="modal === 'transfer'" max-width="lg" :label="t('ledger.transfer')" @close="modal = null">
            <form @submit.prevent="doTransfer">
                <div class="flex items-center justify-between gap-3 border-b border-rule px-4 py-1 pt-3 sm:px-6">
                    <h2 class="text-lg font-semibold text-ink">{{ t('ledger.transfer') }}</h2>
                    <button type="button" class="-me-2 inline-flex size-11 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" :aria-label="t('common.close')" @click="modal = null">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                </div>
                <div class="grid gap-3 px-4 py-4 sm:grid-cols-2 sm:px-6 sm:py-5">
                    <SelectInput v-model="transfer.to_fund_id" :aria-label="t('ledger.to_fund')" class="sm:col-span-2"><option v-for="o in others" :key="o.id" :value="o.id">{{ t('ledger.to_fund') }}: {{ o.name }}</option></SelectInput>
                    <input v-model="transfer.amount" inputmode="decimal" :placeholder="t('expenses.amount')" :aria-label="t('expenses.amount')" required :class="field" />
                    <DateInput v-model="transfer.occurred_on" :max="today" :aria-label="t('payments.date')" required :class="field" />
                    <input v-model="transfer.reason" required :placeholder="t('ledger.reason')" :aria-label="t('ledger.reason')" :class="[field, 'sm:col-span-2']" />
                    <InputError class="sm:col-span-2" :message="transfer.errors.to_fund_id || transfer.errors.amount || transfer.errors.reason || transfer.errors.occurred_on" />
                </div>
                <div class="flex justify-end gap-3 border-t border-rule bg-paper-2 px-4 py-3 sm:px-6">
                    <SecondaryButton type="button" @click="modal = null">{{ t('common.cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="transfer.processing">{{ t('ledger.do_transfer') }}</PrimaryButton>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
