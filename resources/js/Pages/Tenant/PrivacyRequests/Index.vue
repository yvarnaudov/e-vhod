<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

defineProps({ requests: Array });

const answers = reactive({});
const errors = () => usePage().props.errors;
const answer = (r, status) =>
    router.put(route('tenant.privacy-requests.update', { privacyRequest: r.id }), { status, response: answers[r.id] ?? '' }, { preserveScroll: true });
const tone = { open: 'warn', done: 'success', declined: 'muted' };
</script>

<template>
    <Head :title="t('privacy_requests.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('privacy_requests.title') }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p class="text-sm text-ink-2">{{ t('privacy_requests.intro') }}</p>
            <p v-if="!requests.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('common.empty') }}</p>

            <Panel v-for="r in requests" :key="r.id" :title="r.person">
                <template #actions><StatusChip :tone="tone[r.status] ?? 'neutral'">{{ r.status_label }}</StatusChip></template>
                <p class="-mt-1 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span class="figure">{{ fdate(r.at) }}</span><span v-if="r.requester">{{ r.requester }}</span></p>
                <p v-if="r.message" class="mt-2 whitespace-pre-line break-words text-sm text-ink">{{ r.message }}</p>

                <template v-if="r.status === 'open'">
                    <p class="mt-3 text-[0.8125rem] text-ink-2">{{ t('privacy_requests.how') }} <Link :href="route('tenant.persons.edit', { person: r.person_id })" class="font-medium text-link underline">{{ t('privacy_requests.open_person') }}</Link></p>
                    <label class="mt-3 block text-sm font-medium text-ink" :for="'a-' + r.id">{{ t('privacy_requests.answer') }}</label>
                    <textarea :id="'a-' + r.id" v-model="answers[r.id]" rows="2" maxlength="2000" class="mt-1 block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                    <InputError :message="errors().response" />
                    <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-center">
                        <PrimaryButton type="button" @click="answer(r, 'done')">{{ t('privacy_requests.done') }}</PrimaryButton>
                        <RowAction tone="error" class="justify-center" @click="answer(r, 'declined')">{{ t('privacy_requests.decline') }}</RowAction>
                    </div>
                </template>
                <p v-else-if="r.response" class="mt-3 border-t border-rule pt-3 text-sm text-ink-2">{{ r.response }}</p>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
