<script setup>
// A native select in the app's field style (44px on a phone). The options go in the slot.
const model = defineModel({ type: [String, Number], default: '' });
</script>

<template>
    <select v-model="model" class="block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10"><slot /></select>
</template>
