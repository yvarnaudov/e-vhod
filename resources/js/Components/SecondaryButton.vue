<script setup>
defineProps({
    type: {
        type: String,
        default: 'button',
    },
    // Delete and remove: still a secondary button (never the page's main action), its text red so it reads as what it is.
    danger: Boolean,
    // The quiet variant: a grey edge and ink text, for a place where an accent outline would compete with the page's main action.
    neutral: Boolean,
});
</script>

<template>
    <button
        :type="type"
        class="inline-flex min-h-11 items-center justify-center rounded-md border bg-paper-2 px-4 text-[0.9375rem] font-semibold transition-colors duration-(--dur-micro) disabled:opacity-50"
        :class="danger ? 'border-rule-2 text-error hover:bg-error-tint active:bg-error-tint' : neutral ? 'border-rule-2 text-ink hover:bg-paper-3 active:bg-rule' : 'border-accent text-accent hover:bg-accent-tint-1 active:bg-accent-tint-2'"
    >
        <slot />
    </button>
</template>
