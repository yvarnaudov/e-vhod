<script setup>
// A small state label (paid, draft, overdue…). The tone carries the meaning together with the word; never colour alone.
defineProps({ tone: { type: String, default: 'neutral' } });

const tones = {
    neutral: 'bg-paper-3 text-ink',
    muted: 'bg-paper-3 text-muted',
    accent: 'bg-accent-tint text-ink',
    warn: 'bg-warn-tint text-warn-ink',
    success: 'bg-success-tint text-success-ink',
    error: 'bg-error-tint text-error',
};
</script>

<template>
    <span class="inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium" :class="tones[tone] ?? tones.neutral"><slot /></span>
</template>
