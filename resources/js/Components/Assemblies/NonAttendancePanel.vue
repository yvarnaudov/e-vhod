<script setup>
import DateInput from '@/Components/DateInput.vue';
import { ask } from '@/confirm';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

// Voting without attending (ЗУЕС чл. 17а): the assembly decides it at the meeting for the points marked for it; the people who could not come hand in a
// signed declaration within 7 days (on paper, or with a qualified e-signature) and the manager records them here.
const props = defineProps({ assembly: Object, items: Array, units: Array, declarations: Array, choices: Array, forms: Array, canManage: Boolean, today: String });

const marked = computed(() => props.items.filter((i) => i.non_attendance));
const absent = computed(() => props.units.filter((u) => !u.present));
const declared = computed(() => new Set(props.declarations.map((d) => d.unit_id)));

const blank = () => ({ unit_id: '', signer_name: '', form: props.forms[0].value, document_ref: '', received_on: props.today, choices: Object.fromEntries(marked.value.map((i) => [i.id, ''])) });
const form = useForm(blank());

const post = (name) => router.post(route(name, { assembly: props.assembly.id }), {}, { preserveScroll: true });
const save = () => form.transform((d) => ({ ...d, choices: Object.fromEntries(Object.entries(d.choices).filter(([, c]) => c)) }))
    .post(route('tenant.assemblies.declarations.store', { assembly: props.assembly.id }), { preserveScroll: true, onSuccess: () => form.defaults(blank()).reset() });
const edit = (d) => { form.unit_id = d.unit_id; form.signer_name = d.signer_name; form.form = d.form; form.document_ref = d.document_ref; form.received_on = d.received_on; form.choices = { ...Object.fromEntries(marked.value.map((i) => [i.id, ''])), ...d.choices }; };
const remove = (d) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.assemblies.declarations.destroy', { declaration: d.id }), { preserveScroll: true }));
const choiceLabel = (v) => props.choices.find((c) => c.value === v)?.label ?? '—';

const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
</script>

<template>
    <Panel v-if="marked.length" :title="t('assemblies.na_title')">
        <p class="text-sm text-ink-2">{{ t('assemblies.na_hint') }}</p>
        <ul class="mt-2 list-disc ps-5 text-sm text-ink"><li v-for="i in marked" :key="i.id">{{ i.position }}. {{ i.title }}</li></ul>

        <div v-if="!assembly.non_attendance_voting" class="mt-3">
            <PrimaryButton v-if="canManage" type="button" class="w-full sm:w-auto" @click="post('tenant.assemblies.non-attendance')">{{ t('assemblies.na_allow', { until: fdate(assembly.non_attendance_window_ends) }) }}</PrimaryButton>
        </div>

        <template v-else>
            <p class="mt-3 text-sm font-medium" :class="assembly.accepts_declarations ? 'text-warn-ink' : 'text-ink-2'">
                {{ assembly.accepts_declarations ? t('assemblies.na_open', { until: fdate(assembly.non_attendance_ends_on) }) : t('assemblies.na_over', { until: fdate(assembly.non_attendance_ends_on) }) }}
            </p>
            <div v-if="canManage && !assembly.meeting_ended" class="mt-2">
                <SecondaryButton type="button" @click="post('tenant.assemblies.end-meeting')">{{ t('assemblies.na_end_meeting') }}</SecondaryButton>
                <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('assemblies.na_end_hint') }}</p>
            </div>
            <p v-else-if="assembly.meeting_ended" class="mt-1 text-sm text-ink-2">{{ t('assemblies.meeting_over') }}</p>

            <ul v-if="declarations.length" class="mt-4 divide-y divide-rule border-t border-rule text-sm">
                <li v-for="d in declarations" :key="d.id" class="flex flex-col gap-1 py-3 sm:flex-row sm:items-center sm:gap-4">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-ink">{{ d.unit }} <span class="figure font-normal text-ink-2">{{ Number(d.ideal_parts).toFixed(2) }}</span> — {{ d.signer_name }}</p>
                        <p class="text-ink-2">{{ d.form_label }} · {{ d.document_ref }} · {{ fdate(d.received_on) }}</p>
                        <p class="text-ink-2"><span v-for="i in marked" :key="i.id" class="me-3">{{ i.position }}: {{ choiceLabel(d.choices[i.id]) }}</span></p>
                    </div>
                    <div v-if="canManage && assembly.accepts_declarations" class="flex gap-1">
                        <RowAction @click="edit(d)">{{ t('common.edit') }}</RowAction>
                        <RowAction tone="neutral" @click="remove(d)">{{ t('units.remove') }}</RowAction>
                    </div>
                </li>
            </ul>
            <p v-else class="mt-3 text-sm text-ink-2">{{ t('assemblies.na_none') }}</p>

            <form v-if="canManage && assembly.accepts_declarations" class="mt-4 grid gap-3 border-t border-rule pt-4 sm:grid-cols-6" @submit.prevent="save">
                <h3 class="text-sm font-semibold text-ink sm:col-span-6">{{ t('assemblies.na_record') }}</h3>
                <FormField for="na-unit" :label="t('assemblies.unit')" :error="form.errors.unit_id" class="sm:col-span-2">
                    <select id="na-unit" v-model="form.unit_id" required :class="field"><option value="">{{ t('assemblies.choose') }}</option><option v-for="u in absent" :key="u.id" :value="u.id">{{ u.label }}{{ declared.has(u.id) ? ' ✓' : '' }}</option></select>
                </FormField>
                <FormField for="na-signer" :label="t('assemblies.na_signer')" :error="form.errors.signer_name" class="sm:col-span-4"><input id="na-signer" v-model="form.signer_name" required :class="field" /></FormField>
                <FormField for="na-form" :label="t('assemblies.na_form')" :error="form.errors.form" class="sm:col-span-3">
                    <select id="na-form" v-model="form.form" :class="field"><option v-for="f in forms" :key="f.value" :value="f.value">{{ f.label }}</option></select>
                </FormField>
                <FormField for="na-doc" :label="t('assemblies.na_document')" :error="form.errors.document_ref" class="sm:col-span-2"><input id="na-doc" v-model="form.document_ref" required :class="field" /></FormField>
                <FormField for="na-received" :label="t('assemblies.na_received')" :error="form.errors.received_on" class="sm:col-span-1"><DateInput id="na-received" v-model="form.received_on" required :max="today" :class="field" /></FormField>
                <p v-if="form.form === 'electronic'" class="text-[0.8125rem] text-ink-2 sm:col-span-6">{{ t('assemblies.na_electronic_hint') }}</p>
                <div v-for="i in marked" :key="i.id" class="sm:col-span-3">
                    <label :for="`na-c-${i.id}`" class="mb-1 block text-sm text-ink-2">{{ i.position }}. {{ i.title }}</label>
                    <select :id="`na-c-${i.id}`" v-model="form.choices[i.id]" :class="field"><option value="">{{ t('assemblies.choose') }}</option><option v-for="c in choices" :key="c.value" :value="c.value">{{ c.label }}</option></select>
                </div>
                <div class="sm:col-span-6"><InputError :message="form.errors.choices || form.errors.declaration" /></div>
                <div class="sm:col-span-6"><PrimaryButton :disabled="form.processing" class="w-full sm:w-auto">{{ t('assemblies.na_save') }}</PrimaryButton></div>
            </form>
        </template>
    </Panel>
</template>
