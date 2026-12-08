<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money, fdate } from '@/money';
import { live } from '@/live';
import { t } from '@/i18n';

const props = defineProps({ campaign: Object, progress: Object, rows: Array, can: Object });

const currency = usePage().props.auth.tenant.currency;
const c = live(props, 'campaign');
const post = (name, body = {}) => router.post(route(name, { campaign: c.id }), body, { preserveScroll: true });
const launch = () => ask(t('campaigns.launch_confirm'), { confirmLabel: t('campaigns.launch') }).then((ok) => ok && post('tenant.campaigns.launch'));
const close = () => ask(t('campaigns.close_confirm'), { confirmLabel: t('campaigns.close') }).then((ok) => ok && post('tenant.campaigns.close'));
const remove = () => ask(t('campaigns.delete_confirm'), { danger: true }).then((ok) => ok && router.delete(route('tenant.campaigns.destroy', { campaign: c.id })));

const cancelling = ref(false);
const cancelForm = useForm({ reason: '' });
const cancel = () => cancelForm.post(route('tenant.campaigns.cancel', { campaign: c.id }), { preserveScroll: true });
const total = computed(() => props.rows.reduce((sum, r) => sum + Number(r.amount), 0).toFixed(2));

const statusTone = { draft: 'neutral', active: 'accent', closed: 'success', cancelled: 'muted' };
const rowTone = { open: 'neutral', partial: 'warn', paid: 'success', void: 'muted' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="c.name" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.campaigns.index')" :back-label="t('campaigns.title')">
                {{ c.name }}
                <StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip>
                <template #meta>
                    <span>{{ c.building }}</span><span>{{ c.fund }}</span><span>{{ c.method }}</span><span v-if="c.applies_to !== 'all_units'">{{ c.scope }}</span>
                    <span>{{ t('campaigns.due_date') }}: <span class="figure">{{ fdate(c.due_date) }}</span></span><span v-if="c.assembly">{{ c.assembly }}</span><span v-else-if="c.decision_ref">{{ t('campaigns.decision_ref') }}: {{ c.decision_ref }}</span>
                </template>
                <template v-if="c.status === 'draft' && can.manage" #actions>
                    <SecondaryLink :href="route('tenant.campaigns.edit', { campaign: c.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <InputError :message="$page.props.errors.campaign" />
            <p v-if="c.description" class="whitespace-pre-line rounded-lg bg-paper-2 p-4 text-sm text-ink-2 shadow-panel sm:p-5">{{ c.description }}</p>

            <Panel v-if="progress">
                <div class="flex items-baseline justify-between gap-3">
                    <h2 class="campaign-title text-base font-semibold text-ink">{{ t('campaigns.progress') }}</h2>
                    <span class="figure text-2xl font-semibold text-success-ink">{{ progress.percent }}%</span>
                </div>
                <div class="mt-2 h-3 overflow-hidden rounded-full bg-paper-3" aria-hidden="true"><div class="h-full origin-left rounded-full bg-success-ink" :style="{ transform: `scaleX(${Math.min(100, progress.percent) / 100})` }"></div></div>
                <dl class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <DescriptionItem :label="t('campaigns.charged')"><span class="figure text-lg font-semibold">{{ money(progress.charged, currency) }}</span></DescriptionItem>
                    <DescriptionItem :label="t('campaigns.collected')"><span class="figure text-lg font-semibold text-success-ink">{{ money(progress.collected, currency) }}</span></DescriptionItem>
                    <DescriptionItem :label="t('campaigns.outstanding')"><span class="figure text-lg font-semibold text-error">{{ money(progress.outstanding, currency) }}</span></DescriptionItem>
                </dl>
                <p class="mt-3 text-[0.8125rem] text-ink-2">{{ t('campaigns.units_paid', { paid: progress.paid_units, units: progress.units }) }}</p>
            </Panel>

            <Panel v-if="can.run && ['draft', 'active'].includes(c.status)">
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <PrimaryButton v-if="c.status === 'draft'" type="button" @click="launch">{{ t('campaigns.launch') }}</PrimaryButton>
                    <template v-if="c.status === 'active'">
                        <PrimaryButton type="button" @click="close">{{ t('campaigns.close') }}</PrimaryButton>
                        <RowAction tone="error" class="justify-center" @click="cancelling = !cancelling">{{ t('campaigns.cancel') }}</RowAction>
                    </template>
                </div>
                <form v-if="cancelling" class="mt-4 space-y-3 border-t border-rule pt-4" @submit.prevent="cancel">
                    <FormField for="cancel-reason" :label="t('campaigns.cancel_reason')" :error="cancelForm.errors.reason"><input id="cancel-reason" v-model="cancelForm.reason" required maxlength="255" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10" /></FormField>
                    <p class="text-[0.8125rem] text-ink-2">{{ t('campaigns.cancel_hint') }}</p>
                    <PrimaryButton :disabled="cancelForm.processing" class="w-full sm:w-auto">{{ t('campaigns.cancel') }}</PrimaryButton>
                </form>
            </Panel>
            <p v-if="c.status === 'cancelled' && c.cancel_reason" class="rounded-lg bg-warn-tint p-4 text-sm text-warn-ink">{{ c.cancel_reason }}</p>

            <Panel :title="t('campaigns.preview')" flush>
                <p v-if="c.status === 'draft'" class="px-4 pb-3 text-[0.8125rem] text-ink-2 sm:px-6">{{ t('campaigns.preview_hint') }}</p>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="r in rows" :key="r.unit_id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5 sm:px-6" :class="{ 'opacity-60': r.status === 'void' }">
                        <Link :href="route('tenant.units.show', { unit: r.unit_id })" :class="['min-w-0 flex-1 text-sm text-ink', link]">{{ r.label }}</Link>
                        <span class="figure text-sm font-medium">{{ money(r.amount, currency) }}</span>
                        <template v-if="progress">
                            <span class="text-[0.8125rem] text-muted">{{ t('campaigns.paid') }} <span class="figure text-ink-2">{{ money(r.paid, currency) }}</span></span>
                            <StatusChip :tone="rowTone[r.status] ?? 'neutral'">{{ r.status_label }}</StatusChip>
                        </template>
                    </li>
                    <li v-if="c.status === 'draft'" class="flex items-center justify-between gap-3 bg-paper-3 px-4 py-3 font-semibold sm:px-6"><span>{{ t('campaigns.total') }}</span><span class="figure">{{ money(total, currency) }}</span></li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.campaign-title { min-width: 0; overflow-wrap: break-word; }
</style>
