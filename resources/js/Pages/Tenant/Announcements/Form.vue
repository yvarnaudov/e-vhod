<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ announcement: Object, buildings: Array, entrances: Array, defaults: Object, organization_wide: Boolean });

// Staff work in one building (the switcher's), so a new announcement goes to it, or to one of its entrances; the only other choice is
// every building of the organization.
const here = usePage().props.buildingSwitcher?.active ?? props.buildings[0]?.id ?? '';

const form = useForm({
    building_id: props.announcement ? (props.announcement.building_id ?? '') : (props.defaults?.building ?? here),
    entrance_id: props.announcement?.entrance_id ?? '',
    title: props.announcement?.title ?? '',
    body: props.announcement?.body ?? '',
    pinned: props.announcement?.pinned ?? false,
    publish_at: props.announcement?.publish_at ?? '',
    expires_at: props.announcement?.expires_at ?? '',
    notify_by_email: props.announcement?.notify_by_email ?? false,
});
useLeaveGuard(form);
const wide = computed({
    get: () => !form.building_id,
    set: (on) => { form.building_id = on ? '' : props.announcement?.building_id || here; form.entrance_id = ''; },
});

const entrances = computed(() => props.entrances.filter((e) => e.building_id === form.building_id));
const title = props.announcement ? t('announcements.edit') : t('announcements.add');
const submit = () => {
    form.transform((d) => ({ ...d, building_id: d.building_id || null, entrance_id: d.entrance_id || null, publish_at: d.publish_at || null, expires_at: d.expires_at || null }));
    return props.announcement ? form.put(route('tenant.announcements.update', { announcement: props.announcement.id })) : form.post(route('tenant.announcements.store'));
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="announcement ? route('tenant.announcements.show', { announcement: announcement.id }) : route('tenant.announcements.index')" :back-label="announcement ? announcement.title : t('announcements.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div v-if="organization_wide" class="sm:self-end">
                            <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input id="building_id" v-model="wide" type="checkbox" class="size-5 rounded" />{{ t('announcements.organization_wide') }}</label>
                            <InputError :message="form.errors.building_id" />
                        </div>
                        <FormField for="entrance_id" :label="t('announcements.entrance')" :error="form.errors.entrance_id">
                            <SelectInput id="entrance_id" v-model="form.entrance_id" :disabled="!form.building_id" class="disabled:bg-paper-3 disabled:text-muted"><option value="">{{ t('announcements.whole_building') }}</option><option v-for="e in entrances" :key="e.id" :value="e.id">{{ e.name }}</option></SelectInput>
                        </FormField>
                        <FormField for="title" :label="t('announcements.heading')" :error="form.errors.title" class="sm:col-span-2"><TextInput id="title" class="block w-full" v-model="form.title" required /></FormField>
                        <FormField for="body" :label="t('announcements.body')" :error="form.errors.body" class="sm:col-span-2"><textarea id="body" rows="8" v-model="form.body" required class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                        <FormField for="publish_at" :label="t('announcements.publish_at')" :error="form.errors.publish_at"><DateInput id="publish_at" type="datetime-local" class="block w-full" v-model="form.publish_at" /></FormField>
                        <FormField for="expires_at" :label="t('announcements.expires_at')" :error="form.errors.expires_at"><DateInput id="expires_at" type="datetime-local" class="block w-full" v-model="form.expires_at" /></FormField>
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.pinned" type="checkbox" class="size-5 rounded" />{{ t('announcements.pinned') }}</label>
                        <div>
                            <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.notify_by_email" type="checkbox" class="size-5 rounded" />{{ t('announcements.notify') }}</label>
                            <p class="text-[0.8125rem] text-muted">{{ t('announcements.notify_hint') }}</p>
                            <InputError :message="form.errors.notify_by_email" />
                        </div>
                    </div>
                </Panel>
                <FormActions>
                    <SecondaryLink :href="route('tenant.announcements.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
