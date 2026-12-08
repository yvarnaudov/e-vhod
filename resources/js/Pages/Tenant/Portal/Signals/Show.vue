<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { live } from '@/live';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ signal: Object });
const s = live(props, 'signal');

const comment = useForm({ body: '' });
const addComment = () => comment.post(route('tenant.portal.signals.comment', { signal: s.id }), { preserveScroll: true, onSuccess: () => comment.reset('body') });
</script>

<template>
    <Head :title="s.title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.portal.signals.index')" :back-label="t('portal.signals_title')">
                {{ s.title }}
                <template #meta><span>{{ s.building }}</span><span v-if="s.unit">{{ s.unit }}</span><span v-if="s.location">{{ s.location }}</span><span>{{ s.category_label }}</span></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                    <StatusChip :tone="s.open ? 'warn' : 'success'">{{ s.status_label }}</StatusChip>
                    <span class="text-ink-2">{{ t('portal.signal_created') }} <span class="figure">{{ fdate(s.created_at) }}</span></span>
                    <span v-if="s.resolved_at" class="text-ink-2">{{ t('portal.signal_resolved') }} <span class="figure">{{ fdate(s.resolved_at) }}</span></span>
                </div>
                <p v-if="!s.mine" class="mt-3 text-sm text-ink-2">{{ t('portal.signal_neighbour') }}</p>
                <p v-if="s.description" class="mt-3 whitespace-pre-line break-words text-ink">{{ s.description }}</p>
                <div v-if="s.photos.length" class="mt-4">
                    <p class="text-sm text-ink-2">{{ t('portal.signal_photos_title') }}</p>
                    <ul class="text-sm"><li v-for="p in s.photos" :key="p.id"><a :href="route('tenant.portal.documents.download', { document: p.id })" class="inline-flex min-h-11 items-center break-all font-medium text-link hover:underline sm:min-h-8">{{ p.name }}</a></li></ul>
                </div>
            </Panel>

            <Panel :title="t('portal.signal_comments')">
                <p v-if="!s.comments.length && !s.mine" class="text-sm text-ink-2">{{ t('portal.signal_no_comments') }}</p>
                <ul class="space-y-3">
                    <li v-for="c in s.comments" :key="c.id" class="rounded-md p-3 text-sm" :class="c.mine ? 'bg-accent-tint text-ink' : 'bg-paper-3 text-ink'">
                        <p class="flex flex-wrap gap-x-3 text-[0.8125rem] text-ink-2"><span class="font-medium">{{ c.user }}</span><span class="figure">{{ c.at }}</span></p>
                        <p class="mt-0.5 whitespace-pre-line break-words">{{ c.body }}</p>
                    </li>
                </ul>
                <!-- Only the reporter writes to the staff; a neighbour follows the signal. -->
                <form v-if="s.mine" class="mt-4 space-y-2" @submit.prevent="addComment">
                    <textarea v-model="comment.body" rows="3" required :placeholder="t('portal.signal_comment_add')" :aria-label="t('portal.signal_comment_add')" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted" />
                    <InputError :message="comment.errors.body" />
                    <PrimaryButton :disabled="comment.processing" class="w-full sm:w-auto">{{ t('portal.signal_comment_send') }}</PrimaryButton>
                </form>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
