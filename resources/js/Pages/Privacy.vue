<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head } from '@inertiajs/vue3';
import { t, tr } from '@/i18n';

const sections = tr('privacy.sections') ?? [];
</script>

<template>
    <Head :title="t('privacy.title')" />

    <GuestLayout wide :title="t('privacy.title')">
        <p class="rounded-md border-s-4 border-warn-ink bg-warn-tint p-3 text-sm text-warn-ink">{{ t('privacy.draft') }}</p>

        <section v-for="(s, i) in sections" :key="i" class="mt-5">
            <h2 class="text-base font-semibold text-ink">{{ s.title }}</h2>
            <p class="mt-1 max-w-prose text-base text-ink-2">{{ s.body }}</p>
        </section>
    </GuestLayout>
</template>
