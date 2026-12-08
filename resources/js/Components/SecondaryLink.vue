<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

// `external` opens another tab (a PDF, a printout); `plain` is an ordinary link for a file the browser downloads; otherwise an Inertia visit.
const props = defineProps({ href: { type: String, required: true }, external: Boolean, plain: Boolean, neutral: Boolean });

const base = 'inline-flex min-h-11 items-center justify-center rounded-md border bg-paper-2 px-4 text-[0.9375rem] font-semibold transition-colors duration-(--dur-micro)';
// The accent outline of the design system; `neutral` is the quiet grey edge.
const cls = computed(() => [base, props.neutral ? 'border-rule-2 text-ink hover:bg-paper-3 active:bg-rule' : 'border-accent text-accent hover:bg-accent-tint-1 active:bg-accent-tint-2']);
</script>

<template>
    <a v-if="external" :href="href" target="_blank" rel="noopener" :class="cls"><slot /></a>
    <a v-else-if="plain" :href="href" :class="cls"><slot /></a>
    <Link v-else :href="href" :class="cls"><slot /></Link>
</template>
