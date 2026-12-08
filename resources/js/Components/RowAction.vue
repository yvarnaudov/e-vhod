<script setup>
// A text action at the end of a row (remove, delete, edit): at least 44px high on a phone, quieter from `sm:`.
defineProps({ tone: { type: String, default: 'link' }, type: { type: String, default: 'button' } });

const tones = { link: 'text-link hover:bg-paper-3', error: 'text-error hover:bg-error-tint', warn: 'text-warn-ink hover:bg-warn-tint', neutral: 'text-ink-2 hover:bg-paper-3' };
</script>

<template>
    <button :type="type" class="inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium transition-colors duration-(--dur-micro) active:bg-rule sm:min-h-9" :class="tones[tone] ?? tones.link"><slot /></button>
</template>
