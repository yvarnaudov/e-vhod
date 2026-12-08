<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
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
import { Head, router, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ account: Object, buildings: Array, parsers: Array, defaults: Object, holder_kinds: Array });
const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.bank-accounts.destroy', { bankAccount: props.account.id })));

const form = useForm({
    building_id: props.account?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    bank_name: props.account?.bank_name ?? '',
    iban: props.account?.iban ?? '',
    bic: props.account?.bic ?? '',
    account_holder: props.account?.account_holder ?? '',
    holder_kind: props.account?.holder_kind ?? '',
    is_default: props.account?.is_default ?? true,
    parser_key: props.account?.parser_key ?? props.parsers[0]?.value ?? 'generic_csv',
    opening_balance: props.account?.opening_balance ?? '',
    opening_balance_on: props.account?.opening_balance_on ?? '',
});
useLeaveGuard(form);

const title = props.account ? t('bank.edit') : t('bank.add');
const submit = () => (props.account ? form.put(route('tenant.bank-accounts.update', { bankAccount: props.account.id })) : form.post(route('tenant.bank-accounts.store')));
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.bank-accounts.index')" :back-label="t('bank.title')">
                {{ title }}
                <template v-if="account" #actions><RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="bank_name" :label="t('bank.bank_name')" :error="form.errors.bank_name"><TextInput id="bank_name" class="block w-full" v-model="form.bank_name" required /></FormField>
                        <FormField for="bic" :label="t('bank.bic')" :error="form.errors.bic"><TextInput id="bic" class="block w-full" v-model="form.bic" /></FormField>
                        <FormField for="iban" :label="t('bank.iban')" :error="form.errors.iban" class="sm:col-span-2"><TextInput id="iban" class="figure block w-full" v-model="form.iban" required /></FormField>
                        <FormField for="account_holder" :label="t('bank.account_holder')" :error="form.errors.account_holder" class="sm:col-span-2"><TextInput id="account_holder" class="block w-full" v-model="form.account_holder" required /></FormField>
                        <FormField for="holder_kind" :label="t('bank.holder_kind')" :error="form.errors.holder_kind" :hint="t('bank.holder_kind_hint')" class="sm:col-span-2">
                            <select id="holder_kind" v-model="form.holder_kind" class="block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10"><option value="">{{ t('bank.holder_kind_unset') }}</option><option v-for="k in holder_kinds" :key="k.value" :value="k.value">{{ k.label }}</option></select>
                        </FormField>
                        <FormField for="parser_key" :label="t('bank.parser')" :error="form.errors.parser_key">
                            <SelectInput id="parser_key" v-model="form.parser_key"><option v-for="p in parsers" :key="p.value" :value="p.value">{{ p.label }}</option></SelectInput>
                        </FormField>
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:self-end"><input v-model="form.is_default" type="checkbox" class="size-5 rounded" />{{ t('bank.is_default') }}</label>
                        <FormField for="opening_balance" :label="t('bank.opening')" :error="form.errors.opening_balance"><TextInput id="opening_balance" inputmode="decimal" class="block w-full" v-model="form.opening_balance" /></FormField>
                        <FormField for="opening_balance_on" :label="t('bank.opening_on')"><DateInput id="opening_balance_on" class="block w-full" v-model="form.opening_balance_on" /></FormField>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="route('tenant.bank-accounts.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
