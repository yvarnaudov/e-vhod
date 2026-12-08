<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ roles: Array });

const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
</script>

<template>
    <Head :title="t('roles.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('roles.title') }}
                <template #actions><PrimaryLink :href="route('tenant.roles.create')">{{ t('roles.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <li v-for="role in roles" :key="role.id" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:gap-6 sm:px-6">
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-x-2 gap-y-1"><Link :href="route('tenant.roles.edit', { role: role.id })" :class="[link, 'font-medium text-ink']">{{ role.name }}</Link><StatusChip v-if="role.is_system" tone="muted">{{ t('roles.system') }}</StatusChip></p>
                        <p v-if="role.description" class="text-sm text-ink-2">{{ role.description }}</p>
                    </div>
                    <p class="flex gap-x-5 text-sm text-ink-2"><span>{{ t('roles.permissions') }} <span class="figure font-medium text-ink">{{ role.permissions }}</span></span><span>{{ t('roles.members') }} <span class="figure font-medium text-ink">{{ role.members }}</span></span></p>
                </li>
            </ul>
        </div>
    </AuthenticatedLayout>
</template>
