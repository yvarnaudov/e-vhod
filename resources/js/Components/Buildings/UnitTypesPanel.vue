<script setup>
import { nextTick, ref } from 'vue';
import InputError from '@/Components/InputError.vue';
import { t } from '@/i18n';
import { addButton, field, newKey, removeButton } from '@/drafts';

// The kinds of unit (apartment, garage…) the organization works with. They belong to the organization, not to one building. A kind that
// units or a fee use cannot be removed. A saved kind is read as a line and opens its field only when asked to; a new one, and one the server
// sent back with an error, are open. Adding, renaming or removing changes the draft only; the modal's "Save" writes it.
const props = defineProps({ form: { type: Object, required: true }, failed: Boolean });
defineEmits(['retry']);

const editing = ref({});
const rowKey = (type) => type.id ?? type.key;
const hasError = (i) => Object.keys(props.form.errors).some((k) => k.startsWith(`unit_types.${i}.`));
const isOpen = (type, i) => !!editing.value[rowKey(type)] || hasError(i);
const open = (type, i) => {
    editing.value = { ...editing.value, [rowKey(type)]: true };
    nextTick(() => document.getElementById(`ut-name-${i}`)?.focus());
};
const close = (type) => {
    editing.value = { ...editing.value, [rowKey(type)]: false };
};

const add = () => {
    const row = { key: newKey(), id: null, name: '', used: 0, in_schedules: false };
    props.form.unit_types.push(row);
    open(row, props.form.unit_types.length - 1);
};
const remove = (i) => props.form.unit_types.splice(i, 1);
const removable = (type) => !type.used && !type.in_schedules;
const usage = (type) => (type.in_schedules ? t('unit_types.in_schedules') : type.id ? t('unit_types.used', { count: type.used }) : '');

const iconButton = 'inline-flex size-11 shrink-0 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule sm:size-10';
</script>

<template>
    <div>
        <p v-if="form.errors.unit_types" class="rounded-md bg-error-tint px-3 py-2 text-sm text-error" role="alert">{{ form.errors.unit_types }}</p>

        <div v-if="failed" class="rounded-md bg-paper-3 px-3 py-4 text-sm text-ink-2">
            {{ t('buildings.loading_failed') }}
            <button type="button" class="ms-1 font-medium text-link hover:underline" @click="$emit('retry')">{{ t('common.retry') }}</button>
        </div>

        <ul v-else-if="form.unit_types === null" class="space-y-2" aria-hidden="true">
            <li v-for="n in 4" :key="n" class="h-11 animate-pulse rounded-md bg-paper-3 motion-reduce:animate-none"></li>
        </ul>

        <template v-else>
            <ul v-if="form.unit_types.length" class="mt-3 divide-y divide-rule rounded-md border border-rule">
                <li v-for="(type, i) in form.unit_types" :key="type.id ?? type.key">
                    <!-- Read: the name, and what uses it. -->
                    <div v-if="!isOpen(type, i)" class="flex items-center gap-2 px-3 py-1.5">
                        <p class="min-w-0 flex-1 truncate font-medium text-ink">{{ type.name || t('building_show.unnamed') }}</p>
                        <span class="figure text-[0.8125rem] text-muted">{{ usage(type) }}</span>
                        <button type="button" :class="iconButton" :aria-label="`${t('building_show.edit_entrance')}: ${type.name}`" @click="open(type, i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4" /></svg>
                        </button>
                        <button v-if="removable(type)" type="button" :class="removeButton" :aria-label="`${t('drafts.remove_row')}: ${type.name}`" @click="remove(i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                        </button>
                        <span v-else class="size-11 shrink-0 sm:size-10" aria-hidden="true"></span>
                    </div>

                    <!-- Edit: the field, for a new kind, one being renamed, or one the server sent back. -->
                    <div v-else class="grid grid-cols-[minmax(0,1fr)_auto_auto] items-start gap-x-2 gap-y-1 bg-paper-2 px-3 py-2">
                        <div>
                            <input :id="`ut-name-${i}`" v-model="type.name" :aria-label="t('unit_types.name')" maxlength="100" :class="field" />
                            <InputError class="mt-1" :message="form.errors[`unit_types.${i}.name`]" />
                        </div>
                        <button type="button" class="min-h-11 shrink-0 rounded-md px-2 text-sm font-medium text-link hover:bg-paper-3 sm:min-h-10" @click="close(type)">{{ t('building_show.entrance_done') }}</button>
                        <button v-if="removable(type)" type="button" :class="removeButton" :aria-label="`${t('drafts.remove_row')}: ${type.name}`" @click="remove(i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                        </button>
                        <span v-else class="size-11 shrink-0 sm:size-10" aria-hidden="true"></span>
                        <span v-if="usage(type)" class="figure col-span-3 text-[0.8125rem] text-muted">{{ usage(type) }}</span>
                    </div>
                </li>
            </ul>
            <p v-else class="mt-3 rounded-md bg-paper-3 px-3 py-4 text-center text-sm text-ink-2">{{ t('common.empty') }}</p>

            <button type="button" :class="[addButton, 'mt-3']" @click="add">+ {{ t('unit_types.add') }}</button>
        </template>
    </div>
</template>
