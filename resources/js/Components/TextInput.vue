<script setup>
import { onMounted, ref } from 'vue';

const model = defineModel({
    type: [String, Number],
    required: true,
});

const input = ref(null);

onMounted(() => {
    if (input.value.hasAttribute('autofocus')) {
        input.value.focus();
    }
});

defineExpose({ focus: () => input.value.focus() });
</script>

<template>
    <input
        class="h-11 rounded-md border-control bg-paper-2 text-[0.9375rem] text-ink placeholder:text-muted disabled:bg-paper-3 disabled:text-muted"
        v-model="model"
        ref="input"
    />
</template>
