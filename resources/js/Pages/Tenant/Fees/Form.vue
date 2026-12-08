<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money } from '@/money';
import { t } from '@/i18n';

const props = defineProps({
    schedule: Object, buildings: Array, funds: Array, unit_types: Array, units: Array, entrances: Array,
    kinds: Array, methods: Array, frequencies: Array, applies: Array, defaults: Object, allowed_methods: Object, decision_methods: Object,
});

const currency = usePage().props.auth.tenant.currency;
const today = new Date().toISOString().slice(0, 10);

const form = useForm({
    building_id: props.schedule?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    fund_id: props.schedule?.fund_id ?? '',
    name: props.schedule?.name ?? '',
    kind: props.schedule?.kind ?? props.kinds[0].value,
    calc_method: props.schedule?.calc_method ?? props.methods[0].value,
    amount: props.schedule?.amount ?? '',
    frequency: props.schedule?.frequency ?? 'monthly',
    starts_on: props.schedule?.starts_on ?? today.slice(0, 8) + '01',
    ends_on: props.schedule?.ends_on ?? '',
    due_day: props.schedule?.due_day ?? 10,
    applies_to: props.schedule?.applies_to ?? 'all_units',
    target_ids: props.schedule?.target_ids ?? [],
    active: props.schedule?.active ?? true,
    notes: props.schedule?.notes ?? '',
    decision_ref: props.schedule?.decision_ref ?? '',
});
useLeaveGuard(form);

const buildingFunds = computed(() => props.funds.filter((f) => f.building_id === form.building_id));
const buildingUnits = computed(() => props.units.filter((u) => u.building_id === form.building_id));
const buildingEntrances = computed(() => props.entrances.filter((e) => e.building_id === form.building_id));
const targetItems = computed(() => (form.applies_to === 'units' ? buildingUnits.value : form.applies_to === 'entrances' ? buildingEntrances.value : props.unit_types));
const isSplit = computed(() => props.methods.find((m) => m.value === form.calc_method)?.split);

// ЗУЕС: only some ways of splitting are lawful for a kind of fee (чл. 51, ал. 9; чл. 50, ал. 2), and a way other than per person needs a decision of the assembly.
const kindMethods = computed(() => props.methods.filter((m) => props.allowed_methods[form.kind]?.includes(m.value)));
const needsDecision = computed(() => props.decision_methods[form.kind]?.includes(form.calc_method));
// Only what applies to this kind of fee: the rule of чл. 51 for management costs, the идеални части for the repair fund, nothing for the rest.
const methodHint = computed(() => (form.kind === 'repair_fund' ? t('fees.method_hint_repair') : (props.allowed_methods[form.kind]?.length ?? props.methods.length) < props.methods.length ? t('fees.method_hint') : undefined));
const syncMethod = () => {
    if (!kindMethods.value.some((m) => m.value === form.calc_method)) form.calc_method = kindMethods.value[0]?.value ?? form.calc_method;
};
// An old schedule may still use a way the law no longer allows for its kind: keep it visible so it can be changed, not silently swapped.
const methodChoices = computed(() => (kindMethods.value.some((m) => m.value === form.calc_method) ? kindMethods.value : [...props.methods.filter((m) => m.value === form.calc_method), ...kindMethods.value]));

// Keep the fund valid for the chosen building.
const syncFund = () => {
    if (!buildingFunds.value.some((f) => f.id === form.fund_id)) form.fund_id = buildingFunds.value[0]?.id ?? '';
};
syncFund();

const title = props.schedule ? t('fees.edit') : t('fees.add');
const submit = () => (props.schedule ? form.put(route('tenant.fee-schedules.update', { fee_schedule: props.schedule.id })) : form.post(route('tenant.fee-schedules.store')));

// Live preview of the distribution for the unsaved form (JSON endpoint).
const period = ref(today.slice(0, 7));
const preview = ref(null);
const previewError = ref('');

