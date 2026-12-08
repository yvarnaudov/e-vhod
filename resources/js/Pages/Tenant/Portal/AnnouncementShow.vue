<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import { Head } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ announcement: Object });
</script>

<template>
    <Head :title="announcement.title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.portal.announcements.index')" :back-label="t('portal.announcements')">
                {{ announcement.title }}
                <template #meta><span class="figure">{{ announcement.at }}</span><span v-if="announcement.building">{{ announcement.building }}</span></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <article class="whitespace-pre-line break-words rounded-lg bg-paper-2 p-4 text-ink shadow-panel sm:p-6">{{ announcement.body }}</article>
        </div>
    </AuthenticatedLayout>
</template>
