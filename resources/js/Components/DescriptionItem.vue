<script setup>
defineProps({ label: String });
</script>

<template>
    <div>
        <dt class="text-sm text-ink-2">{{ label }}</dt>
        <dd class="mt-0.5 break-words"><slot /></dd>
    </div>
</template>
