<script setup>
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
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

const props = defineProps({ unit: Object, buildings: Array, entrances: Array, types: Array, defaults: Object });

const form = useForm({
    building_id: props.unit?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    entrance_id: props.unit?.entrance_id ?? '',
    unit_type_id: props.unit?.unit_type_id ?? props.types[0]?.id ?? '',
    number: props.unit?.number ?? '',
    floor: props.unit?.floor ?? '',
    area: props.unit?.area ?? '',
    ideal_parts: props.unit?.ideal_parts ?? '0',
    cadastre_id: props.unit?.cadastre_id ?? '',
    resident_count_override: props.unit?.resident_count_override ?? '',
    fee_multiplier: props.unit?.fee_multiplier ?? 1,
    fee_multiplier_note: props.unit?.fee_multiplier_note ?? '',
    notes: props.unit?.notes ?? '',
});
useLeaveGuard(form);

const filled = (v) => v !== null && v !== undefined && String(v).trim() !== '';

const buildingEntrances = computed(() => props.entrances.filter((e) => e.building_id === form.building_id));
const title = props.unit ? t('units.edit') : t('units.add');

const submit = () => (props.unit ? form.put(route('tenant.units.update', { unit: props.unit.id })) : form.post(route('tenant.units.store')));

// What is seldom filled in sits folded away: it opens by itself when it holds something, or when the server found a mistake in it.
const extraKeys = ['resident_count_override', 'fee_multiplier', 'fee_multiplier_note', 'notes'];
const extrasFilled = Number(form.fee_multiplier) > 1 || filled(form.resident_count_override) || filled(form.notes);
const extrasOpen = computed(() => extrasFilled || extraKeys.some((k) => form.errors[k]));
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="unit ? route('tenant.units.show', { unit: unit.id }) : route('tenant.units.index')" :back-label="unit ? `${unit.type?.name ?? ''} ${unit.number}` : t('units.title')">{{ title }}</PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <div class="space-y-4">
                    <Panel :title="t('units.group_main')">
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <FormField for="entrance_id" :label="t('units.entrance')" :error="form.errors.entrance_id">
                                <SelectInput id="entrance_id" v-model="form.entrance_id"><option value="">{{ t('units.none') }}</option><option v-for="e in buildingEntrances" :key="e.id" :value="e.id">{{ e.name }}</option></SelectInput>
                            </FormField>
                            <FormField for="floor" :label="t('units.floor')" :error="form.errors.floor">
                                <TextInput id="floor" type="number" step="any" inputmode="decimal" class="block w-full" v-model="form.floor" />
                            </FormField>
                            <FormField for="unit_type_id" :label="t('units.type')" :error="form.errors.unit_type_id">
                                <SelectInput id="unit_type_id" v-model="form.unit_type_id"><option v-for="ty in types" :key="ty.id" :value="ty.id">{{ ty.name }}</option></SelectInput>
                            </FormField>
                            <FormField for="number" :label="t('units.number')" :error="form.errors.number">
                                <TextInput id="number" class="block w-full" v-model="form.number" required />
                            </FormField>
                        </div>
                    </Panel>

                    <Panel :title="t('units.group_size')">
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <FormField for="area" :label="t('units.area')" :error="form.errors.area">
                                <TextInput id="area" type="number" step="any" inputmode="decimal" class="block w-full" v-model="form.area" />
                            </FormField>
                            <FormField for="ideal_parts" :label="t('units.ideal_parts')" :error="form.errors.ideal_parts" :info-label="t('buildings.registry_help_field', { name: t('units.ideal_parts') })">
                                <template #info>
                                    <p>{{ t('units.ideal_parts_info') }}</p>
                                    <p class="mt-3 font-medium">{{ t('units.ideal_parts_where') }}</p>
                                    <ul class="mt-1 list-disc space-y-1 ps-5">
                                        <li v-for="n in 4" :key="n">{{ t(`units.ideal_parts_source_${n}`) }}</li>
                                    </ul>
                                    <p class="mt-3 text-muted">{{ t('units.ideal_parts_same') }}</p>
                                </template>
                                <TextInput id="ideal_parts" type="number" step="any" inputmode="decimal" class="block w-full" v-model="form.ideal_parts" required />
                            </FormField>
                            <FormField for="cadastre_id" :label="t('units.cadastre_id')" :error="form.errors.cadastre_id">
                                <TextInput id="cadastre_id" class="block w-full" v-model="form.cadastre_id" />
                            </FormField>
                        </div>
                    </Panel>

                    <details class="group rounded-lg bg-paper-2 shadow-panel" :open="extrasOpen">
                        <summary class="flex min-h-14 cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 sm:px-6 [&::-webkit-details-marker]:hidden">
                            <span>
                                <span class="panel-title block text-ink">{{ t('units.group_extra') }}</span>
                                <span class="block text-[0.8125rem] text-ink-2">{{ t('units.group_extra_hint') }}</span>
                            </span>
                            <svg class="size-4 shrink-0 text-ink-2 transition-transform group-open:rotate-180" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg>
                        </summary>
                        <div class="grid gap-4 border-t border-rule px-4 py-4 sm:grid-cols-2 sm:px-6 sm:py-5 lg:grid-cols-4">
                            <FormField for="resident_count_override" :label="t('units.resident_count_override')" :error="form.errors.resident_count_override" :hint="t('units.resident_count_hint')">
                                <TextInput id="resident_count_override" type="number" step="1" inputmode="numeric" class="block w-full" v-model="form.resident_count_override" />
                            </FormField>
                            <FormField for="fee_multiplier" :label="t('units.fee_multiplier')" :error="form.errors.fee_multiplier" :hint="t('units.fee_multiplier_hint')" class="lg:col-span-1">
                                <SelectInput id="fee_multiplier" v-model="form.fee_multiplier"><option v-for="m in [1, 3, 4, 5]" :key="m" :value="m">{{ m === 1 ? t('units.fee_multiplier_none') : `×${m}` }}</option></SelectInput>
                            </FormField>
                            <FormField v-if="Number(form.fee_multiplier) > 1" for="fee_multiplier_note" :label="t('units.fee_multiplier_note')" :error="form.errors.fee_multiplier_note" class="sm:col-span-2">
                                <TextInput id="fee_multiplier_note" class="block w-full" v-model="form.fee_multiplier_note" required />
                            </FormField>
                            <FormField for="notes" :label="t('units.notes')" :error="form.errors.notes" class="sm:col-span-2 lg:col-span-4">
                                <textarea id="notes" rows="3" v-model="form.notes" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                            </FormField>
                        </div>
                    </details>
                </div>

                <FormActions>
                    <SecondaryLink :href="unit ? route('tenant.units.show', { unit: unit.id }) : route('tenant.units.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
