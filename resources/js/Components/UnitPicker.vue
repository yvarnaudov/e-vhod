<script setup>
import { onMounted, ref, useId, watch } from 'vue';
import { t } from '@/i18n';

// A unit chooser you can type into ("12", "гараж 3", an owner's building…): a text field with a native <datalist>, so it
// needs no library, works on phones and keyboards, and still yields the unit's id. v-model is the id ('' = none).
const model = defineModel({ type: String, default: '' });
const props = defineProps({ units: Array, id: String, required: Boolean, placeholder: String });

const listId = useId();
const input = ref(null);
const labelOf = (id) => props.units.find((u) => u.id === id)?.label ?? '';
const text = ref(labelOf(model.value));

const validate = () => input.value?.setCustomValidity(text.value && !model.value ? t('picker.pick_from_list') : '');

const onInput = (event) => {
    text.value = event.target.value;
    model.value = props.units.find((u) => u.label === text.value)?.id ?? '';
    validate();
};

// The id may change from outside (a preselected unit, a reset form).
watch(model, (id) => {
    if (id !== (props.units.find((u) => u.label === text.value)?.id ?? '')) text.value = labelOf(id);
    validate();
});
onMounted(validate);
</script>

<template>
    <div>
        <input :id="id" ref="input" :value="text" type="text" :required="required" :list="listId" autocomplete="off" :placeholder="placeholder ?? t('picker.placeholder')"
            class="block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10" @input="onInput" />
        <datalist :id="listId"><option v-for="u in units" :key="u.id" :value="u.label" /></datalist>
    </div>
</template>
