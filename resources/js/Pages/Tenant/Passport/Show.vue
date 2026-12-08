<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { fdate, money } from '@/money';
import { t } from '@/i18n';

// The technical passport (ЗУЕС чл. 52–53): who made it and when, the decision of the assembly on its measures (within 3 months of its issue), the measures
// with their deadlines — paid from the fund «Ремонт и обновяване» (чл. 50, ал. 4, т. 2).
const props = defineProps({ building: Object, passport: Object, measures: Array, open_cost: String, open_cost_unknown: Number, repair_fund: Object, documents: Array, expenses: Array, currency: String, can: Object });

const form = useForm({ issued_on: props.passport?.issued_on ?? '', issued_by: props.passport?.issued_by ?? '', number: props.passport?.number ?? '', decision_ref: props.passport?.decision_ref ?? '', notes: props.passport?.notes ?? '' });
const save = () => form.put(route('tenant.passport.update', { building: props.building.id }), { preserveScroll: true });

const blank = () => ({ description: '', deadline: '', cost: '', status: 'open', done_on: '', expense_id: '', notes: '' });
const measure = useForm(blank());
useLeaveGuard(form, measure);
const editing = ref(null);
const saveMeasure = () => {
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null; measure.defaults(blank()).reset(); } };
    editing.value ? measure.put(route('tenant.passport.measures.update', { measure: editing.value }), options) : measure.post(route('tenant.passport.measures.store', { building: props.building.id }), options);
};
const edit = (m) => { editing.value = m.id; Object.assign(measure, { description: m.description, deadline: m.deadline ?? '', cost: m.cost ?? '', status: m.status, done_on: m.done_on ?? '', expense_id: m.expense_id ?? '', notes: m.notes ?? '' }); };
const cancel = () => { editing.value = null; measure.defaults(blank()).reset(); measure.clearErrors(); };
const remove = (m) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.passport.measures.destroy', { measure: m.id }), { preserveScroll: true }));
const markDone = (m) => router.put(route('tenant.passport.measures.update', { measure: m.id }), { description: m.description, deadline: m.deadline, cost: m.cost, status: 'done', done_on: '', expense_id: m.expense_id, notes: m.notes }, { preserveScroll: true });

const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
</script>

