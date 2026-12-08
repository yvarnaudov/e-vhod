<script setup>
import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import UnitPicker from '@/Components/UnitPicker.vue';
import { fdate, money } from '@/money';
import { t } from '@/i18n';

// Money ePay took for a number that belongs to nobody (typed wrong, or a unit that was deleted): it is real, so a person says whose it is.
defineProps({ notifications: Array, units: Array, currency: String, canRecord: Boolean, errors: Object });

const choice = reactive({});
const assign = (n) => choice[n.id] && router.post(route('tenant.epay.assign', { epayNotification: n.id }), { unit_id: choice[n.id] }, { preserveScroll: true });
</script>

<template>
    <Panel :title="t('epay.unmatched_title')" class="print:hidden">
        <p class="-mt-1 mb-3 text-sm text-ink-2">{{ t('epay.unmatched_hint') }}</p>
        <InputError :message="errors.notification || errors.unit_id" class="mb-2" />
        <ul class="divide-y divide-rule">
            <li v-for="n in notifications" :key="n.id" class="flex flex-col gap-3 py-3 lg:flex-row lg:items-center lg:justify-between">
                <div class="min-w-0">
                    <p class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                        <span class="figure text-base font-semibold text-ink">{{ money(n.amount, currency) }}</span>
                        <span class="figure text-sm text-ink-2">{{ fdate(n.paid_on) }}</span>
                    </p>
                    <p class="text-sm text-ink-2">{{ t('epay.number_typed') }}: <span class="figure font-medium text-ink">{{ n.idn }}</span></p>
                    <p class="figure break-all text-[0.8125rem] text-muted">{{ n.tid }}</p>
                </div>
                <form v-if="canRecord" class="flex flex-col gap-2 sm:flex-row sm:items-center lg:w-[28rem]" @submit.prevent="assign(n)">
                    <UnitPicker v-model="choice[n.id]" :units="units" required class="min-w-0 flex-1" />
                    <PrimaryButton :disabled="!choice[n.id]">{{ t('epay.assign') }}</PrimaryButton>
                </form>
            </li>
        </ul>
    </Panel>
</template>
