<script setup>
import DateInput from '@/Components/DateInput.vue';
import { nextTick, ref } from 'vue';
import InputError from '@/Components/InputError.vue';
import SelectInput from '@/Components/SelectInput.vue';
import { t } from '@/i18n';
import { addButton, field, newKey, removeButton } from '@/drafts';

// The officers of one building (chairman, cashier…): who holds the post and for how long. A saved row is read as a line (name, post, term) and
// opens its fields only when asked to; a new row, and one the server sent back with an error, are open. A new row names a person already in the
// system or a new one. Adding, editing or removing a row changes the draft only; the modal's "Save" writes it.
const props = defineProps({ form: { type: Object, required: true }, details: { type: Object, default: null }, failed: Boolean });
defineEmits(['retry']);

const editing = ref({});
const rowKey = (o) => o.id ?? o.key;
const hasError = (i) => Object.keys(props.form.errors).some((k) => k.startsWith(`officers.${i}.`));
const isOpen = (o, i) => !!editing.value[rowKey(o)] || hasError(i);
const open = (o, i) => {
    editing.value = { ...editing.value, [rowKey(o)]: true };
    nextTick(() => document.getElementById(o.id ? `of-position-${i}` : `of-person-${i}`)?.focus());
};
const close = (o) => {
    editing.value = { ...editing.value, [rowKey(o)]: false };
};

const add = () => {
    const row = { key: newKey(), id: null, person_id: '', new_person_name: '', position: props.details?.positions?.[0]?.value ?? '', valid_from: '', valid_to: '' };
    props.form.officers.push(row);
    open(row, props.form.officers.length - 1);
};
const remove = (i) => props.form.officers.splice(i, 1);
const error = (i, key) => props.form.errors[`officers.${i}.${key}`];

// What a row says when it is read: the person (a saved one by name, a new row by what was picked or typed), the post and the term, as dates are written here.
const nameOf = (o) => o.person_name ?? props.details?.persons?.find((p) => p.id === o.person_id)?.name ?? (o.new_person_name || t('buildings.officer_unnamed'));
const positionOf = (o) => props.details?.positions?.find((p) => p.value === o.position)?.label ?? '';
const day = (iso) => iso.split('-').reverse().join('.');
const term = (o) => (o.valid_from && o.valid_to ? t('buildings.officer_term_between', { from: day(o.valid_from), to: day(o.valid_to) }) : o.valid_from ? t('buildings.officer_term_from', { from: day(o.valid_from) }) : o.valid_to ? t('buildings.officer_term_to', { to: day(o.valid_to) }) : t('buildings.officer_term_open'));

const iconButton = 'inline-flex size-11 shrink-0 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule sm:size-10';
const label = 'mb-1 block text-[0.8125rem] font-medium text-ink-2';
</script>

<template>
    <div>
        <div v-if="failed" class="rounded-md bg-paper-3 px-3 py-4 text-sm text-ink-2">
            {{ t('buildings.loading_failed') }}
            <button type="button" class="ms-1 font-medium text-link hover:underline" @click="$emit('retry')">{{ t('common.retry') }}</button>
        </div>

        <ul v-else-if="form.officers === null" class="space-y-2" aria-hidden="true">
            <li v-for="n in 3" :key="n" class="h-20 animate-pulse rounded-md bg-paper-3 motion-reduce:animate-none"></li>
        </ul>

        <template v-else>
            <ul v-if="form.officers.length" class="divide-y divide-rule rounded-md border border-rule">
                <li v-for="(o, i) in form.officers" :key="o.id ?? o.key">
                    <!-- Read: who holds the post, and for how long. -->
                    <div v-if="!isOpen(o, i)" class="flex items-center gap-2 px-3 py-2.5">
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium text-ink">{{ nameOf(o) }}</p>
                            <p class="text-[0.8125rem] text-ink-2">{{ positionOf(o) }} · {{ term(o) }}</p>
                        </div>
                        <button type="button" :class="iconButton" :aria-label="`${t('building_show.edit_entrance')}: ${nameOf(o)}`" @click="open(o, i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4" /></svg>
                        </button>
                        <button type="button" :class="removeButton" :aria-label="`${t('drafts.remove_row')}: ${nameOf(o)}`" @click="remove(i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                        </button>
                    </div>

                    <!-- Edit: the fields, for a new officer, one being changed, or one the server sent back. -->
                    <div v-else class="grid gap-3 bg-paper-2 px-3 py-3 sm:grid-cols-6">
                        <div class="flex items-start gap-3 sm:col-span-6">
                            <p v-if="o.id" class="min-h-11 min-w-0 flex-1 pt-2.5 font-medium text-ink sm:min-h-10 sm:pt-2">{{ o.person_name }}</p>
                            <div v-else class="grid min-w-0 flex-1 gap-3 sm:grid-cols-2">
                                <div>
                                    <label :for="`of-person-${i}`" :class="label">{{ t('buildings.officer_existing') }}</label>
                                    <SelectInput :id="`of-person-${i}`" v-model="o.person_id" @update:model-value="(v) => v && (o.new_person_name = '')">
                                        <option value="">{{ t('common.choose') }}</option>
                                        <option v-for="p in details?.persons ?? []" :key="p.id" :value="p.id">{{ p.name }}</option>
                                    </SelectInput>
                                    <InputError class="mt-1" :message="error(i, 'person_id')" />
                                </div>
                                <div>
                                    <label :for="`of-new-${i}`" :class="label">{{ t('buildings.new_officer') }}</label>
                                    <input :id="`of-new-${i}`" v-model="o.new_person_name" :class="field" @input="o.new_person_name && (o.person_id = '')" />
                                    <InputError class="mt-1" :message="error(i, 'new_person_name')" />
                                </div>
                            </div>
                            <button type="button" :class="['min-h-11 shrink-0 rounded-md px-2 text-sm font-medium text-link hover:bg-paper-3 sm:min-h-10', o.id ? '' : 'mt-6']" @click="close(o)">{{ t('building_show.entrance_done') }}</button>
                            <button type="button" :class="[removeButton, o.id ? '' : 'mt-6']" :aria-label="`${t('drafts.remove_row')}: ${nameOf(o)}`" @click="remove(i)">
                                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                            </button>
                        </div>
                        <div class="sm:col-span-2">
                            <label :for="`of-position-${i}`" :class="label">{{ t('officers.position') }}</label>
                            <SelectInput :id="`of-position-${i}`" v-model="o.position"><option v-for="p in details?.positions ?? []" :key="p.value" :value="p.value">{{ p.label }}</option></SelectInput>
                            <InputError class="mt-1" :message="error(i, 'position')" />
                        </div>
                        <div class="sm:col-span-2">
                            <label :for="`of-from-${i}`" :class="label">{{ t('units.valid_from') }}</label>
                            <DateInput :id="`of-from-${i}`" v-model="o.valid_from" :class="field" />
                            <InputError class="mt-1" :message="error(i, 'valid_from')" />
                        </div>
                        <div class="sm:col-span-2">
                            <label :for="`of-to-${i}`" :class="label">{{ t('units.valid_to') }}</label>
                            <DateInput :id="`of-to-${i}`" v-model="o.valid_to" :class="field" />
                            <InputError class="mt-1" :message="error(i, 'valid_to')" />
                        </div>
                    </div>
                </li>
            </ul>
            <p v-else class="rounded-md bg-paper-3 px-3 py-4 text-center text-sm text-ink-2">{{ t('officers.empty') }}</p>

            <button type="button" :class="[addButton, 'mt-3']" @click="add">+ {{ t('officers.add') }}</button>
        </template>
    </div>
</template>