<template>
    <Head :title="t('passport.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('passport.title') }}<template #meta><span>{{ building.name }}</span></template></PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p class="text-sm text-ink-2">{{ t('passport.intro') }}</p>

            <p v-if="passport?.decision_state" class="rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">
                {{ passport.decision_state === 'overdue' ? t('passport.decision_overdue', { date: fdate(passport.decision_due) }) : t('passport.decision_due', { date: fdate(passport.decision_due) }) }}
            </p>

            <Panel :title="t('passport.data')">
                <form novalidate class="grid gap-3 sm:grid-cols-6" @submit.prevent="save">
                    <FormField for="pp-on" :label="t('passport.issued_on')" :error="form.errors.issued_on" class="sm:col-span-2"><DateInput id="pp-on" v-model="form.issued_on" :disabled="!can.manage" :class="field" /></FormField>
                    <FormField for="pp-by" :label="t('passport.issued_by')" :error="form.errors.issued_by" class="sm:col-span-2"><input id="pp-by" v-model="form.issued_by" :disabled="!can.manage" :class="field" /></FormField>
                    <FormField for="pp-no" :label="t('passport.number')" :error="form.errors.number" class="sm:col-span-2"><input id="pp-no" v-model="form.number" :disabled="!can.manage" :class="field" /></FormField>
                    <FormField for="pp-decision" :label="t('passport.decision_ref')" :error="form.errors.decision_ref" :hint="t('passport.decision_hint')" class="sm:col-span-6"><input id="pp-decision" v-model="form.decision_ref" :disabled="!can.manage" :class="field" /></FormField>
                    <FormField for="pp-notes" :label="t('passport.notes')" :error="form.errors.notes" class="sm:col-span-6"><textarea id="pp-notes" v-model="form.notes" rows="2" :disabled="!can.manage" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                    <div v-if="can.manage" class="sm:col-span-6"><PrimaryButton :disabled="form.processing" class="w-full sm:w-auto">{{ t('common.save') }}</PrimaryButton></div>
                </form>
            </Panel>

            <Panel :title="t('passport.file')">
                <template v-if="passport && can.documents" #actions><SecondaryLink :href="route('tenant.documents.create', { target_type: 'passport', target_id: passport.id })">{{ t('documents.add') }}</SecondaryLink></template>
                <p v-if="!passport" class="text-sm text-ink-2">{{ t('passport.save_first') }}</p>
                <p v-else-if="!documents.length" class="text-sm text-ink-2">{{ t('common.empty') }}</p>
                <ul v-else class="-my-2 divide-y divide-rule text-sm">
                    <li v-for="d in documents" :key="d.id" class="py-3"><a :href="route('tenant.documents.download', { document: d.id })" class="break-words font-medium text-link hover:underline">{{ d.name }}</a><span class="ms-2 text-ink-2">{{ d.size }} · {{ d.created_at }}</span></li>
                </ul>
            </Panel>

            <Panel :title="t('passport.measures')" flush>
                <p class="px-4 pb-2 text-sm text-ink-2 sm:px-6">{{ t('passport.measures_hint') }}</p>
                <p class="px-4 pb-3 text-sm text-ink sm:px-6">
                    {{ t('passport.open_cost', { amount: money(open_cost, currency) }) }}<span v-if="open_cost_unknown" class="text-ink-2"> {{ t('passport.cost_unknown', { count: open_cost_unknown }) }}</span>
                    <template v-if="repair_fund"> · {{ t('passport.repair_fund', { amount: money(repair_fund.balance, currency) }) }} <a :href="route('tenant.funds.show', { fund: repair_fund.id })" class="text-link hover:underline">{{ t('passport.to_fund') }}</a></template>
                </p>

                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-if="!measures.length" class="px-4 py-4 text-sm text-ink-2 sm:px-6">{{ t('passport.no_measures') }}</li>
                    <li v-for="m in measures" :key="m.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-start sm:gap-4 sm:px-6" :class="{ 'opacity-60': m.status === 'done' }">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-ink">{{ m.description }}</p>
                            <p class="flex flex-wrap gap-x-4 gap-y-0.5 text-sm text-ink-2">
                                <span v-if="m.deadline" class="figure" :class="m.overdue ? 'font-medium text-error' : ''">{{ t('passport.deadline') }} {{ fdate(m.deadline) }}</span>
                                <span v-if="m.cost" class="figure">{{ money(m.cost, currency) }}</span>
                                <span v-if="m.status === 'done'" class="text-success-ink">{{ t('passport.done_on', { date: fdate(m.done_on) }) }}</span>
                                <span v-if="m.expense">{{ t('passport.expense') }}: {{ m.expense }}</span>
                            </p>
                        </div>
                        <div v-if="can.manage" class="flex flex-wrap gap-1">
                            <RowAction v-if="m.status === 'open'" @click="markDone(m)">{{ t('passport.mark_done') }}</RowAction>
                            <RowAction @click="edit(m)">{{ t('common.edit') }}</RowAction>
                            <RowAction tone="error" @click="remove(m)">{{ t('units.remove') }}</RowAction>
                        </div>
                    </li>
                </ul>

                <form novalidate v-if="can.manage" class="grid gap-3 border-t border-rule px-4 py-4 sm:grid-cols-6 sm:px-6" @submit.prevent="saveMeasure">
                    <h3 class="text-sm font-semibold text-ink sm:col-span-6">{{ editing ? t('passport.edit_measure') : t('passport.add_measure') }}</h3>
                    <FormField for="ms-desc" :label="t('passport.description')" :error="measure.errors.description" class="sm:col-span-6"><textarea id="ms-desc" v-model="measure.description" rows="2" required class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                    <FormField for="ms-deadline" :label="t('passport.deadline')" :error="measure.errors.deadline" class="sm:col-span-2"><DateInput id="ms-deadline" v-model="measure.deadline" :class="field" /></FormField>
                    <FormField for="ms-cost" :label="t('passport.cost')" :error="measure.errors.cost" class="sm:col-span-2"><input id="ms-cost" v-model="measure.cost" inputmode="decimal" :class="field" /></FormField>
                    <FormField for="ms-status" :label="t('passport.status')" class="sm:col-span-2">
                        <select id="ms-status" v-model="measure.status" :class="field"><option value="open">{{ t('passport.status_open') }}</option><option value="done">{{ t('passport.status_done') }}</option></select>
                    </FormField>
                    <FormField v-if="measure.status === 'done'" for="ms-done" :label="t('passport.done_date')" :error="measure.errors.done_on" class="sm:col-span-2"><DateInput id="ms-done" v-model="measure.done_on" :class="field" /></FormField>
                    <FormField for="ms-exp" :label="t('passport.expense')" :error="measure.errors.expense_id" class="sm:col-span-4">
                        <select id="ms-exp" v-model="measure.expense_id" :class="field"><option value="">{{ t('passport.no_expense') }}</option><option v-for="e in expenses" :key="e.id" :value="e.id">{{ e.label }}</option></select>
                    </FormField>
                    <div class="flex flex-col gap-3 sm:col-span-6 sm:flex-row">
                        <PrimaryButton :disabled="measure.processing" class="w-full sm:w-auto">{{ t('common.save') }}</PrimaryButton>
                        <button v-if="editing" type="button" class="inline-flex min-h-11 items-center justify-center rounded-md px-4 text-sm font-medium text-ink-2 hover:bg-paper-3 sm:min-h-10" @click="cancel">{{ t('common.cancel') }}</button>
                    </div>
                    <InputError :message="measure.errors.expense_id" />
                </form>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
