<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ organization: Object });

const fields = ['name', 'legal_name', 'eik', 'vat_number', 'address', 'city', 'phone', 'email'];
const form = useForm({ ...Object.fromEntries(fields.map((f) => [f, props.organization[f] ?? ''])), is_professional_manager: props.organization.is_professional_manager ?? false, manager_register_number: props.organization.manager_register_number ?? '', manager_register_valid_to: props.organization.manager_register_valid_to ?? '', manager_insurance_valid_to: props.organization.manager_insurance_valid_to ?? '', expense_approval_threshold: props.organization.expense_approval_threshold ?? '', bank_auto_confirm_high: props.organization.bank_auto_confirm_high ?? false, portal_show_funds: props.organization.portal_show_funds ?? true, portal_assembly: props.organization.portal_assembly ?? true, assembly: { ...props.organization.assembly }, reminders: { ...props.organization.reminders }, audit_retention_months: props.organization.audit_retention_months ?? '', two_factor: props.organization.two_factor ?? 'off' });
useLeaveGuard(form);

const submit = () => form.put(route('tenant.settings.update'));

const num = 'block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
</script>

<template>
    <Head :title="t('settings.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('settings.title') }}</PageHeader></template>

        <form novalidate class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8" @submit.prevent="submit">
            <Panel>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField v-for="field in fields" :key="field" :for="field" :label="t(`settings.${field}`)" :error="form.errors[field]" :hint="field === 'eik' ? t('settings.eik_hint') : null" :class="field === 'name' || field === 'address' ? 'sm:col-span-2' : ''">
                        <TextInput :id="field" :type="field === 'email' ? 'email' : field === 'phone' ? 'tel' : 'text'" class="block w-full" v-model="form[field]" :required="field === 'name'" />
                    </FormField>
                    <FormField for="currency" :label="t('settings.currency')"><TextInput id="currency" class="block w-full" :model-value="organization.currency" disabled /></FormField>
                </div>
            </Panel>

            <Panel :title="t('settings.manager_title')">
                <p class="mb-4 text-sm text-ink-2">{{ t('settings.manager_hint') }}</p>
                <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.is_professional_manager" type="checkbox" class="size-5 rounded" />{{ t('settings.is_professional_manager') }}</label>
                <div v-if="form.is_professional_manager" class="mt-3 grid gap-4 sm:grid-cols-2">
                    <FormField for="manager-number" :label="t('settings.manager_register_number')" :error="form.errors.manager_register_number" :hint="t('settings.manager_register_number_hint')" class="sm:col-span-2"><TextInput id="manager-number" class="block w-full sm:w-72" v-model="form.manager_register_number" /></FormField>
                    <FormField for="manager-valid-to" :label="t('settings.manager_register_valid_to')" :error="form.errors.manager_register_valid_to"><DateInput id="manager-valid-to" class="block w-full sm:w-56" v-model="form.manager_register_valid_to" /></FormField>
                    <FormField for="manager-insurance" :label="t('settings.manager_insurance_valid_to')" :error="form.errors.manager_insurance_valid_to" :hint="t('settings.manager_insurance_hint')"><DateInput id="manager-insurance" class="block w-full sm:w-56" v-model="form.manager_insurance_valid_to" /></FormField>
                </div>
            </Panel>

            <Panel>
                <div class="space-y-4">
                    <FormField for="threshold" :label="t('settings.threshold')" :error="form.errors.expense_approval_threshold" :hint="t('settings.threshold_hint')"><TextInput id="threshold" inputmode="decimal" class="block w-full sm:w-48" v-model="form.expense_approval_threshold" /></FormField>
                    <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.bank_auto_confirm_high" type="checkbox" class="size-5 rounded" />{{ t('settings.bank_auto_confirm') }}</label>
                    <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.portal_show_funds" type="checkbox" class="size-5 rounded" />{{ t('settings.portal_show_funds') }}</label>
                    <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.portal_assembly" type="checkbox" class="size-5 rounded" />{{ t('settings.portal_assembly') }}</label>
                    <FormField for="retention" :label="t('settings.audit_retention')" :error="form.errors.audit_retention_months" :hint="t('settings.audit_retention_hint')"><input id="retention" v-model="form.audit_retention_months" type="number" min="12" max="120" inputmode="numeric" :class="[num, 'sm:w-40']" /></FormField>
                </div>
            </Panel>

            <Panel :title="t('settings.security_title')">
                <FormField for="two-factor" :label="t('settings.two_factor')" :error="form.errors.two_factor" :hint="t('settings.two_factor_hint')">
                    <SelectInput id="two-factor" v-model="form.two_factor" class="block w-full sm:w-96">
                        <option v-for="option in ['off', 'staff', 'all']" :key="option" :value="option">{{ t(`settings.two_factor_${option}`) }}</option>
                    </SelectInput>
                </FormField>
            </Panel>

            <Panel :title="t('settings.reminders_title')">
                <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.reminders.enabled" type="checkbox" class="size-5 rounded" />{{ t('settings.reminders_enabled') }}</label>
                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <FormField for="rem-after" :label="t('settings.reminders_after')" :error="form.errors['reminders.after_days']"><input id="rem-after" v-model="form.reminders.after_days" type="number" min="1" max="90" inputmode="numeric" :class="num" /></FormField>
                    <FormField for="rem-repeat" :label="t('settings.reminders_repeat')" :error="form.errors['reminders.repeat_days']"><input id="rem-repeat" v-model="form.reminders.repeat_days" type="number" min="1" max="90" inputmode="numeric" :class="num" /></FormField>
                </div>
            </Panel>

            <Panel :title="t('settings.assembly_title')">
                <p class="mb-4 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink">{{ t('settings.assembly_hint') }}</p>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField for="as-quorum" :label="t('settings.assembly_quorum')" :error="form.errors['assembly.quorum_pct']"><input id="as-quorum" v-model="form.assembly.quorum_pct" type="number" step="0.01" min="1" max="100" inputmode="decimal" :class="num" /></FormField>
                    <FormField for="as-majority" :label="t('settings.assembly_majority')" :error="form.errors['assembly.majority_pct']"><input id="as-majority" v-model="form.assembly.majority_pct" type="number" step="0.01" min="1" max="100" inputmode="decimal" :class="num" /></FormField>
                    <FormField for="as-notice" :label="t('settings.assembly_notice')" :error="form.errors['assembly.notice_days']"><input id="as-notice" v-model="form.assembly.notice_days" type="number" min="0" max="90" inputmode="numeric" :class="num" /></FormField>
                    <FormField for="as-delay" :label="t('settings.assembly_repeat_delay')" :error="form.errors['assembly.repeat_delay_minutes']"><input id="as-delay" v-model="form.assembly.repeat_delay_minutes" type="number" min="0" max="1440" inputmode="numeric" :class="num" /></FormField>
                    <FormField for="as-repeat-quorum" :label="t('settings.assembly_repeat_quorum')" :error="form.errors['assembly.repeat_quorum_pct']"><input id="as-repeat-quorum" v-model="form.assembly.repeat_quorum_pct" type="number" step="0.01" min="0" max="100" inputmode="decimal" :class="num" /></FormField>
                    <FormField for="as-dominant" :label="t('settings.assembly_dominant_quorum')" :error="form.errors['assembly.dominant_quorum_pct']"><input id="as-dominant" v-model="form.assembly.dominant_quorum_pct" type="number" step="0.01" min="1" max="100" inputmode="decimal" :class="num" /></FormField>
                    <FormField for="as-rest-days" :label="t('settings.assembly_rest_days')" :error="form.errors['assembly.extra_rest_days']" :hint="t('settings.assembly_rest_days_hint')" class="sm:col-span-2"><textarea id="as-rest-days" v-model="form.assembly.extra_rest_days" rows="3" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                </div>
            </Panel>

            <FormActions><PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton></FormActions>
        </form>
    </AuthenticatedLayout>
</template>
