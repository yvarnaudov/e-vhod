<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ documents: Object, filters: Object });
const q = ref(props.filters.q ?? '');
const search = () => router.get(route('tenant.portal.documents.index'), q.value ? { q: q.value } : {}, { preserveState: true });
</script>

<template>
    <Head :title="t('portal.documents')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('portal.documents') }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form @submit.prevent="search"><input v-model="q" type="search" :placeholder="t('portal.search_documents')" :aria-label="t('portal.search_documents')" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10 sm:max-w-sm" /></form>
            <p v-if="!documents.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('portal.no_documents') }}</p>
            <ul v-else class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <li v-for="d in documents.data" :key="d.id" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4 sm:px-6">
                    <div class="min-w-0">
                        <p class="break-words font-medium text-ink">{{ d.name }}</p>
                        <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span>{{ d.category_label }}</span><span v-if="d.building">{{ d.building }}</span><span class="figure">{{ d.at }}</span><span class="figure">{{ d.size }}</span></p>
                    </div>
                    <SecondaryLink plain :href="route('tenant.portal.documents.download', { document: d.id })" class="shrink-0">{{ t('portal.download') }}</SecondaryLink>
                </li>
            </ul>
            <Pager :paginator="documents" />
        </div>
    </AuthenticatedLayout>
</template>
