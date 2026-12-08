<script setup>
import FileInput from '@/Components/FileInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ accounts: Array, account_id: String });

const form = useForm({ bank_account_id: props.account_id ?? props.accounts[0]?.id ?? '', file: null });
const selected = computed(() => props.accounts.find((a) => a.id === form.bank_account_id));
const upload = () => form.post(route('tenant.bank.import.store'), { forceFormData: true });
</script>

<template>
    <Head :title="t('bank.import')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.bank-accounts.index')" :back-label="t('bank.title')">{{ t('bank.import') }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form @submit.prevent="upload">
                <Panel>
                    <div class="space-y-4">
                        <div v-if="selected?.parser === 'generic_csv' || !selected">
                            <p class="text-sm text-ink-2">{{ t('bank.import_hint') }}</p>
                            <a :href="route('tenant.bank.import.template')" class="mt-1 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-8">{{ t('bank.download_template') }}</a>
                        </div>
                        <p v-else class="text-sm text-ink-2">{{ t('bank.import_hint_format', { format: selected.parser_label }) }}</p>

                        <FormField for="bank_account_id" :label="t('bank.account')" :error="form.errors.bank_account_id">
                            <SelectInput id="bank_account_id" v-model="form.bank_account_id"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.label }}</option></SelectInput>
                        </FormField>
                        <FormField for="file" :label="t('bank.file')" :error="form.errors.file">
                            <FileInput id="file" accept=".csv,.txt,.sta,.mt940,.940,.xml,text/csv,text/xml" required v-model="form.file" />
                        </FormField>
                    </div>
                </Panel>
                <div class="mt-4 flex sm:justify-end"><PrimaryButton :disabled="form.processing" class="w-full sm:w-auto">{{ t('bank.upload') }}</PrimaryButton></div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
