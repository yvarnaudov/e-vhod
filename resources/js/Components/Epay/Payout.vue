<script setup>
import { ask } from '@/confirm';
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { fdate, money } from '@/money';
import { t } from '@/i18n';

// ePay pays the collected sums out in one bank transfer, minus its fee. Here the person says which payments that transfer covers;
// the difference is booked as ePay's fee, and the books agree with the bank again.
const props = defineProps({ payments: Array, transfers: Array, settlements: Array, currency: String, canRecord: Boolean, canVoid: Boolean, errors: Object });

const transferId = ref('');
const picked = ref([]);

const transfer = computed(() => props.transfers.find((x) => x.id === transferId.value));
// What looks like ePay's payout comes first; the rest (owners' own transfers, mostly) stays folded unless asked for.
const fromEpay = computed(() => props.transfers.filter((x) => x.from_epay));
const others = computed(() => props.transfers.filter((x) => !x.from_epay));
const showOthers = ref(false);

// A payout from ePay comes with the payments it most likely covers: choosing it ticks them (the person checks and ties).
// With a single such transfer it is chosen already.
watch(transferId, (id) => {
    const suggested = props.transfers.find((x) => x.id === id)?.suggested;
    if (suggested) picked.value = [...suggested.ids];
});
const suggestion = computed(() => {
    const s = transfer.value?.suggested;
    return s && picked.value.length === s.ids.length && s.ids.every((id) => picked.value.includes(id)) ? s : null;
});
const withSuggestion = fromEpay.value.filter((x) => x.suggested);
if (withSuggestion.length === 1) transferId.value = withSuggestion[0].id;
const gross = computed(() => props.payments.filter((p) => picked.value.includes(p.id)).reduce((sum, p) => sum + p.amount_minor, 0));
const fee = computed(() => (transfer.value ? gross.value - transfer.value.amount_minor : null));
const ready = computed(() => transfer.value && picked.value.length > 0 && fee.value >= 0);
const cents = (minor) => money((minor / 100).toFixed(2), props.currency);

const all = () => (picked.value = picked.value.length === props.payments.length ? [] : props.payments.map((p) => p.id));
const submit = () => router.post(route('tenant.epay.settle'), { bank_transaction_id: transferId.value, payment_ids: picked.value }, {
    preserveScroll: true, onSuccess: () => { transferId.value = ''; picked.value = []; },
});
const undo = (s) => ask(t('epay.undo_confirm'), { danger: true, confirmLabel: t('epay.undo') }).then((ok) => ok && router.post(route('tenant.epay.undo', { epaySettlement: s.id }), {}, { preserveScroll: true }));
</script>

