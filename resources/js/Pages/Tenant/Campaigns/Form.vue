<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ campaign: Object, buildings: Array, funds: Array, assemblies: Array, methods: Array, entrances: Array, units: Array, scopes: Array, defaults: Object });

const form = useForm({
    building_id: props.campaign?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    fund_id: props.campaign?.fund_id ?? '',
    assembly_id: props.campaign?.assembly_id ?? '',
    applies_to: props.campaign?.applies_to ?? 'all_units',
    target_ids: props.campaign?.target_ids ?? [],
    decision_ref: props.campaign?.decision_ref ?? '',
    name: props.campaign?.name ?? '',
    description: props.campaign?.description ?? '',
    calc_method: props.campaign?.calc_method ?? 'split_by_ideal_parts',
    amount: props.campaign?.amount ?? '',
    due_date: props.campaign?.due_date ?? '',
});
useLeaveGuard(form);

const buildingFunds = computed(() => props.funds.filter((f) => f.building_id === form.building_id));
const targetItems = computed(() => (form.applies_to === 'units' ? props.units : props.entrances).filter((i) => i.building_id === form.building_id));
const buildingAssemblies = computed(() => props.assemblies.filter((a) => a.building_id === form.building_id));

// The repair fund is the natural home for an extraordinary collection; keep the fund valid for the building.
const syncBuilding = () => {
    if (!buildingFunds.value.some((f) => f.id === form.fund_id)) form.fund_id = (buildingFunds.value.find((f) => f.name.includes('Ремонт')) ?? buildingFunds.value[0])?.id ?? '';
    form.target_ids = form.target_ids.filter((id) => targetItems.value.some((i) => i.id === id));
    if (!buildingAssemblies.value.some((a) => a.id === form.assembly_id)) form.assembly_id = '';
};
syncBuilding();

const title = props.campaign ? t('campaigns.edit') : t('campaigns.add');
const submit = () => {
    const data = form.transform((d) => ({ ...d, assembly_id: d.assembly_id || null, target_ids: d.applies_to === 'all_units' ? [] : d.target_ids }));
    return props.campaign ? data.put(route('tenant.campaigns.update', { campaign: props.campaign.id })) : data.post(route('tenant.campaigns.store'));
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="campaign ? route('tenant.campaigns.show', { campaign: campaign.id }) : route('tenant.campaigns.index')" :back-label="campaign ? campaign.name : t('campaigns.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="name" :label="t('campaigns.name')" :error="form.errors.name" class="sm:col-span-2"><TextInput id="name" class="block w-full" v-model="form.name" required /></FormField>
                        <FormField for="fund_id" :label="t('campaigns.fund')" :error="form.errors.fund_id">
                            <SelectInput id="fund_id" v-model="form.fund_id"><option v-for="f in buildingFunds" :key="f.id" :value="f.id">{{ f.name }}</option></SelectInput>
                        </FormField>
                        <FormField for="calc_method" :label="t('campaigns.method')" :error="form.errors.calc_method">
                            <SelectInput id="calc_method" v-model="form.calc_method"><option v-for="m in methods" :key="m.value" :value="m.value">{{ m.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="amount" :label="t('campaigns.target')" :error="form.errors.amount"><TextInput id="amount" inputmode="decimal" class="block w-full" v-model="form.amount" required /></FormField>
                        <FormField for="due_date" :label="t('campaigns.due_date')" :error="form.errors.due_date"><DateInput id="due_date" class="block w-full" v-model="form.due_date" required /></FormField>
                        <FormField for="assembly_id" :label="t('campaigns.assembly')" :error="form.errors.assembly_id">
                            <SelectInput id="assembly_id" v-model="form.assembly_id"><option value="">{{ t('campaigns.no_assembly') }}</option><option v-for="a in buildingAssemblies" :key="a.id" :value="a.id">{{ a.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="applies_to" :label="t('campaigns.scope')" :error="form.errors.applies_to">
                            <SelectInput id="applies_to" v-model="form.applies_to" @change="form.target_ids = []"><option v-for="s in scopes" :key="s.value" :value="s.value">{{ s.label }}</option></SelectInput>
                        </FormField>
                        <template v-if="form.applies_to !== 'all_units'">
                            <p class="rounded-md bg-warn-tint p-3 text-sm text-warn-ink sm:col-span-2">{{ t('campaigns.partial_warning') }}</p>
                            <fieldset class="sm:col-span-2">
                                <legend class="text-sm font-medium text-ink">{{ t('campaigns.targets') }}</legend>
                                <div class="mt-1 grid max-h-56 grid-cols-1 gap-x-3 overflow-y-auto rounded-md border border-rule p-2 text-sm sm:grid-cols-3">
                                    <label v-for="item in targetItems" :key="item.id" class="flex min-h-11 items-center gap-3 sm:min-h-9">
                                        <input type="checkbox" class="size-5 shrink-0 rounded" :value="item.id" v-model="form.target_ids" />
                                        <span>{{ item.name }}</span>
                                    </label>
                                </div>
                                <InputError class="mt-1" :message="form.errors.target_ids" />
                            </fieldset>
                            <FormField for="decision_ref" :label="t('campaigns.decision_ref')" :error="form.errors.decision_ref" class="sm:col-span-2"><TextInput id="decision_ref" class="block w-full" v-model="form.decision_ref" :placeholder="t('campaigns.decision_ref_hint')" /></FormField>
                        </template>
                        <FormField for="description" :label="t('campaigns.description')" :error="form.errors.description" class="sm:col-span-2"><textarea id="description" rows="3" v-model="form.description" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="route('tenant.campaigns.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
