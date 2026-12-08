<script setup>
defineProps({
    message: {
        type: String,
    },
});
</script>

<template>
    <div v-show="message" :data-field-error="message ? '' : undefined">
        <p class="text-sm text-error">
            {{ message }}
        </p>
    </div>
</template>