<template>
    <Panel :title="t('epay.payout_title')" class="print:hidden">
        <p class="-mt-1 mb-4 text-sm text-ink-2">{{ t('epay.payout_hint') }}</p>
        <InputError :message="errors.transaction || errors.payments || errors.payment_ids || errors.bank_transaction_id" class="mb-3" />

        <p v-if="!payments.length" class="text-sm text-ink-2">{{ t('epay.nothing_in_transit') }}</p>

        <form v-else class="grid gap-6 lg:grid-cols-2" @submit.prevent="submit">
            <div>
                <h3 class="mb-2 text-sm font-semibold text-ink">{{ t('epay.pick_transfer') }}</h3>
                <p v-if="!transfers.length" class="text-sm text-ink-2">{{ t('epay.no_transfers') }}</p>
                <p v-else-if="!fromEpay.length" class="rounded-md bg-paper-3 p-3 text-sm text-ink-2">{{ t('epay.no_epay_transfer') }}</p>
                <ul v-if="fromEpay.length" class="space-y-2">
                    <li v-for="x in fromEpay" :key="x.id">
                        <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-md bg-paper-3 p-3 text-sm" :class="{ 'ring-2 ring-accent': transferId === x.id }">
                            <input v-model="transferId" type="radio" name="transfer" :value="x.id" class="mt-0.5 size-5" />
                            <span class="min-w-0">
                                <span class="figure block font-semibold text-ink">{{ money(x.amount, currency) }} <span class="font-normal text-ink-2">· {{ fdate(x.booked_on) }}</span></span>
                                <span class="block break-words text-ink-2">{{ x.counterparty }} {{ x.reference }}</span>
                            </span>
                        </label>
                    </li>
                </ul>
                <template v-if="others.length">
                    <button type="button" class="mt-3 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline" :aria-expanded="showOthers" @click="showOthers = !showOthers">
                        {{ showOthers ? t('epay.hide_other_transfers') : t('epay.show_other_transfers', { count: others.length }) }}
                    </button>
                    <template v-if="showOthers">
                        <p class="mb-2 text-[0.8125rem] text-ink-2">{{ t('epay.other_transfers_hint') }}</p>
                        <ul class="space-y-2">
                            <li v-for="x in others" :key="x.id">
                                <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-md bg-paper-3 p-3 text-sm" :class="{ 'ring-2 ring-accent': transferId === x.id }">
                                    <input v-model="transferId" type="radio" name="transfer" :value="x.id" class="mt-0.5 size-5" />
                                    <span class="min-w-0">
                                        <span class="figure block font-semibold text-ink">{{ money(x.amount, currency) }} <span class="font-normal text-ink-2">· {{ fdate(x.booked_on) }}</span></span>
                                        <span class="block break-words text-ink-2">{{ x.counterparty }} {{ x.reference }}</span>
                                    </span>
                                </label>
                            </li>
                        </ul>
                    </template>
                </template>
            </div>

            <div>
                <div class="mb-2 flex items-center justify-between gap-3">
                    <h3 class="text-sm font-semibold text-ink">{{ t('epay.pick_payments') }}</h3>
                    <RowAction @click="all">{{ picked.length === payments.length ? t('epay.pick_none') : t('epay.pick_all') }}</RowAction>
                </div>
                <ul class="max-h-96 space-y-1 overflow-y-auto">
                    <li v-for="p in payments" :key="p.id">
                        <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 text-sm hover:bg-paper-3">
                            <input v-model="picked" type="checkbox" :value="p.id" class="size-5 rounded" />
                            <span class="min-w-0 flex-1 break-words text-ink">{{ p.unit }} <span class="figure text-ink-2">· {{ fdate(p.received_on) }}</span></span>
                            <span class="figure font-medium text-ink">{{ money(p.amount, currency) }}</span>
                        </label>
                    </li>
                </ul>

                <dl class="mt-4 space-y-1 border-t border-rule pt-3 text-sm">
                    <div class="flex justify-between gap-3"><dt class="text-ink-2">{{ t('epay.sum_payments') }}</dt><dd class="figure font-medium text-ink">{{ cents(gross) }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="text-ink-2">{{ t('epay.sum_received') }}</dt><dd class="figure font-medium text-ink">{{ transfer ? money(transfer.amount, currency) : '—' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt class="font-medium text-ink">{{ t('epay.fee') }}</dt><dd class="figure font-semibold" :class="fee !== null && fee < 0 ? 'text-error' : 'text-ink'">{{ fee === null ? '—' : cents(fee) }}</dd></div>
                </dl>
                <p v-if="suggestion" class="mt-2 rounded-md bg-accent-tint px-3 py-2 text-[0.8125rem] text-ink">{{ t('epay.suggested', { count: suggestion.ids.length, fee: cents(suggestion.fee_minor) }) }}</p>
                <p v-if="fee !== null && fee < 0" class="mt-2 text-sm text-error">{{ t('epay.fee_negative') }}</p>
                <p v-else-if="fee > 0" class="mt-2 text-[0.8125rem] text-ink-2">{{ t('epay.fee_booked') }}</p>

                <div v-if="canRecord" class="mt-4"><PrimaryButton :disabled="!ready" class="w-full sm:w-auto">{{ t('epay.settle') }}</PrimaryButton></div>
            </div>
        </form>

        <div v-if="settlements.length" class="mt-6 border-t border-rule pt-4">
            <h3 class="mb-2 text-sm font-semibold text-ink">{{ t('epay.settled_title') }}</h3>
            <ul class="divide-y divide-rule">
                <li v-for="s in settlements" :key="s.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2 text-sm">
                    <span class="figure text-ink-2">{{ fdate(s.booked_on) }}</span>
                    <span class="text-ink">{{ t('epay.settled_line', { count: s.payments, gross: money(s.gross, currency), fee: money(s.fee, currency) }) }}</span>
                    <RowAction v-if="canVoid" tone="error" @click="undo(s)">{{ t('epay.undo') }}</RowAction>
                </li>
            </ul>
        </div>
    </Panel>
</template>
