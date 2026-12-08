<script setup>
import { Link } from '@inertiajs/vue3';

defineProps({ href: { type: String, required: true } });
</script>

<template>
    <Link :href="href" class="inline-flex min-h-11 items-center justify-center rounded-md border border-transparent bg-primary px-4 text-[0.9375rem] font-semibold text-on-primary transition-colors duration-(--dur-micro) hover:bg-primary-hover active:bg-primary-hover">
        <slot />
    </Link>
</template>
