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

const props = defineProps({ signal: Object, buildings: Array, units: Array, persons: Array, categories: Array, priorities: Array, members: Array, suppliers: Array, defaults: Object });

const form = useForm({
    building_id: props.signal?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    unit_id: props.signal?.unit_id ?? props.defaults?.unit ?? '',
    reporter_person_id: props.signal?.reporter_person_id ?? '',
    category: props.signal?.category ?? props.categories[0].value,
    title: props.signal?.title ?? '',
    description: props.signal?.description ?? '',
    location: props.signal?.location ?? '',
    priority: props.signal?.priority ?? 'normal',
    assigned_to_user_id: props.signal?.assigned_to_user_id ?? '',
    supplier_id: props.signal?.supplier_id ?? '',
});
useLeaveGuard(form);

const units = computed(() => props.units.filter((u) => u.building_id === form.building_id));
const title = props.signal ? t('signals.edit') : t('signals.add');
const submit = () => {
    form.transform((d) => ({ ...d, unit_id: d.unit_id || null, reporter_person_id: d.reporter_person_id || null, assigned_to_user_id: d.assigned_to_user_id || null, supplier_id: d.supplier_id || null }));
    return props.signal ? form.put(route('tenant.signals.update', { signal: props.signal.id })) : form.post(route('tenant.signals.store'));
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="signal ? route('tenant.signals.show', { signal: signal.id }) : route('tenant.signals.index')" :back-label="signal ? signal.title : t('signals.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="title" :label="t('signals.heading')" :error="form.errors.title" class="sm:col-span-2"><TextInput id="title" class="block w-full" v-model="form.title" required /></FormField>
                        <FormField for="unit_id" :label="t('signals.unit')" :error="form.errors.unit_id">
                            <SelectInput id="unit_id" v-model="form.unit_id"><option value="">{{ t('signals.none') }}</option><option v-for="u in units" :key="u.id" :value="u.id">{{ u.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="category" :label="t('signals.category')" :error="form.errors.category">
                            <SelectInput id="category" v-model="form.category"><option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="priority" :label="t('signals.priority')">
                            <SelectInput id="priority" v-model="form.priority"><option v-for="p in priorities" :key="p.value" :value="p.value">{{ p.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="location" :label="t('signals.location')" class="sm:col-span-2"><TextInput id="location" class="block w-full" v-model="form.location" /></FormField>
                        <FormField for="description" :label="t('signals.description')" class="sm:col-span-2"><textarea id="description" rows="4" v-model="form.description" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                        <FormField for="reporter" :label="t('signals.reporter')" :error="form.errors.reporter_person_id">
                            <SelectInput id="reporter" v-model="form.reporter_person_id"><option value="">{{ t('signals.none') }}</option><option v-for="p in persons" :key="p.id" :value="p.id">{{ p.name }}</option></SelectInput>
                        </FormField>
                        <FormField for="assignee" :label="t('signals.assignee')" :error="form.errors.assigned_to_user_id">
                            <SelectInput id="assignee" v-model="form.assigned_to_user_id"><option value="">{{ t('signals.none') }}</option><option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option></SelectInput>
                        </FormField>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="signal ? route('tenant.signals.show', { signal: signal.id }) : route('tenant.signals.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
