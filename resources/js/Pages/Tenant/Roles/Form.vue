<script setup>
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ask } from '@/confirm';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ role: Object, permissions: Array });
const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.roles.destroy', { role: props.role.id })));

const form = useForm({
    name: props.role?.name ?? '',
    description: props.role?.description ?? '',
    permissions: props.role?.permissions ?? [],
});
useLeaveGuard(form);

const locked = props.role?.locked ?? false;
const title = props.role ? t('roles.edit') : t('roles.add');

const groups = computed(() => Object.entries(Object.groupBy(props.permissions, (p) => p.group)));

const submit = () =>
    props.role ? form.put(route('tenant.roles.update', { role: props.role.id })) : form.post(route('tenant.roles.store'));
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.roles.index')" :back-label="t('roles.title')">
                {{ title }}
                <template v-if="role && !role.is_system" #actions><RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="locked" class="mb-4 rounded-lg bg-warn-tint p-4 text-sm text-warn-ink">{{ t('roles.locked') }}</p>

            <form novalidate @submit.prevent="submit">
                <Panel>
                    <div class="space-y-4">
                        <FormField for="name" :label="t('roles.name')" :error="form.errors.name"><TextInput id="name" class="block w-full" v-model="form.name" :disabled="locked || role?.is_system" required /></FormField>
                        <FormField for="description" :label="t('roles.description')" :error="form.errors.description"><TextInput id="description" class="block w-full" v-model="form.description" :disabled="locked" /></FormField>

                        <fieldset :disabled="locked">
                            <legend class="mb-2 text-sm font-medium text-ink">{{ t('roles.permissions') }}</legend>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div v-for="[group, items] in groups" :key="group" class="rounded-md border border-rule p-3">
                                    <p class="mb-1 text-sm font-semibold text-ink">{{ t(`roles.groups.${group}`) }}</p>
                                    <label v-for="p in items" :key="p.value" class="flex min-h-11 items-center gap-3 text-sm text-ink sm:min-h-9">
                                        <input type="checkbox" class="size-5 shrink-0 rounded" :value="p.value" v-model="form.permissions" />
                                        {{ p.label }}
                                    </label>
                                </div>
                            </div>
                            <InputError class="mt-2" :message="form.errors.permissions" />
                        </fieldset>
                    </div>
                </Panel>

                <FormActions>
                    <SecondaryLink :href="route('tenant.roles.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton v-if="!locked" :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
