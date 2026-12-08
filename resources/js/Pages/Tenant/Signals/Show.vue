<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { live } from '@/live';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ signal: Object, statuses: Array, members: Array, suppliers: Array, can: Object });
const s = live(props, 'signal');

const status = useForm({ status: s.status_value });
const setStatus = () => status.post(route('tenant.signals.status', { signal: s.id }), { preserveScroll: true });

const assign = useForm({ assigned_to_user_id: s.assigned_to_user_id ?? '', supplier_id: s.supplier_id ?? '' });
const saveAssign = () => {
    assign.transform((d) => ({ assigned_to_user_id: d.assigned_to_user_id || null, supplier_id: d.supplier_id || null }));
    assign.post(route('tenant.signals.assign', { signal: s.id }), { preserveScroll: true });
};

const comment = useForm({ body: '', internal: false });
const addComment = () => comment.post(route('tenant.signals.comment', { signal: s.id }), { preserveScroll: true, onSuccess: () => comment.reset('body') });

const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.signals.destroy', { signal: s.id })));
const tone = { urgent: 'error', high: 'warn', normal: 'neutral', low: 'muted' };
</script>

<template>
    <Head :title="s.title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.signals.index')" :back-label="t('signals.title')">
                {{ s.title }}
                <template #meta><span>{{ s.building }}</span><span v-if="s.unit">{{ s.unit }}</span><span v-if="s.location">{{ s.location }}</span><span>{{ s.category_label }}</span></template>
                <template v-if="can.manage" #actions>
                    <SecondaryLink :href="route('tenant.signals.edit', { signal: s.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                    <StatusChip :tone="tone[s.priority] ?? 'neutral'">{{ s.priority_label }}</StatusChip>
                    <span class="font-medium text-ink">{{ s.status_label }}</span>
                    <span class="text-ink-2">{{ t('signals.created') }} <span class="figure">{{ fdate(s.created_at) }}</span></span>
                    <span v-if="s.resolved_at" class="text-ink-2">{{ t('signals.resolved') }} <span class="figure">{{ fdate(s.resolved_at) }}</span></span>
                    <span v-if="s.reporter" class="text-ink-2">{{ t('signals.reporter') }}: {{ s.reporter.name }}<template v-if="s.reporter.phone">, {{ s.reporter.phone }}</template></span>
                    <span v-if="s.author" class="text-muted">{{ t('signals.entered_by', { name: s.author }) }}</span>
                </div>
                <p v-if="s.description" class="mt-3 whitespace-pre-line break-words text-ink">{{ s.description }}</p>
            </Panel>

            <Panel v-if="can.manage">
                <div class="grid gap-6 sm:grid-cols-2">
                    <form class="space-y-3" @submit.prevent="setStatus">
                        <FormField for="sg-status" :label="t('signals.status')"><SelectInput id="sg-status" v-model="status.status"><option v-for="x in statuses" :key="x.value" :value="x.value">{{ x.label }}</option></SelectInput></FormField>
                        <PrimaryButton :disabled="status.processing" class="w-full sm:w-auto">{{ t('signals.change_status') }}</PrimaryButton>
                    </form>
                    <form class="space-y-3" @submit.prevent="saveAssign">
                        <FormField for="sg-assignee" :label="t('signals.assignee')" :error="assign.errors.assigned_to_user_id"><SelectInput id="sg-assignee" v-model="assign.assigned_to_user_id"><option value="">{{ t('signals.none') }}</option><option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option></SelectInput></FormField>
                        <FormField for="sg-supplier" :label="t('signals.supplier')"><SelectInput id="sg-supplier" v-model="assign.supplier_id"><option value="">{{ t('signals.none') }}</option><option v-for="x in suppliers" :key="x.id" :value="x.id">{{ x.name }}</option></SelectInput></FormField>
                        <PrimaryButton :disabled="assign.processing" class="w-full sm:w-auto">{{ t('signals.assign') }}</PrimaryButton>
                    </form>
                </div>
            </Panel>
            <p v-else-if="s.assignee || s.supplier" class="flex flex-wrap gap-x-4 text-sm text-ink-2"><span>{{ t('signals.assignee') }}: {{ s.assignee }}</span><span v-if="s.supplier">{{ t('signals.supplier') }}: {{ s.supplier }}</span></p>

            <Panel v-if="can.photos" :title="t('signals.photos')">
                <template v-if="can.documents" #actions><SecondaryLink :href="route('tenant.documents.create', { target_type: 'signal', target_id: s.id })">{{ t('signals.add_photo') }}</SecondaryLink></template>
                <ul class="divide-y divide-rule text-sm">
                    <li v-for="p in s.photos" :key="p.id" class="flex items-center justify-between gap-3 py-2"><a :href="route('tenant.documents.download', { document: p.id })" class="min-w-0 break-all font-medium text-link hover:underline">{{ p.name }}</a><span class="figure shrink-0 text-ink-2">{{ p.size }}</span></li>
                </ul>
                <p v-if="!s.photos.length" class="text-sm text-ink-2">{{ t('common.empty') }}</p>
            </Panel>

            <Panel :title="t('signals.comments')">
                <ul class="space-y-3">
                    <li v-for="c in s.comments" :key="c.id" class="rounded-md p-3 text-sm" :class="c.internal ? 'bg-warn-tint text-ink' : 'bg-paper-3 text-ink'">
                        <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[0.8125rem] text-ink-2"><span class="font-medium">{{ c.user }}</span><span class="figure">{{ c.at }}</span><StatusChip v-if="c.internal" tone="warn">{{ t('signals.internal') }}</StatusChip></p>
                        <p class="mt-1 whitespace-pre-line break-words">{{ c.body }}</p>
                    </li>
                </ul>
                <form class="mt-4 space-y-3" @submit.prevent="addComment">
                    <textarea v-model="comment.body" rows="3" required :placeholder="t('signals.comment_add')" :aria-label="t('signals.comment_add')" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted" />
                    <InputError :message="comment.errors.body" />
                    <label v-if="can.manage" class="flex min-h-11 items-center gap-3 text-sm text-ink-2"><input v-model="comment.internal" type="checkbox" class="size-5 rounded" />{{ t('signals.comment_internal') }}</label>
                    <PrimaryButton :disabled="comment.processing" class="w-full sm:w-auto">{{ t('signals.comment_add') }}</PrimaryButton>
                </form>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
