<script setup>
import { computed, ref, useAttrs, watch } from 'vue';
import { t } from '@/i18n';

// A file field in Bulgarian. The browser's own one names its button and its empty state in the browser's language («Choose File»,
// «No file chosen»), whatever the page's. The real input stays in the page (hidden from view, not from the keyboard or from screen
// readers), so a label's `for`, `required`, `accept` and the tests' setInputFiles all work on it as before.
//
// v-model: a File (or, with `multiple`, an array of them); null clears it, and the field forgets the file too.
defineOptions({ inheritAttrs: false });
const props = defineProps({ modelValue: [Object, Array], multiple: Boolean, accept: String });
const emit = defineEmits(['update:modelValue']);
const attrs = useAttrs();

const input = ref(null);
const names = ref([]);

const inputAttrs = computed(() => {
    const { class: _class, style: _style, ...rest } = attrs;
    return rest;
});

const pick = (event) => {
    const files = Array.from(event.target.files ?? []);
    names.value = files.map((f) => f.name);
    emit('update:modelValue', props.multiple ? files : files[0] ?? null);
};

watch(() => props.modelValue, (value) => {
    const empty = value == null || (Array.isArray(value) && value.length === 0);
    if (empty && input.value) {
        input.value.value = '';
        names.value = [];
    }
});

const shown = computed(() => {
    if (names.value.length === 0) return t('files.none');
    if (names.value.length === 1) return names.value[0];

    return t('files.many', { count: names.value.length });
});
</script>

<template>
    <div :class="['flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1', attrs.class]" :style="attrs.style">
        <label class="file-button inline-flex min-h-11 shrink-0 cursor-pointer items-center rounded-md bg-paper-3 px-4 text-sm font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-rule sm:min-h-10">
            <input ref="input" v-bind="inputAttrs" type="file" class="sr-only" :multiple="multiple" :accept="accept" @change="pick" />
            {{ multiple ? t('files.choose_many') : t('files.choose') }}
        </label>
        <span class="min-w-0 truncate text-sm" :class="names.length ? 'text-ink' : 'text-ink-2'" :title="names.join(', ')" aria-live="polite">{{ shown }}</span>
    </div>
</template>

<style scoped>
/* The input is out of view, so its focus is shown on the button around it. */
.file-button:has(input:focus-visible) { outline: 2px solid var(--color-focus); outline-offset: 2px; }
</style>
