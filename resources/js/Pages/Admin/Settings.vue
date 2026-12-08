<script setup>
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormActions from '@/Components/FormActions.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ settings: Object });

const form = useForm({ minimum_wage: props.settings.minimum_wage ?? '', minimum_wage_note: props.settings.minimum_wage_note ?? '' });
useLeaveGuard(form);
const submit = () => form.put(route('admin.settings.update'));
</script>

<template>
    <Head :title="t('admin.settings')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('admin.tenants.index')" :back-label="t('admin.tenants')">{{ t('admin.settings') }}</PageHeader></template>

        <form novalidate class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8" @submit.prevent="submit">
            <Panel :title="t('admin.minimum_wage_title')">
                <p class="mb-4 text-sm text-ink-2">{{ t('admin.minimum_wage_hint') }}</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField for="mw" :label="t('admin.minimum_wage')" :error="form.errors.minimum_wage"><TextInput id="mw" inputmode="decimal" class="block w-full sm:w-56" v-model="form.minimum_wage" /></FormField>
                    <FormField for="mw-note" :label="t('admin.minimum_wage_note')" :error="form.errors.minimum_wage_note"><TextInput id="mw-note" class="block w-full" v-model="form.minimum_wage_note" /></FormField>
                </div>
            </Panel>
            <FormActions><PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton></FormActions>
        </form>
    </AuthenticatedLayout>
</template>
