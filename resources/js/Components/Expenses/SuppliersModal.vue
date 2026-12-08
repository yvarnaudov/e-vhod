<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import DrawerForm from '@/Components/DrawerForm.vue';
import FormField from '@/Components/FormField.vue';
import TextInput from '@/Components/TextInput.vue';
import { addButton, clone, newKey, removeButton, removedIds } from '@/drafts';
import { t } from '@/i18n';

// The suppliers, kept without leaving the expense (or contract) form: a list where a supplier opens in place to be changed (a click on its name), all of it
// saved at once (DrawerForm). The page behind keeps its values (only the suppliers come back), and a supplier just added is handed to
// the form so it can be picked.
const props = defineProps({ show: Boolean, suppliers: Array });
const emit = defineEmits(['close', 'added']);

const fields = ['name', 'eik', 'contact_person', 'phone', 'email', 'address'];
const rowOf = (s) => ({ id: s.id, ...Object.fromEntries([...fields, 'notes'].map((f) => [f, s[f] ?? ''])) });

const form = useForm({ suppliers: [] });
let loaded = [];
const opened = reactive(new Set()); // the rows open for editing, by id or key
const q = ref('');

const load = () => {
    loaded = props.suppliers.map(rowOf);
    form.defaults('suppliers', clone(loaded));
    form.suppliers = clone(loaded);
};
watch(() => props.show, (open) => {
    if (!open) return;
    form.clearErrors();
    opened.clear();
    q.value = '';
    load();
});

const keyOf = (s) => s.id ?? s.key;
// The search narrows what is shown, not the draft: each row keeps its place in the list (the server names errors by it).
const shown = computed(() => {
    const term = q.value.trim().toLowerCase();
    const rows = form.suppliers.map((s, i) => ({ s, i }));

    return term ? rows.filter(({ s }) => !s.id || opened.has(keyOf(s)) || `${s.name} ${s.eik}`.toLowerCase().includes(term)) : rows;
});

const add = () => {
    const row = { key: newKey(), id: null, ...Object.fromEntries([...fields, 'notes'].map((f) => [f, ''])) };
    form.suppliers.push(row);
    opened.add(row.key);
    nextTick(() => document.getElementById(`sp-${form.suppliers.length - 1}-name`)?.focus());
};
const remove = (i) => form.suppliers.splice(i, 1);
const toggle = (s) => (opened.has(keyOf(s)) ? opened.delete(keyOf(s)) : opened.add(keyOf(s)));
const error = (i, f) => form.errors[`suppliers.${i}.${f}`];
const hasError = (i) => Object.keys(form.errors).some((k) => k.startsWith(`suppliers.${i}.`));

const save = () => {
    const known = new Set(props.suppliers.map((s) => s.id));
    form.transform((d) => ({ suppliers: d.suppliers, removed: { suppliers: removedIds(loaded, d.suppliers) } }))
        .put(route('tenant.suppliers.save'), {
            only: ['suppliers', 'flash', 'errors'], preserveScroll: true, preserveState: true,
            onSuccess: () => {
                const added = props.suppliers.filter((s) => !known.has(s.id)).at(-1);
                if (added) emit('added', added.id);
                emit('close');
            },
            // A row with an error opens, so its message is in view.
            onError: () => form.suppliers.forEach((s, i) => hasError(i) && opened.add(keyOf(s))),
        });
};
</script>

<template>
    <DrawerForm :show="show" :title="t('suppliers.title')" :dirty="form.isDirty" :processing="form.processing" @close="emit('close')" @submit="save">
        <p class="text-sm text-ink-2">{{ t('suppliers.intro') }}</p>
        <input v-if="form.suppliers.length > 6" v-model="q" type="search" :placeholder="t('suppliers.search')" :aria-label="t('suppliers.search')" class="mt-4 h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10" />

        <ul v-if="shown.length" class="mt-4 divide-y divide-rule rounded-md border border-rule">
            <li v-for="{ s, i } in shown" :key="keyOf(s)" class="px-3 py-2">
                <div class="flex items-center justify-between gap-2">
                    <button type="button" class="flex min-h-11 min-w-0 flex-1 items-center gap-2 rounded-md py-1 text-start" :aria-expanded="opened.has(keyOf(s))" @click="toggle(s)">
                        <svg class="size-4 shrink-0 text-ink-2 transition-transform duration-(--dur-micro)" :class="opened.has(keyOf(s)) ? 'rotate-90' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-medium" :class="hasError(i) ? 'text-error' : 'text-ink'">{{ s.name || t('suppliers.add') }}</span>
                            <span v-if="s.eik || s.phone" class="block truncate text-[0.8125rem] text-muted"><span v-if="s.eik">{{ t('suppliers.eik') }} <span class="figure">{{ s.eik }}</span></span><span v-if="s.eik && s.phone"> · </span><span v-if="s.phone">{{ s.phone }}</span></span>
                        </span>
                    </button>
                    <button type="button" :class="removeButton" :aria-label="`${t('drafts.remove_row')}: ${s.name}`" @click="remove(i)">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                </div>

                <div v-if="opened.has(keyOf(s))" class="grid gap-4 pt-2 pb-2 sm:grid-cols-2">
                    <FormField v-for="f in fields" :key="f" :for="`sp-${i}-${f}`" :label="t(`suppliers.${f}`)" :error="error(i, f)" :class="['name', 'address'].includes(f) ? 'sm:col-span-2' : ''">
                        <TextInput :id="`sp-${i}-${f}`" :type="f === 'email' ? 'email' : f === 'phone' ? 'tel' : 'text'" class="block w-full" v-model="s[f]" />
                    </FormField>
                    <FormField :for="`sp-${i}-notes`" :label="t('suppliers.notes')" :error="error(i, 'notes')" class="sm:col-span-2"><textarea :id="`sp-${i}-notes`" rows="3" v-model="s.notes" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                </div>
            </li>
        </ul>
        <p v-else class="mt-4 rounded-md bg-paper-3 px-3 py-4 text-center text-sm text-ink-2">{{ t('common.empty') }}</p>

        <button type="button" :class="[addButton, 'mt-3']" @click="add">+ {{ t('suppliers.add') }}</button>
    </DrawerForm>
</template>
