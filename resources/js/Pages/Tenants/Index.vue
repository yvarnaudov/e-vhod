<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import { Head } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ tenants: Array });
</script>

<template>
    <Head :title="t('tenants.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('tenants.title') }}
                <template v-if="tenants.length" #meta>{{ t('tenants.lead') }}</template>
            </PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!tenants.length" class="text-ink-2">{{ t('tenants.none') }}</p>

            <ul v-else class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <li v-for="tenant in tenants" :key="tenant.id" class="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <div class="min-w-0">
                        <p class="break-words font-medium text-ink">{{ tenant.name }}</p>
                        <p class="text-sm text-ink-2">{{ tenant.role }}</p>
                    </div>
                    <PrimaryLink :href="route('tenant.dashboard', { tenant: tenant.slug })">{{ t('tenants.open') }}</PrimaryLink>
                </li>
            </ul>
        </div>
    </AuthenticatedLayout>
</template>