const loadPreview = async () => {
    preview.value = null;
    previewError.value = '';

    const token = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
    const response = await fetch(route('tenant.fee-schedules.preview'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token },
        body: JSON.stringify({ ...form.data(), period: period.value }),
    });
    const body = await response.json();

    if (response.ok) preview.value = body;
    else previewError.value = Object.values(body.errors ?? {}).flat().join(' ') || body.message;
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.fee-schedules.index')" :back-label="t('fees.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="fund_id" :label="t('fees.fund')" :error="form.errors.fund_id">
                            <SelectInput id="fund_id" v-model="form.fund_id"><option v-for="f in buildingFunds" :key="f.id" :value="f.id">{{ f.name }}</option></SelectInput>
                        </FormField>
                        <FormField for="name" :label="t('fees.name')" :error="form.errors.name" class="sm:col-span-2"><TextInput id="name" class="block w-full" v-model="form.name" required /></FormField>
                        <FormField for="kind" :label="t('fees.kind')">
                            <SelectInput id="kind" v-model="form.kind" @change="syncMethod"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="calc_method" :label="t('fees.method')" :error="form.errors.calc_method" :hint="methodHint">
                            <SelectInput id="calc_method" v-model="form.calc_method"><option v-for="m in methodChoices" :key="m.value" :value="m.value">{{ m.label }}</option></SelectInput>
                        </FormField>
                        <FormField v-if="needsDecision || form.decision_ref" for="decision_ref" :label="t('fees.decision_ref')" :error="form.errors.decision_ref" :hint="t('fees.decision_hint')" class="sm:col-span-2">
                            <TextInput id="decision_ref" class="block w-full" v-model="form.decision_ref" :required="needsDecision" />
                        </FormField>
                        <FormField for="amount" :label="isSplit ? t('fees.amount_total') : t('fees.amount_rate')" :error="form.errors.amount"><TextInput id="amount" inputmode="decimal" class="block w-full" v-model="form.amount" required /></FormField>
                        <FormField for="frequency" :label="t('fees.frequency')">
                            <SelectInput id="frequency" v-model="form.frequency"><option v-for="f in frequencies" :key="f.value" :value="f.value">{{ f.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="starts_on" :label="t('fees.starts_on')" :error="form.errors.starts_on"><DateInput id="starts_on" class="block w-full" v-model="form.starts_on" required /></FormField>
                        <FormField for="ends_on" :label="t('fees.ends_on')" :error="form.errors.ends_on"><DateInput id="ends_on" class="block w-full" v-model="form.ends_on" /></FormField>
                        <FormField for="due_day" :label="t('fees.due_day')" :error="form.errors.due_day"><TextInput id="due_day" type="number" min="1" max="31" inputmode="numeric" class="block w-full" v-model="form.due_day" required /></FormField>
                        <FormField for="applies_to" :label="t('fees.applies_to')">
                            <SelectInput id="applies_to" v-model="form.applies_to" @change="form.target_ids = []"><option v-for="a in applies" :key="a.value" :value="a.value">{{ a.label }}</option></SelectInput>
                        </FormField>

                        <fieldset v-if="form.applies_to !== 'all_units'" class="sm:col-span-2">
                            <legend class="text-sm font-medium text-ink">{{ t('fees.targets') }}</legend>
                            <div class="mt-1 grid max-h-56 grid-cols-1 gap-x-3 overflow-y-auto rounded-md border border-rule p-2 text-sm sm:grid-cols-3">
                                <label v-for="item in targetItems" :key="item.id" class="flex min-h-11 items-center gap-3 sm:min-h-9">
                                    <input type="checkbox" class="size-5 shrink-0 rounded" :value="item.id" v-model="form.target_ids" />
                                    <span>{{ item.label ?? item.name }}</span>
                                </label>
                            </div>
                            <InputError class="mt-1" :message="form.errors.target_ids" />
                        </fieldset>

                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:col-span-2"><input type="checkbox" v-model="form.active" class="size-5 rounded" />{{ t('fees.active') }}</label>
                        <FormField for="notes" :label="t('fees.notes')" class="sm:col-span-2"><textarea id="notes" rows="2" v-model="form.notes" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                    </div>
                </Panel>

                <FormActions>
                    <SecondaryLink :href="route('tenant.fee-schedules.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>

            <Panel :title="t('fees.preview')">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div>
                        <label for="fee-period" class="mb-1 block text-sm text-ink-2">{{ t('fees.period') }}</label>
                        <DateInput id="fee-period" v-model="period" type="month" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10 sm:w-auto" />
                    </div>
                    <SecondaryButton type="button" @click="loadPreview">{{ t('fees.preview') }}</SecondaryButton>
                </div>

                <p v-if="previewError" class="mt-3 rounded-md bg-error-tint px-3 py-2 text-sm text-error" role="alert">{{ previewError }}</p>

                <p v-if="preview?.below_minimum" class="mt-3 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">{{ t('fees.below_minimum_note', { count: preview.below_minimum.count, minimum: preview.below_minimum.minimum, units: preview.below_minimum.units.join(', ') }) }}</p>

                <ul v-if="preview" class="-mx-4 mt-4 divide-y divide-rule border-t border-rule sm:-mx-6">
                    <li v-for="r in preview.rows" :key="r.unit_id" class="flex items-center gap-3 px-4 py-2 text-sm sm:px-6"><span class="min-w-0 flex-1 text-ink">{{ r.label }}</span><span class="text-[0.8125rem] text-muted">{{ r.heads !== null ? t('fees.heads') : t('fees.residents') }} <span class="figure text-ink-2">{{ r.heads ?? r.residents }}</span></span><span class="figure w-24 text-end font-medium">{{ money(r.amount, currency) }}</span></li>
                    <li class="flex items-center justify-between gap-3 bg-paper-3 px-4 py-3 font-semibold sm:px-6"><span>{{ t('fees.total') }}</span><span class="figure">{{ money(preview.total, currency) }}</span></li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
