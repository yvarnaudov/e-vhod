<script setup>
// A screenshot of the app in both colour modes: /images/landing/{name}.webp (light) and {name}-dark.webp. Both are in the page and the
// stylesheet (dark.css) shows the one of the mode in force, the stored choice or the OS preference. The dark one is always lazy, so a
// visitor in light mode never downloads it; `eager` is for the picture at the top of the page.
defineProps({ name: { type: String, required: true }, width: Number, height: Number, alt: String, eager: Boolean });
</script>

<template>
    <img :src="`/images/landing/${name}.webp`" :width="width" :height="height" :alt="alt" :fetchpriority="eager ? 'high' : undefined" :loading="eager ? undefined : 'lazy'" class="shot-light block h-auto w-full outline outline-1 -outline-offset-1 outline-ink/10" />
    <img :src="`/images/landing/${name}-dark.webp`" :width="width" :height="height" :alt="alt" loading="lazy" class="shot-dark block h-auto w-full outline outline-1 -outline-offset-1 outline-ink/10" />
</template>
