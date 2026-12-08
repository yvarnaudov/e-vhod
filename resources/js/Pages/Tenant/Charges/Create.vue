<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import TextInput from '@/Components/TextInput.vue';
import UnitPicker from '@/Components/UnitPicker.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ units: Array, unit_id: String, today: String });

const form = useForm({ unit_id: props.unit_id ?? '', description: '', amount: '', due_date: props.today });
useLeaveGuard(form);

const submit = () => form.post(route('tenant.charges.store'));
</script>

<template>
    <Head :title="t('charges.add_manual')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.charges.index')" :back-label="t('charges.title')">{{ t('charges.add_manual') }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate class="grid gap-4 rounded-lg bg-paper-2 p-4 shadow-panel sm:grid-cols-2 sm:p-6" @submit.prevent="submit">
                <p class="text-sm text-ink-2 sm:col-span-2">{{ t('charges.manual_hint') }}</p>
                <div class="sm:col-span-2">
                    <InputLabel for="unit_id" :value="t('charges.unit')" />
                    <UnitPicker id="unit_id" v-model="form.unit_id" :units="units" required class="mt-1" />
                    <InputError class="mt-2" :message="form.errors.unit_id" />
                </div>
                <div class="sm:col-span-2">
                    <InputLabel for="description" :value="t('charges.description')" />
                    <TextInput id="description" class="mt-1 block w-full" v-model="form.description" required maxlength="255" />
                    <InputError class="mt-2" :message="form.errors.description" />
                </div>
                <div>
                    <InputLabel for="amount" :value="t('charges.amount')" />
                    <TextInput id="amount" inputmode="decimal" class="mt-1 block w-full" v-model="form.amount" required />
                    <InputError class="mt-2" :message="form.errors.amount" />
                </div>
                <div>
                    <InputLabel for="due_date" :value="t('charges.due')" />
                    <DateInput id="due_date" class="mt-1 block w-full" v-model="form.due_date" required />
                    <InputError class="mt-2" :message="form.errors.due_date" />
                </div>

                <FormActions class="sm:col-span-2">
                    <SecondaryLink :href="route('tenant.charges.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.create') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
