<script setup>
import InputError from '@/Components/InputError.vue';
import InfoPopover from '@/Components/InfoPopover.vue';
import InputLabel from '@/Components/InputLabel.vue';

// A label, the control (default slot, given the same `id`) and the error under it.
// `info` (the slot) puts an "i" button next to the label that opens an explanation in a popover; `infoLabel` names the button.
// `action` puts a small link-button at the end of the label row (e.g. "manage" for a list kept in a window); it emits `action`.
defineProps({ label: String, for: String, error: String, hint: String, action: String, infoLabel: String });
defineEmits(['action']);
</script>

<template>
    <div>
        <div v-if="action" class="flex items-center justify-between gap-3">
            <InputLabel :for="$props.for" :value="label" />
            <button type="button" class="-my-2 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-9" @click="$emit('action')">{{ action }}</button>
        </div>
        <div v-else-if="$slots.info" class="flex items-center gap-1">
            <InputLabel :for="$props.for" :value="label" />
            <InfoPopover :label="infoLabel || label"><slot name="info" /></InfoPopover>
        </div>
        <InputLabel v-else :for="$props.for" :value="label" />
        <div class="mt-1"><slot /></div>
        <p v-if="hint" class="mt-1 text-[0.8125rem] text-muted">{{ hint }}</p>
        <InputError class="mt-1" :message="error" />
    </div>
</template>
