<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({
    tenant: Object, statuses: Array, stats: Object, members: Array, log: Array,
    plans: Array, plan_id: String, effective: Array, overrides: Array, entitlement_keys: Array,
});

const planForm = useForm({ plan_id: props.plan_id });
const savePlan = () => planForm.put(route('admin.tenants.plan', { tenant: props.tenant.id }), { preserveScroll: true });

const overrideForm = useForm({ key: props.entitlement_keys[0].key, value: '', reason: '' });
const selectedIsLimit = () => props.entitlement_keys.find((k) => k.key === overrideForm.key)?.is_limit;
const saveOverride = () => overrideForm.post(route('admin.tenants.overrides.set', { tenant: props.tenant.id }), { preserveScroll: true, onSuccess: () => overrideForm.reset('value', 'reason') });
const removeOverride = (o) => router.delete(route('admin.tenants.overrides.delete', { tenant: props.tenant.id, override: o.id }), { preserveScroll: true });
const show = (e) => (e.is_limit ? (e.value === null ? t('admin.unlimited') : e.value) : (e.value ? t('admin.on') : t('admin.off')));

const form = useForm({ status: props.tenant.status });
const save = () => form.put(route('admin.tenants.status', { tenant: props.tenant.id }), { preserveScroll: true });

const impersonate = (m) => ask(t('admin.impersonate_confirm'), { confirmLabel: t('admin.impersonate') }).then((ok) => ok && router.post(route('admin.tenants.impersonate', { tenant: props.tenant.id, user: m.user_id })));
</script>

<template>
    <Head :title="tenant.name" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('admin.tenants.index')" :back-label="t('admin.back')">
                {{ tenant.name }}
                <template #meta>/t/{{ tenant.slug }}</template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <div class="grid gap-4 sm:grid-cols-3 sm:gap-6">
                <Panel>
                    <dl><DescriptionItem :label="t('admin.buildings')"><span class="figure text-3xl font-semibold text-ink">{{ stats.buildings }}</span></DescriptionItem></dl>
                </Panel>
                <Panel>
                    <dl><DescriptionItem :label="t('admin.units')"><span class="figure text-3xl font-semibold text-ink">{{ stats.units }}</span></DescriptionItem></dl>
                </Panel>
                <Panel>
                    <form class="space-y-3" @submit.prevent="save">
                        <FormField for="tenant-status" :label="t('admin.status')" :error="form.errors.status">
                            <SelectInput id="tenant-status" v-model="form.status"><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option></SelectInput>
                        </FormField>
                        <PrimaryButton class="w-full sm:w-auto" :disabled="form.processing">{{ t('admin.save') }}</PrimaryButton>
                    </form>
                </Panel>
            </div>

            <Panel :title="t('admin.plan')">
                <form class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="savePlan">
                    <FormField class="sm:w-72" for="tenant-plan" :label="t('admin.plan')" :error="planForm.errors.plan_id">
                        <SelectInput id="tenant-plan" v-model="planForm.plan_id"><option v-for="p in plans" :key="p.id" :value="p.id">{{ p.name }}</option></SelectInput>
                    </FormField>
                    <PrimaryButton :disabled="planForm.processing">{{ t('admin.save_plan') }}</PrimaryButton>
                </form>
            </Panel>

            <Panel :title="t('admin.effective')">
                <dl class="grid grid-cols-[minmax(0,1fr)] gap-x-8 sm:grid-cols-2">
                    <div v-for="e in effective" :key="e.key" class="flex items-baseline justify-between gap-4 border-b border-rule py-2 text-sm">
                        <dt class="min-w-0 break-words text-ink-2">{{ e.label }}</dt><dd class="figure shrink-0 text-right font-medium text-ink">{{ show(e) }}</dd>
                    </div>
                </dl>
            </Panel>

            <Panel :title="t('admin.overrides')">
                <ul v-if="overrides.length" class="mb-4 divide-y divide-rule">
                    <li v-for="o in overrides" :key="o.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-1 text-sm">
                        <p class="min-w-0">
                            <span class="text-ink-2">{{ o.label }}</span>
                            <span class="figure ms-2 font-medium text-ink">{{ show({ is_limit: typeof o.value !== 'boolean', value: o.value }) }}</span>
                            <span v-if="o.reason" class="ms-2 text-ink-2">{{ o.reason }}</span>
                        </p>
                        <RowAction tone="error" @click="removeOverride(o)">{{ t('common.delete') }}</RowAction>
                    </li>
                </ul>
                <form class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_12rem_1fr_auto] lg:items-end" @submit.prevent="saveOverride">
                    <FormField for="override-key" :label="t('admin.override_key')">
                        <SelectInput id="override-key" v-model="overrideForm.key"><option v-for="k in entitlement_keys" :key="k.key" :value="k.key">{{ k.label }}</option></SelectInput>
                    </FormField>
                    <FormField for="override-value" :label="t('admin.override_value')" :error="overrideForm.errors.value">
                        <SelectInput v-if="!selectedIsLimit()" id="override-value" v-model="overrideForm.value"><option value="1">{{ t('admin.on') }}</option><option value="0">{{ t('admin.off') }}</option></SelectInput>
                        <TextInput v-else id="override-value" v-model="overrideForm.value" type="number" min="0" class="block w-full" />
                    </FormField>
                    <FormField for="override-reason" :label="t('admin.override_reason')" :error="overrideForm.errors.reason">
                        <TextInput id="override-reason" v-model="overrideForm.reason" class="block w-full" />
                    </FormField>
                    <PrimaryButton :disabled="overrideForm.processing">{{ t('admin.override_add') }}</PrimaryButton>
                </form>
            </Panel>

            <Panel :title="t('admin.members')" flush>
                <ul class="divide-y divide-rule">
                    <li v-for="m in members" :key="m.user_id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-6 sm:px-6">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-ink">{{ m.name }}</p>
                            <p class="break-all text-sm text-ink-2">{{ m.email }}</p>
                        </div>
                        <p class="flex items-center gap-2 text-sm text-ink-2">{{ m.role }}<StatusChip v-if="m.status !== 'active'" tone="muted">{{ t('members.disabled') }}</StatusChip></p>
                        <div class="-ms-3 sm:ms-0"><RowAction v-if="m.status === 'active'" @click="impersonate(m)">{{ t('admin.impersonate') }}</RowAction></div>
                    </li>
                </ul>
            </Panel>

            <Panel v-if="log.length" :title="t('admin.log')" flush>
                <ul class="divide-y divide-rule">
                    <li v-for="(l, i) in log" :key="i" class="flex flex-col gap-0.5 px-4 py-2 text-sm sm:flex-row sm:gap-6 sm:px-6">
                        <span class="figure shrink-0 text-ink-2">{{ l.at }}</span><span class="min-w-0 break-words text-ink">{{ l.action }}</span>
                    </li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
