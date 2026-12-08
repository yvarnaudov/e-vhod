<script setup>
defineProps({ count: Number });
</script>

<template>
    <span v-if="count" class="figure ms-2 inline-flex min-w-[1.1rem] items-center justify-center rounded-full bg-error px-1 text-[0.65rem] font-semibold leading-4 text-on-error">{{ count > 99 ? '99+' : count }}</span>
</template>
