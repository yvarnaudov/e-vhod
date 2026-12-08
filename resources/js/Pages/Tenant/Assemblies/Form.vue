<script setup>
import DateInput from '@/Components/DateInput.vue';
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
import { t } from '@/i18n';

const props = defineProps({ assembly: Object, buildings: Array, persons: Array, types: Array, templates: Array, defaults: Object });

const form = useForm({
    building_id: props.assembly?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    type: props.assembly?.type ?? (props.defaults?.template ? 'extraordinary' : 'regular'),
    template: props.defaults?.template ?? '',
    scheduled_at: props.assembly?.scheduled_at ?? '',
    location: props.assembly?.location ?? '',
    meeting_url: props.assembly?.meeting_url ?? '',
    meeting_note: props.assembly?.meeting_note ?? '',
    called_by_person_id: props.assembly?.called_by_person_id ?? '',
    agenda_notes: props.assembly?.agenda_notes ?? '',
});
useLeaveGuard(form);

const title = props.assembly ? t('assemblies.edit') : t('assemblies.add');
const submit = () => {
    form.transform((d) => ({ ...d, template: d.template || null, called_by_person_id: d.called_by_person_id || null, meeting_url: d.meeting_url || null, meeting_note: d.meeting_note || null }));
    return props.assembly ? form.put(route('tenant.assemblies.update', { assembly: props.assembly.id })) : form.post(route('tenant.assemblies.store'));
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="assembly ? route('tenant.assemblies.show', { assembly: assembly.id }) : route('tenant.assemblies.index')" :back-label="assembly ? assembly.type_label : t('assemblies.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="type" :label="t('assemblies.type')" :error="form.errors.type">
                            <SelectInput id="type" v-model="form.type"><option v-for="x in types" :key="x.value" :value="x.value">{{ x.label }}</option></SelectInput>
                        </FormField>
                        <FormField v-if="!assembly" for="template" :label="t('assemblies.template')" :error="form.errors.template" :hint="t('assemblies.template_hint')" class="sm:col-span-2">
                            <SelectInput id="template" v-model="form.template"><option value="">{{ t('assemblies.template_none') }}</option><option v-for="x in templates" :key="x.value" :value="x.value">{{ x.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="scheduled_at" :label="t('assemblies.when')" :error="form.errors.scheduled_at"><DateInput id="scheduled_at" type="datetime-local" class="block w-full" v-model="form.scheduled_at" required /></FormField>
                        <FormField for="location" :label="t('assemblies.where')" :error="form.errors.location"><TextInput id="location" class="block w-full" v-model="form.location" required /></FormField>
                        <FormField for="meeting_url" :label="t('assemblies.video_url')" :error="form.errors.meeting_url" :hint="t('assemblies.video_url_hint')"><TextInput id="meeting_url" type="url" inputmode="url" class="block w-full" v-model="form.meeting_url" placeholder="https://" /></FormField>
                        <FormField for="meeting_note" :label="t('assemblies.video_note')" :error="form.errors.meeting_note" :hint="t('assemblies.video_note_hint')"><TextInput id="meeting_note" class="block w-full" v-model="form.meeting_note" maxlength="255" /></FormField>
                        <FormField for="called_by_person_id" :label="t('assemblies.called_by')" :error="form.errors.called_by_person_id" class="sm:col-span-2">
                            <SelectInput id="called_by_person_id" v-model="form.called_by_person_id"><option value="">{{ t('assemblies.item_none') }}</option><option v-for="p in persons" :key="p.id" :value="p.id">{{ p.name }}</option></SelectInput>
                        </FormField>
                        <FormField for="agenda_notes" :label="t('assemblies.notes')" class="sm:col-span-2"><textarea id="agenda_notes" rows="3" v-model="form.agenda_notes" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="assembly ? route('tenant.assemblies.show', { assembly: assembly.id }) : route('tenant.assemblies.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
