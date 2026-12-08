<script setup>
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import TextInput from '@/Components/TextInput.vue';
import { ask } from '@/confirm';
import { Head, router, useForm } from '@inertiajs/vue3';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ person: Object, can: { type: Object, default: () => ({}) } });

const form = useForm({
    name: props.person?.name ?? '',
    phone: props.person?.phone ?? '',
    email: props.person?.email ?? '',
    address: props.person?.address ?? '',
    notes: props.person?.notes ?? '',
    consent: props.person?.consent ?? false,
});
useLeaveGuard(form);

const title = props.person ? t('persons.edit') : t('persons.add');
const submit = () => (props.person ? form.put(route('tenant.persons.update', { person: props.person.id })) : form.post(route('tenant.persons.store')));

// The rare and irreversible ones, here rather than on every row of the list.
const anonymise = () => ask(t('persons.anonymise_confirm'), { danger: true, confirmLabel: t('persons.anonymise') }).then((ok) => ok && router.post(route('tenant.persons.anonymise', { person: props.person.id })));
const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.persons.destroy', { person: props.person.id })));
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.persons.index')" :back-label="t('persons.title')">
                {{ title }}
                <template v-if="person" #actions>
                    <template v-if="can.privacy">
                        <a :href="route('tenant.persons.export', { person: person.id })" class="inline-flex min-h-11 items-center justify-center rounded-md border border-rule-2 bg-paper-2 px-4 text-sm font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule sm:min-h-10">{{ t('persons.export') }}</a>
                        <SecondaryButton @click="anonymise">{{ t('persons.anonymise') }}</SecondaryButton>
                    </template>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4">
                        <FormField v-for="field in ['name', 'phone', 'email', 'address']" :key="field" :for="field" :label="t(`persons.${field}`)" :error="form.errors[field]" :hint="['name', 'address'].includes(field) ? t(`persons.${field}_hint`) : undefined">
                            <TextInput :id="field" :type="field === 'email' ? 'email' : field === 'phone' ? 'tel' : 'text'" class="block w-full" v-model="form[field]" :required="field === 'name'" />
                        </FormField>
                        <FormField for="notes" :label="t('persons.notes')" :error="form.errors.notes">
                            <textarea id="notes" rows="3" v-model="form.notes" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                        </FormField>
                        <div class="rounded-md bg-paper-3 p-3">
                            <label class="flex min-h-11 items-start gap-3 text-sm text-ink">
                                <input type="checkbox" v-model="form.consent" class="mt-0.5 size-5 shrink-0 rounded" />
                                <span>{{ t('persons.consent') }}<span v-if="person?.consent_at" class="text-ink-2"> ({{ t('persons.consent_since', { date: fdate(person.consent_at) }) }})</span></span>
                            </label>
                            <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('persons.consent_hint') }} <a :href="route('privacy')" target="_blank" rel="noopener" class="font-medium text-link hover:underline">{{ t('persons.privacy_notice') }}</a></p>
                        </div>
                    </div>
                </Panel>

                <FormActions>
                    <SecondaryLink :href="route('tenant.persons.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
