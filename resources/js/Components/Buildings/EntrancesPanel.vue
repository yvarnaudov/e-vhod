<script setup>
import { nextTick, ref } from 'vue';
import InputError from '@/Components/InputError.vue';
import { t } from '@/i18n';
import { addButton, field, newKey, removeButton } from '@/drafts';

// The entrances of one building. A saved row is read as a line (name, floors, lift, units) and opens its fields only when asked to; a new
// row, and one the server sent back with an error, are open. Adding, editing or removing a row changes the draft only; the modal's "Save" writes it.
const props = defineProps({ form: { type: Object, required: true }, failed: Boolean });
defineEmits(['retry']);

const editing = ref({});
const rowKey = (e) => e.id ?? e.key;
const hasError = (i) => Object.keys(props.form.errors).some((k) => k.startsWith(`entrances.${i}.`));
const isOpen = (e, i) => !!editing.value[rowKey(e)] || hasError(i);
const open = (e, i) => {
    editing.value = { ...editing.value, [rowKey(e)]: true };
    nextTick(() => document.getElementById(`en-name-${i}`)?.focus());
};
const close = (e) => {
    editing.value = { ...editing.value, [rowKey(e)]: false };
};

const add = () => {
    const row = { key: newKey(), id: null, name: '', floors_count: '', has_elevator: false, units_count: 0 };
    props.form.entrances.push(row);
    open(row, props.form.entrances.length - 1);
};
const remove = (i) => props.form.entrances.splice(i, 1);
const error = (i, key) => props.form.errors[`entrances.${i}.${key}`];

const iconButton = 'inline-flex size-11 shrink-0 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule sm:size-10';
</script>

<template>
    <div>
        <div v-if="failed" class="rounded-md bg-paper-3 px-3 py-4 text-sm text-ink-2">
            {{ t('buildings.loading_failed') }}
            <button type="button" class="ms-1 font-medium text-link hover:underline" @click="$emit('retry')">{{ t('common.retry') }}</button>
        </div>

        <ul v-else-if="form.entrances === null" class="space-y-2" aria-hidden="true">
            <li v-for="n in 3" :key="n" class="h-14 animate-pulse rounded-md bg-paper-3 motion-reduce:animate-none"></li>
        </ul>

        <template v-else>
            <ul v-if="form.entrances.length" class="divide-y divide-rule rounded-md border border-rule">
                <li v-for="(e, i) in form.entrances" :key="e.id ?? e.key">
                    <!-- Read: what was entered, as a line. -->
                    <div v-if="!isOpen(e, i)" class="flex items-center gap-2 px-3 py-2.5">
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium text-ink">{{ t('building_show.entrance_name') }} {{ e.name || t('building_show.unnamed') }}</p>
                            <p class="text-[0.8125rem] text-ink-2">
                                <template v-if="e.floors_count">{{ t('building_show.floors_of', { count: e.floors_count }) }} · </template>{{ e.has_elevator ? t('building_show.with_elevator') : t('building_show.without_elevator') }}<template v-if="e.id"> · <span class="figure">{{ t('buildings.entrance_units', { count: e.units_count }) }}</span></template>
                            </p>
                        </div>
                        <button type="button" :class="iconButton" :aria-label="`${t('building_show.edit_entrance')}: ${t('building_show.entrance_name')} ${e.name}`" @click="open(e, i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16zM13.5 6.5l4 4" /></svg>
                        </button>
                        <button type="button" :class="removeButton" :aria-label="`${t('drafts.remove_row')}: ${t('building_show.entrance_name')} ${e.name}`" @click="remove(i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                        </button>
                    </div>

                    <!-- Edit: the fields, for a new entrance, one being changed, or one the server sent back. -->
                    <div v-else class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-2 bg-paper-2 px-3 py-3 sm:grid-cols-[minmax(0,1fr)_7rem_auto_auto] sm:items-start">
                        <div>
                            <input :id="`en-name-${i}`" v-model="e.name" maxlength="50" :placeholder="t('building_show.entrance_name')" :aria-label="t('building_show.entrance_name')" :class="field" />
                            <InputError class="mt-1" :message="error(i, 'name')" />
                        </div>
                        <button type="button" :class="[removeButton, 'sm:order-last']" :aria-label="`${t('drafts.remove_row')}: ${t('building_show.entrance_name')} ${e.name}`" @click="remove(i)">
                            <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                        </button>
                        <div>
                            <input v-model="e.floors_count" type="number" min="1" inputmode="numeric" :placeholder="t('building_show.floors')" :aria-label="t('building_show.floors')" :class="field" />
                            <InputError class="mt-1" :message="error(i, 'floors_count')" />
                        </div>
                        <div class="col-span-2 flex flex-wrap items-center gap-x-4 gap-y-1 sm:col-span-1 sm:min-h-10">
                            <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:min-h-10"><input v-model="e.has_elevator" type="checkbox" class="size-5 rounded" />{{ t('building_show.elevator') }}</label>
                            <button type="button" class="min-h-11 rounded-md px-2 text-sm font-medium text-link hover:bg-paper-3 sm:min-h-10" @click="close(e)">{{ t('building_show.entrance_done') }}</button>
                        </div>
                    </div>
                </li>
            </ul>
            <p v-else class="rounded-md bg-paper-3 px-3 py-4 text-center text-sm text-ink-2">{{ t('common.empty') }}</p>

            <button type="button" :class="[addButton, 'mt-3']" @click="add">+ {{ t('building_show.add_entrance') }}</button>
        </template>
    </div>
</template>
