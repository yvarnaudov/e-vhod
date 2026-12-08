<script setup>
// The one container of the app screens: a titled surface. `flush` drops the padding for a table or list that runs edge to edge.
defineProps({ title: String, flush: Boolean });
</script>

<template>
    <section class="overflow-hidden rounded-lg bg-paper-2 shadow-panel">
        <header v-if="title || $slots.actions" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 pt-4 sm:px-6" :class="flush ? 'pb-3' : ''">
            <h2 v-if="title" class="panel-title text-ink">{{ title }}</h2>
            <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2"><slot name="actions" /></div>
        </header>
        <div :class="flush ? '' : 'px-4 py-4 sm:px-6 sm:py-5'"><slot /></div>
    </section>
</template>

<style scoped>
.panel-title { min-width: 0; overflow-wrap: break-word; }
</style>
