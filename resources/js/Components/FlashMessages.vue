<script setup>
import { usePage } from '@inertiajs/vue3';

const page = usePage();
</script>

<template>
    <div v-if="page.props.flash?.success || page.props.flash?.error || page.props.flash?.warning" class="print:hidden mx-auto max-w-7xl space-y-2 px-4 pt-4 sm:px-6 lg:px-8">
        <div v-if="page.props.flash.success" role="status" class="rounded-md border-s-4 border-success-ink bg-success-tint p-3 text-sm text-success-ink">{{ page.props.flash.success }}</div>
        <div v-if="page.props.flash.warning" role="status" class="rounded-md border-s-4 border-warn-ink bg-warn-tint p-3 text-sm text-warn-ink">{{ page.props.flash.warning }}</div>
        <div v-if="page.props.flash.error" role="alert" class="rounded-md border-s-4 border-error bg-error-tint p-3 text-sm text-error">{{ page.props.flash.error }}</div>
    </div>
</template>
