<script setup>
// The buttons that end a form. On a phone they stay at the foot of the screen, above the tab bar, until the form's own end scrolls into view,
// so saving is never a long scroll away; from `sm:` they sit at the end of the form, right-aligned, as before.
</script>

<template>
    <div class="form-actions sticky bottom-[calc(3.5rem+env(safe-area-inset-bottom))] z-(--z-sticky) -mx-4 mt-4 flex gap-3 border-t border-rule bg-paper-2 px-4 py-3 sm:static sm:mx-0 sm:items-center sm:justify-end sm:border-0 sm:bg-transparent sm:p-0 [&>*]:min-w-0 [&>*]:flex-1 sm:[&>*]:flex-none">
        <slot />
    </div>
</template>
