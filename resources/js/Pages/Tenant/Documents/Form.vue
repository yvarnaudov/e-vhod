<script setup>
import FileInput from '@/Components/FileInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ask } from '@/confirm';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ document: Object, buildings: Array, categories: Array, visibilities: Array, defaults: Object, organization_wide: Boolean });

// Staff work in one building (the switcher's), so a new document is filed there; the only choice left is to file it for the whole
// organization instead. A document attached to a record belongs to that record's building.
const here = usePage().props.buildingSwitcher?.active ?? props.buildings[0]?.id ?? '';

const form = useForm({
    name: props.document?.name ?? '',
    category: props.document?.category ?? 'other',
    visibility: props.document?.visibility ?? 'staff',
    building_id: props.document ? (props.document.building_id ?? '') : (props.defaults?.target?.building_id ?? props.defaults?.building ?? here),
    file: null,
    target_type: props.defaults?.target?.type ?? '',
    target_id: props.defaults?.target?.id ?? '',
});
useLeaveGuard(form);
const wide = computed({ get: () => !form.building_id, set: (on) => (form.building_id = on ? '' : props.document?.building_id || here) });

const title = props.document ? t('documents.edit') : t('documents.add');
const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.documents.destroy', { document: props.document.id })));
const submit = () => {
    form.transform((d) => ({ ...d, building_id: d.building_id || null, target_type: d.target_type || null, target_id: d.target_id || null, ...(props.document ? { _method: 'put' } : {}) }))
        .post(props.document ? route('tenant.documents.update', { document: props.document.id }) : route('tenant.documents.store'), { forceFormData: true });
};
// A file just chosen names the document, unless a name was already written.
watch(() => form.file, (file) => {
    if (!form.name && file) form.name = file.name.replace(/\.[^.]+$/, '');
});
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.documents.index')" :back-label="t('documents.title')">
                {{ title }}
                <template v-if="document" #actions><RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <p v-if="defaults?.target" class="rounded-md bg-accent-tint p-3 text-sm text-ink sm:col-span-2">{{ t('documents.attached_to', { target: defaults.target.label }) }}</p>

                        <FormField v-if="!document" for="file" :label="t('documents.file')" :error="form.errors.file" class="sm:col-span-2">
                            <FileInput id="file" required v-model="form.file" />
                        </FormField>
                        <p v-else class="text-sm text-ink-2 sm:col-span-2">{{ t('documents.current_file') }}: <span class="break-all text-ink">{{ document.file_name }}</span></p>

                        <FormField for="name" :label="t('documents.name')" :error="form.errors.name" class="sm:col-span-2"><TextInput id="name" class="block w-full" v-model="form.name" required /></FormField>
                        <FormField for="category" :label="t('documents.category')"><SelectInput id="category" v-model="form.category"><option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option></SelectInput></FormField>
                        <FormField for="visibility" :label="t('documents.visibility')" :error="form.errors.visibility"><SelectInput id="visibility" v-model="form.visibility"><option v-for="v in visibilities" :key="v.value" :value="v.value">{{ v.label }}</option></SelectInput></FormField>
                        <div v-if="organization_wide && !defaults?.target" class="sm:col-span-2">
                            <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input id="building_id" v-model="wide" type="checkbox" class="size-5 rounded" />{{ t('documents.organization_wide') }}</label>
                            <InputError :message="form.errors.building_id" />
                        </div>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="route('tenant.documents.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
