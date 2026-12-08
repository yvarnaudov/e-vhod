<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, router } from '@inertiajs/vue3';
import { live } from '@/live';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ announcement: Object, can: Object });
const a = live(props, 'announcement');

const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.announcements.destroy', { announcement: a.id })));
const send = () => router.post(route('tenant.announcements.send', { announcement: a.id }), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="a.title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.announcements.index')" :back-label="t('announcements.title')">
                {{ a.title }}
                <StatusChip v-if="a.pinned" tone="accent">{{ t('portal.pinned') }}</StatusChip>
                <template #meta><span>{{ a.building ?? t('announcements.all_buildings') }}</span><span v-if="a.entrance">{{ t('announcements.entrance') }} {{ a.entrance }}</span><span>{{ a.state_label }}</span></template>
                <template v-if="can.manage" #actions>
                    <SecondaryLink :href="route('tenant.announcements.edit', { announcement: a.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <article class="whitespace-pre-line break-words rounded-lg bg-paper-2 p-4 text-ink shadow-panel sm:p-6">{{ a.body }}</article>

            <p class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-ink-2">
                <span class="figure">{{ fdate(a.publish_at) ?? fdate(a.created_at) }}</span>
                <span v-if="a.expires_at">{{ t('announcements.expires_at') }} <span class="figure">{{ fdate(a.expires_at) }}</span></span>
                <span v-if="a.author">{{ a.author }}</span>
                <span v-if="can.manage">{{ t('announcements.reads', { count: a.reads }) }}</span>
                <span v-if="a.emailed_at">{{ t('announcements.emailed_at', { at: fdate(a.emailed_at) }) }}</span>
            </p>

            <Panel>
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <SecondaryLink plain :href="route('tenant.announcements.notice', { announcement: a.id })">{{ t('announcements.notice') }}</SecondaryLink>
                    <SecondaryButton v-if="can.manage && a.state === 'published'" type="button" @click="send">
                        {{ fdate(a.emailed_at) ? t('announcements.send_again') : t('announcements.send') }} ({{ t('announcements.recipients', { count: a.recipients }) }})
                    </SecondaryButton>
                </div>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
