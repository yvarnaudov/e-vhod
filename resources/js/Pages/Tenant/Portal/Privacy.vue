<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

defineProps({ persons: Array, requests: Array });

const asking = ref(null);
const form = useForm({ person_id: '', message: '' });
const ask = (person) => {
    asking.value = person.id;
    form.person_id = person.id;
};
const send = () => form.post(route('tenant.portal.privacy.erasure'), { preserveScroll: true, onSuccess: () => { asking.value = null; form.reset(); } });
</script>

<template>
    <Head :title="t('portal_privacy.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('portal_privacy.title') }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p class="text-sm text-ink-2">{{ t('portal_privacy.intro') }} <Link :href="route('privacy')" class="font-medium text-link underline">{{ t('portal_privacy.notice') }}</Link></p>
            <p v-if="!persons.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('portal_privacy.none') }}</p>

            <Panel v-for="p in persons" :key="p.id" :title="p.name">
                <p v-if="p.email || p.phone" class="-mt-1 flex flex-wrap gap-x-3 text-sm text-ink-2"><span v-if="p.email" class="break-all">{{ p.email }}</span><span v-if="p.phone">{{ p.phone }}</span></p>

                <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                    <SecondaryLink plain :href="route('tenant.portal.privacy.export')">{{ t('portal_privacy.download') }}</SecondaryLink>
                    <RowAction v-if="!p.open_request" tone="error" class="justify-center sm:justify-start" @click="asking === p.id ? (asking = null) : ask(p)">{{ t('portal_privacy.erase') }}</RowAction>
                    <StatusChip v-else tone="warn">{{ t('portal_privacy.pending') }}</StatusChip>
                </div>
                <p v-if="p.still_active" class="mt-3 text-[0.8125rem] text-ink-2">{{ t('portal_privacy.still_active') }}</p>

                <form v-if="asking === p.id" class="mt-4 space-y-3 border-t border-rule pt-4" @submit.prevent="send">
                    <label class="block text-sm font-medium text-ink" :for="'msg-' + p.id">{{ t('portal_privacy.message') }}</label>
                    <textarea :id="'msg-' + p.id" v-model="form.message" rows="3" maxlength="2000" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                    <InputError :message="form.errors.message || form.errors.person_id" />
                    <PrimaryButton :disabled="form.processing" class="w-full sm:w-auto">{{ t('portal_privacy.send') }}</PrimaryButton>
                </form>
            </Panel>

            <Panel v-if="requests.length" :title="t('portal_privacy.requests')" flush>
                <ul class="divide-y divide-rule border-t border-rule text-sm">
                    <li v-for="r in requests" :key="r.id" class="px-4 py-3 sm:px-6">
                        <p class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="figure font-medium text-ink">{{ fdate(r.at) }}</span><StatusChip>{{ r.status_label }}</StatusChip></p>
                        <p v-if="r.response" class="mt-1 text-ink-2">{{ r.response }}</p>
                    </li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
