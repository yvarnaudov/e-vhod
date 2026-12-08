<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { money, fdate } from '@/money';
import { live } from '@/live';
import { t } from '@/i18n';

const props = defineProps({ contract: Object, documents: Array, can_documents: Object, can: Object });

const c = live(props, 'contract');
const currency = usePage().props.auth.tenant.currency;
const remove = () => ask(t('contracts.delete_confirm'), { danger: true }).then((ok) => ok && router.delete(route('tenant.contracts.destroy', { contract: c.id })));
const tone = { expiring: 'warn', expired: 'error', active: 'success', open_ended: 'muted' };
</script>

<template>
    <Head :title="c.subject" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.contracts.index')" :back-label="t('contracts.title')">
                {{ c.subject }}
                <StatusChip :tone="tone[c.state] ?? 'neutral'">{{ c.state_label }}</StatusChip>
                <template #meta><span>{{ c.supplier }}</span><span>{{ c.building }}</span></template>
                <template v-if="can.manage" #actions>
                    <SecondaryLink :href="route('tenant.contracts.edit', { contract: c.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel>
                <dl class="grid gap-x-6 gap-y-4 sm:grid-cols-2">
                    <DescriptionItem :label="t('contracts.starts_on')"><span class="figure font-medium">{{ fdate(c.starts_on) }}</span></DescriptionItem>
                    <DescriptionItem :label="t('contracts.ends_on')"><span class="font-medium"><span v-if="c.ends_on" class="figure">{{ fdate(c.ends_on) }}</span><template v-else>{{ t('contracts.state_open_ended') }}</template></span><span v-if="c.days_left !== null && c.days_left >= 0" class="ms-1 text-ink-2">({{ t('contracts.days_left', { days: c.days_left }) }})</span></DescriptionItem>
                    <DescriptionItem v-if="c.amount" :label="t('contracts.amount')"><span class="figure font-medium">{{ money(c.amount, currency) }}</span></DescriptionItem>
                    <DescriptionItem :label="t('contracts.notice_days')"><span class="figure font-medium">{{ c.renewal_notice_days }}</span></DescriptionItem>
                </dl>
                <p v-if="c.notes" class="mt-4 whitespace-pre-line break-words border-t border-rule pt-4 text-sm text-ink-2">{{ c.notes }}</p>
            </Panel>

            <Panel v-if="can_documents.view" :title="t('documents.for_this')">
                <template v-if="can_documents.manage" #actions><SecondaryLink :href="route('tenant.documents.create', { target_type: 'contract', target_id: c.id })">{{ t('documents.add') }}</SecondaryLink></template>
                <p v-if="!documents.length" class="text-sm text-ink-2">{{ t('common.empty') }}</p>
                <ul class="-my-2 divide-y divide-rule text-sm">
                    <li v-for="d in documents" :key="d.id" class="py-3">
                        <a :href="route('tenant.documents.download', { document: d.id })" class="break-words font-medium text-link hover:underline">{{ d.name }}</a>
                        <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span>{{ d.category_label }}</span><span class="figure">{{ d.size }}</span><span class="figure">{{ fdate(d.created_at) }}</span></p>
                    </li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
