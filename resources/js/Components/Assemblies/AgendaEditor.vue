<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputError from '@/Components/InputError.vue';
import Panel from '@/Components/Panel.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ assemblyId: String, items: Array, decisionTypes: Array, schedules: Array, persons: { type: Array, default: () => [] } });

const rows = ref(props.items.map((i) => ({ id: i.id, title: i.title, description: i.description ?? '', decision_type: i.decision_type, proposal_text: i.proposal_text ?? '', related_fee_schedule_id: i.related_fee_schedule_id ?? '', affected_person_id: i.affected_person_id ?? '', also_by_objects: !!i.also_by_objects, non_attendance: !!i.non_attendance })));
const processing = ref(false);
const errors = () => usePage().props.errors;

const add = () => rows.value.push({ id: null, title: '', description: '', decision_type: 'majority_of_present', proposal_text: '', related_fee_schedule_id: '', affected_person_id: '', also_by_objects: false, non_attendance: false });
const remove = (i) => rows.value.splice(i, 1);
const move = (i, d) => {
    const j = i + d;
    if (j < 0 || j >= rows.value.length) return;
    [rows.value[i], rows.value[j]] = [rows.value[j], rows.value[i]];
};

const save = () => {
    processing.value = true;
    router.put(
        route('tenant.assemblies.agenda', { assembly: props.assemblyId }),
        { items: rows.value.map((r) => ({ ...r, related_fee_schedule_id: r.related_fee_schedule_id || null, non_attendance: !!r.non_attendance, affected_person_id: r.decision_type === 'removal_from_building' ? (r.affected_person_id || null) : null })) },
        { preserveScroll: true, onFinish: () => (processing.value = false) },
    );
};

// Mobile first: one column on a phone, two from `sm:`; the order buttons are real 44px targets.
const field = 'block w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted';
const select = 'block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
const iconBtn = 'inline-flex size-11 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule disabled:opacity-40 sm:size-9';
</script>

<template>
    <Panel :title="t('assemblies.agenda')">
        <ol class="space-y-4">
            <li v-for="(row, i) in rows" :key="row.id ?? `new-${i}`" class="rounded-md border border-rule p-3 sm:p-4">
                <div class="flex items-center justify-between gap-2">
                    <span class="figure text-sm font-semibold text-ink-2">{{ i + 1 }}</span>
                    <span class="flex">
                        <button type="button" :class="iconBtn" :disabled="i === 0" :aria-label="t('assemblies.move_up')" @click="move(i, -1)"><svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l5-5 5 5" /></svg></button>
                        <button type="button" :class="iconBtn" :disabled="i === rows.length - 1" :aria-label="t('assemblies.move_down')" @click="move(i, 1)"><svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg></button>
                        <button type="button" :class="[iconBtn, 'hover:!bg-error-tint hover:!text-error']" :aria-label="t('assemblies.remove_item')" @click="remove(i)"><svg class="size-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" /></svg></button>
                    </span>
                </div>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label :for="`ag-title-${i}`" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.item_title') }}</label>
                        <input :id="`ag-title-${i}`" v-model="row.title" :class="[field, 'h-11 sm:h-10']" />
                        <InputError :message="errors()[`items.${i}.title`]" />
                    </div>
                    <div class="sm:col-span-2"><label :for="`ag-desc-${i}`" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.item_description') }}</label><textarea :id="`ag-desc-${i}`" v-model="row.description" rows="2" :class="field" /></div>
                    <div class="sm:col-span-2"><label :for="`ag-prop-${i}`" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.item_proposal') }}</label><textarea :id="`ag-prop-${i}`" v-model="row.proposal_text" rows="2" :class="field" /></div>
                    <div>
                        <label :for="`ag-rule-${i}`" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.item_rule') }}</label>
                        <select :id="`ag-rule-${i}`" v-model="row.decision_type" :class="select"><option v-for="d in decisionTypes" :key="d.value" :value="d.value">{{ d.label }}</option></select>
                    </div>
                    <div v-if="row.decision_type === 'removal_from_building'" class="sm:col-span-2">
                        <label :for="`ag-person-${i}`" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.item_affected_person') }}</label>
                        <select :id="`ag-person-${i}`" v-model="row.affected_person_id" :class="select"><option value="">{{ t('assemblies.choose') }}</option><option v-for="p in persons" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                        <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('assemblies.item_affected_hint') }}</p>
                        <InputError :message="errors()[`items.${i}.affected_person_id`]" />
                    </div>
                    <div v-if="['three_quarters_of_all', 'fifty_one_of_all', 'majority_of_all'].includes(row.decision_type)" class="sm:col-span-2">
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink-2"><input v-model="row.non_attendance" type="checkbox" class="size-5 rounded" />{{ t('assemblies.item_non_attendance') }}</label>
                        <p v-if="row.non_attendance" class="text-[0.8125rem] text-ink-2">{{ t('assemblies.item_non_attendance_hint') }}</p>
                        <InputError :message="errors()[`items.${i}.non_attendance`] || errors()[`items.${i}.proposal_text`]" />
                    </div>
                    <label v-if="row.decision_type !== 'informational'" class="flex min-h-11 items-center gap-3 text-sm text-ink-2 sm:col-span-2"><input v-model="row.also_by_objects" type="checkbox" class="size-5 rounded" />{{ t('assemblies.also_by_objects') }}</label>
                    <div v-if="schedules.length">
                        <label :for="`ag-fee-${i}`" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.item_fee') }}</label>
                        <select :id="`ag-fee-${i}`" v-model="row.related_fee_schedule_id" :class="select"><option value="">{{ t('assemblies.item_none') }}</option><option v-for="s in schedules" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                    </div>
                </div>
            </li>
        </ol>

        <InputError class="mt-2" :message="errors().assembly" />
        <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
            <SecondaryButton type="button" @click="add">{{ t('assemblies.agenda_add') }}</SecondaryButton>
            <PrimaryButton type="button" :disabled="processing" @click="save">{{ t('assemblies.agenda_save') }}</PrimaryButton>
        </div>
    </Panel>
</template>
