<script setup>
import DateInput from '@/Components/DateInput.vue';
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import { fperiod, money } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ schedule: Object, below_minimum: { type: Object, default: null }, period: String, is_due: Boolean, due_date: String, rows: Array, total: String, existing: Number, can: Object });

const currency = usePage().props.auth.tenant.currency;
const month = ref(props.period);

const go = () => router.get(route('tenant.fee-schedules.show', { fee_schedule: props.schedule.id }), { period: month.value }, { preserveState: true });
const generate = () => router.post(route('tenant.fee-schedules.generate', { fee_schedule: props.schedule.id }), { period: props.period }, { preserveScroll: true });
const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.fee-schedules.destroy', { fee_schedule: props.schedule.id })));
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="schedule.name" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.fee-schedules.index')" :back-label="t('fees.title')">
                {{ schedule.name }}
                <StatusChip v-if="!schedule.active" tone="muted">{{ t('fees.inactive') }}</StatusChip>
                <template #meta><span>{{ schedule.building?.name }}</span><span>{{ schedule.calc_method_label }}</span><span class="figure">{{ money(schedule.amount, currency) }}</span><span>{{ schedule.frequency_label }}</span></template>
                <template v-if="can.manage" #actions>
                    <SecondaryLink :href="route('tenant.fee-schedules.edit', { fee_schedule: schedule.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel>
                <form class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end" @submit.prevent="go">
                    <div>
                        <label for="fee-period" class="mb-1 block text-sm text-ink-2">{{ t('fees.period') }}</label>
                        <DateInput id="fee-period" v-model="month" type="month" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10 sm:w-auto" @change="go" />
                    </div>
                    <PrimaryButton v-if="can.generate && is_due" type="button" @click="generate">{{ t('fees.generate') }}</PrimaryButton>
                    <Link :href="route('tenant.charges.index', { period })" class="inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-10">{{ t('fees.show_charges') }}</Link>
                </form>
                <p v-if="is_due" class="mt-3 flex flex-wrap gap-x-4 text-sm text-ink-2"><span>{{ t('fees.existing', { count: existing }) }}</span><span>{{ t('charges.due') }}: <span class="figure">{{ due_date }}</span></span></p>
                <p v-else class="mt-3 text-sm text-warn-ink">{{ t('fees.not_due') }}</p>
            </Panel>

            <p v-if="below_minimum" class="rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">{{ t('fees.below_minimum_note', { count: below_minimum.count, minimum: below_minimum.minimum, units: below_minimum.units.join(', ') }) }}</p>

            <Panel v-if="is_due" :title="t('fees.preview_for', { period: fperiod(period) })" flush>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="r in rows" :key="r.unit_id" class="flex items-center gap-3 px-4 py-2 sm:px-6">
                        <Link :href="route('tenant.units.show', { unit: r.unit_id })" :class="['min-w-0 flex-1 py-1 text-sm text-ink', link]">{{ r.label }}</Link>
                        <span class="text-[0.8125rem] text-muted">{{ r.heads !== null ? t('fees.heads') : t('fees.residents') }} <span class="figure text-ink-2">{{ r.heads ?? r.residents }}</span></span>
                        <span class="figure w-24 text-end text-sm font-medium">{{ money(r.amount, currency) }}</span>
                    </li>
                    <li class="flex items-center justify-between gap-3 bg-paper-3 px-4 py-3 font-semibold sm:px-6"><span>{{ t('fees.total') }}</span><span class="figure">{{ money(total, currency) }}</span></li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
