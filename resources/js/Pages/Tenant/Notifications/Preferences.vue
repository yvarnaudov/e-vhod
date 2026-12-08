<script setup>
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DevicePanel from '@/Components/Notifications/DevicePanel.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ matrix: Object, categories: Array, mail_available: Boolean, push: Object });

const form = useForm({ preferences: JSON.parse(JSON.stringify(props.matrix)) });
useLeaveGuard(form);
const submit = () => form.put(route('tenant.notifications.preferences.update'), { preserveScroll: true });
</script>

<template>
    <Head :title="t('notifications.preferences')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.notifications.index')" :back-label="t('notifications.title')">{{ t('notifications.preferences') }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <DevicePanel :push="push" class="mb-4 sm:mb-6" />

            <form novalidate @submit.prevent="submit">
                <Panel>
                    <p class="text-sm text-ink-2">{{ t('notifications.preferences_intro') }}</p>
                    <p v-if="!mail_available" class="mt-3 rounded-md bg-warn-tint p-3 text-sm text-warn-ink">{{ t('notifications.mail_unavailable') }}</p>
                    <ul class="mt-2 divide-y divide-rule">
                        <li v-for="c in categories" :key="c.key" class="flex flex-col gap-2 py-4 sm:flex-row sm:items-center sm:gap-6">
                            <div class="min-w-0 grow"><p class="font-medium text-ink">{{ c.label }}</p><p class="text-[0.8125rem] text-muted">{{ c.hint }}</p></div>
                            <!-- one under the other, in a column of the same width on every row, so the boxes line up down the page -->
                            <div class="flex shrink-0 flex-col sm:w-56">
                                <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.preferences[c.key].in_app" type="checkbox" class="size-5 rounded" />{{ t('notifications.in_app') }}</label>
                                <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.preferences[c.key].mail" type="checkbox" class="size-5 rounded" />{{ t('notifications.mail') }}</label>
                                <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.preferences[c.key].push" type="checkbox" class="size-5 rounded" />{{ t('notifications.push') }}</label>
                            </div>
                        </li>
                    </ul>
                </Panel>
                <FormActions><PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton></FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
