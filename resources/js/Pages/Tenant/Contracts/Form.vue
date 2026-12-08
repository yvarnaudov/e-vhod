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
import SuppliersModal from '@/Components/Expenses/SuppliersModal.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ contract: Object, buildings: Array, suppliers: Array, defaults: Object });

const form = useForm({
    building_id: props.contract?.building_id ?? props.defaults?.building ?? props.buildings[0]?.id ?? '',
    supplier_id: props.contract?.supplier_id ?? props.defaults?.supplier ?? props.suppliers[0]?.id ?? '',
    subject: props.contract?.subject ?? '',
    starts_on: props.contract?.starts_on ?? new Date().toISOString().slice(0, 10),
    ends_on: props.contract?.ends_on ?? '',
    amount: props.contract?.amount ?? '',
    renewal_notice_days: props.contract?.renewal_notice_days ?? 30,
    notes: props.contract?.notes ?? '',
});
useLeaveGuard(form);

// Suppliers are managed in a window over the form. A supplier just added is picked; if the picked one is deleted the first takes its place.
const suppliersOpen = ref(false);
watch(() => props.suppliers, (list) => {
    if (!list.some((s) => s.id === form.supplier_id)) form.supplier_id = list[0]?.id ?? '';
});

const title = props.contract ? t('contracts.edit') : t('contracts.add');
const submit = () => {
    const data = form.transform((d) => ({ ...d, ends_on: d.ends_on || null, amount: d.amount === '' ? null : d.amount }));
    return props.contract ? data.put(route('tenant.contracts.update', { contract: props.contract.id })) : data.post(route('tenant.contracts.store'));
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="contract ? route('tenant.contracts.show', { contract: contract.id }) : route('tenant.contracts.index')" :back-label="contract ? contract.subject : t('contracts.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!suppliers.length" class="mb-4 rounded-lg bg-warn-tint p-4 text-sm text-warn-ink">
                {{ t('contracts.no_suppliers') }} <button type="button" class="font-medium underline" @click="suppliersOpen = true">{{ t('contracts.add_supplier') }}</button>
            </p>
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="subject" :label="t('contracts.subject')" :error="form.errors.subject" class="sm:col-span-2"><TextInput id="subject" class="block w-full" v-model="form.subject" required :placeholder="t('contracts.subject_hint')" /></FormField>
                        <FormField for="supplier_id" :label="t('contracts.supplier')" :error="form.errors.supplier_id" :action="t('suppliers.manage')" @action="suppliersOpen = true"><SelectInput id="supplier_id" v-model="form.supplier_id"><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></SelectInput></FormField>
                        <FormField for="starts_on" :label="t('contracts.starts_on')" :error="form.errors.starts_on"><DateInput id="starts_on" class="block w-full" v-model="form.starts_on" required /></FormField>
                        <FormField for="ends_on" :label="t('contracts.ends_on')" :error="form.errors.ends_on" :hint="t('contracts.ends_hint')"><DateInput id="ends_on" class="block w-full" v-model="form.ends_on" /></FormField>
                        <FormField for="amount" :label="t('contracts.amount')" :error="form.errors.amount"><TextInput id="amount" inputmode="decimal" class="block w-full" v-model="form.amount" /></FormField>
                        <FormField for="renewal_notice_days" :label="t('contracts.notice_days')" :error="form.errors.renewal_notice_days"><TextInput id="renewal_notice_days" type="number" min="0" max="365" inputmode="numeric" class="block w-full" v-model="form.renewal_notice_days" required /></FormField>
                        <FormField for="notes" :label="t('contracts.notes')" :error="form.errors.notes" class="sm:col-span-2"><textarea id="notes" rows="3" v-model="form.notes" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="route('tenant.contracts.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>

        <SuppliersModal :show="suppliersOpen" :suppliers="suppliers" @close="suppliersOpen = false" @added="(id) => id && (form.supplier_id = id)" />
    </AuthenticatedLayout>
</template>
