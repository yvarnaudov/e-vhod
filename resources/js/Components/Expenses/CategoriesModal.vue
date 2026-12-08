<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import DrawerForm from '@/Components/DrawerForm.vue';
import FormField from '@/Components/FormField.vue';
import TextInput from '@/Components/TextInput.vue';
import { addButton, clone, newKey, removeButton, removedIds } from '@/drafts';
import { t } from '@/i18n';

// The expense categories, kept without leaving the expense form, the same way as the suppliers (SuppliersModal): a list where a category
// opens in place to be renamed (a click on its name), all of it saved at once (DrawerForm). The form's own values stay where they are
// (only the categories come back), and a category just added is handed to the form so it can be picked.
const props = defineProps({ show: Boolean, categories: Array });
const emit = defineEmits(['close', 'added']);

const form = useForm({ categories: [] });
let loaded = [];
const opened = reactive(new Set()); // the rows open for editing, by id or key
const q = ref('');

const load = () => {
    loaded = props.categories.map((c) => ({ id: c.id, name: c.name, used: c.used }));
    form.defaults('categories', clone(loaded));
    form.categories = clone(loaded);
};
watch(() => props.show, (open) => {
    if (!open) return;
    form.clearErrors();
    opened.clear();
    q.value = '';
    load();
});

const keyOf = (c) => c.id ?? c.key;
// The search narrows what is shown, not the draft: each row keeps its place in the list (the server names errors by it).
const shown = computed(() => {
    const term = q.value.trim().toLowerCase();
    const rows = form.categories.map((c, i) => ({ c, i }));

    return term ? rows.filter(({ c }) => !c.id || opened.has(keyOf(c)) || c.name.toLowerCase().includes(term)) : rows;
});

const add = () => {
    const row = { key: newKey(), id: null, name: '', used: 0 };
    form.categories.push(row);
    opened.add(row.key);
    nextTick(() => document.getElementById(`cat-name-${form.categories.length - 1}`)?.focus());
};
const remove = (i) => form.categories.splice(i, 1);
const toggle = (c) => (opened.has(keyOf(c)) ? opened.delete(keyOf(c)) : opened.add(keyOf(c)));
const hasError = (i) => Object.keys(form.errors).some((k) => k.startsWith(`categories.${i}.`));

const save = () => {
    const added = form.categories.filter((c) => !c.id).map((c) => c.name.trim()).at(-1);
    form.transform((d) => ({ categories: d.categories, removed: { categories: removedIds(loaded, d.categories) } }))
        .put(route('tenant.expense-categories.save'), {
            only: ['categories', 'flash', 'errors'], preserveScroll: true, preserveState: true,
            onSuccess: () => { if (added) emit('added', added); emit('close'); },
            // A row with an error opens, so its message is in view.
            onError: () => form.categories.forEach((c, i) => hasError(i) && opened.add(keyOf(c))),
        });
};
</script>

<template>
    <DrawerForm :show="show" :title="t('categories.title')" :dirty="form.isDirty" :processing="form.processing" @close="emit('close')" @submit="save">
        <p class="text-sm text-ink-2">{{ t('categories.intro') }}</p>
        <p v-if="form.errors.categories" class="mt-3 rounded-md bg-error-tint px-3 py-2 text-sm text-error" role="alert">{{ form.errors.categories }}</p>
        <input v-if="form.categories.length > 6" v-model="q" type="search" :placeholder="t('categories.search')" :aria-label="t('categories.search')" class="mt-4 h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10" />

        <ul v-if="shown.length" class="mt-4 divide-y divide-rule rounded-md border border-rule">
            <li v-for="{ c, i } in shown" :key="keyOf(c)" class="px-3 py-2">
                <div class="flex items-center justify-between gap-2">
                    <button type="button" class="flex min-h-11 min-w-0 flex-1 items-center gap-2 rounded-md py-1 text-start" :aria-expanded="opened.has(keyOf(c))" @click="toggle(c)">
                        <svg class="size-4 shrink-0 text-ink-2 transition-transform duration-(--dur-micro)" :class="opened.has(keyOf(c)) ? 'rotate-90' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-medium" :class="hasError(i) ? 'text-error' : 'text-ink'">{{ c.name || t('categories.add') }}</span>
                            <span v-if="c.used" class="figure block truncate text-[0.8125rem] text-muted">{{ t('categories.used', { count: c.used }) }}</span>
                        </span>
                    </button>
                    <button v-if="!c.used" type="button" :class="removeButton" :aria-label="`${t('drafts.remove_row')}: ${c.name}`" @click="remove(i)">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                    <span v-else class="size-11 shrink-0 sm:size-10" aria-hidden="true"></span>
                </div>

                <div v-if="opened.has(keyOf(c))" class="pt-2 pb-2">
                    <FormField :for="`cat-name-${i}`" :label="t('categories.name')" :error="form.errors[`categories.${i}.name`]">
                        <TextInput :id="`cat-name-${i}`" v-model="c.name" maxlength="255" class="block w-full" />
                    </FormField>
                </div>
            </li>
        </ul>
        <p v-else class="mt-4 rounded-md bg-paper-3 px-3 py-4 text-center text-sm text-ink-2">{{ t('common.empty') }}</p>

        <button type="button" :class="[addButton, 'mt-3']" @click="add">+ {{ t('categories.add') }}</button>
    </DrawerForm>
</template>
