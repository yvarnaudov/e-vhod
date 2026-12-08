<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ notifications: Object });

const readAll = () => router.post(route('tenant.notifications.read-all'), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('notifications.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('notifications.title') }}
                <template #actions>
                    <SecondaryButton type="button" @click="readAll">{{ t('notifications.mark_all') }}</SecondaryButton>
                    <SecondaryLink :href="route('tenant.notifications.preferences')">{{ t('notifications.preferences') }}</SecondaryLink>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!notifications.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('notifications.empty') }}</p>
            <ul v-else class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel">
                <li v-for="n in notifications.data" :key="n.id">
                    <Link :href="route('tenant.notifications.open', { notification: n.id })" class="flex flex-col gap-1 px-4 py-3 transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:flex-row sm:items-start sm:gap-4 sm:px-6 sm:py-4">
                        <span class="min-w-0 grow">
                            <span class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="note-title text-sm" :class="n.read ? 'text-ink-2' : 'font-semibold text-ink'">{{ n.title }}</span>
                                <StatusChip v-if="!n.read" tone="accent">{{ t('notifications.unread') }}</StatusChip>
                            </span>
                            <span v-if="n.body" class="mt-0.5 block text-sm text-ink-2">{{ n.body }}</span>
                        </span>
                        <span class="figure shrink-0 text-[0.8125rem] text-muted">{{ n.at }}</span>
                    </Link>
                </li>
            </ul>

            <Pager :paginator="notifications" />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.note-title { min-width: 0; overflow-wrap: break-word; }
</style>
