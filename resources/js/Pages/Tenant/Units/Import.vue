<script setup>
import FileInput from '@/Components/FileInput.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ buildings: Array, building_id: String, preview: Object });

const form = useForm({ building_id: props.building_id ?? props.buildings[0]?.id ?? '', file: null });

const upload = () => form.post(route('tenant.units.import.preview'), { forceFormData: true });

const commit = () => router.post(route('tenant.units.import.commit'), { building_id: props.building_id, token: props.preview.token });
</script>

<template>
    <Head :title="t('import.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.units.index')" :back-label="t('units.title')">{{ t('import.title') }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel>
                <p class="text-sm text-ink-2">{{ t('import.intro') }}</p>
                <a :href="route('tenant.units.import.template')" class="mt-2 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-8">{{ t('import.download_template') }}</a>

                <form class="mt-2 grid gap-4 sm:grid-cols-3" @submit.prevent="upload">
                    <FormField for="file" :label="t('import.file')" :error="form.errors.file" class="sm:col-span-3">
                        <FileInput id="file" accept=".csv,.txt,text/csv" required v-model="form.file" />
                    </FormField>
                    <div class="sm:col-span-3"><PrimaryButton :disabled="form.processing" class="w-full sm:w-auto">{{ t('import.preview') }}</PrimaryButton></div>
                </form>
            </Panel>

            <Panel v-if="preview">
                <p v-if="preview.file_error" class="rounded-md bg-error-tint px-3 py-2 text-sm text-error" role="alert">{{ preview.file_error }}</p>

                <template v-else>
                    <p class="text-sm text-ink">{{ t('import.summary', { rows: preview.rows.length, errors: preview.error_count }) }}</p>
                    <p v-if="preview.new_entrances.length" class="mt-1 text-sm text-ink-2">{{ t('import.new_entrances', { list: preview.new_entrances.join(', ') }) }}</p>
                    <p class="mt-1 text-sm text-ink-2">{{ t('import.parts_sum', { sum: preview.ideal_parts_sum, total: preview.building_total }) }}</p>

                    <div class="-mx-4 mt-4 overflow-x-auto sm:-mx-6">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <thead class="bg-paper-3 text-left text-ink-2">
                                <tr>
                                    <th scope="col" class="px-3 py-2 font-medium first:ps-4 sm:first:ps-6">{{ t('import.line') }}</th>
                                    <th scope="col" class="px-3 py-2 font-medium">{{ t('units.entrance') }}</th>
                                    <th scope="col" class="px-3 py-2 font-medium">{{ t('units.type') }}</th>
                                    <th scope="col" class="px-3 py-2 font-medium">{{ t('units.number') }}</th>
                                    <th scope="col" class="px-3 py-2 font-medium">{{ t('units.floor') }}</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('units.area') }}</th>
                                    <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('units.ideal_parts') }}</th>
                                    <th scope="col" class="px-3 py-2 font-medium">{{ t('units.owners') }}</th>
                                    <th scope="col" class="px-3 py-2 font-medium last:pe-4 sm:last:pe-6">{{ t('import.status') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-rule">
                                <tr v-for="row in preview.rows" :key="row.line" :class="row.errors.length ? 'bg-error-tint' : ''">
                                    <td class="figure px-3 py-2 text-ink-2 first:ps-4 sm:first:ps-6">{{ row.line }}</td>
                                    <td class="px-3 py-2">{{ row.data.entrance }}</td>
                                    <td class="px-3 py-2">{{ row.data.type }}</td>
                                    <td class="px-3 py-2 font-medium">{{ row.data.number }}</td>
                                    <td class="figure px-3 py-2">{{ row.data.floor }}</td>
                                    <td class="figure px-3 py-2 text-right">{{ row.data.area }}</td>
                                    <td class="figure px-3 py-2 text-right">{{ row.data.ideal_parts }}</td>
                                    <td class="px-3 py-2">{{ row.data.owner_name || row.data.owner_email }}</td>
                                    <td class="px-3 py-2 last:pe-4 sm:last:pe-6">
                                        <StatusChip v-if="!row.errors.length" tone="success">{{ t('import.ok') }}</StatusChip>
                                        <ul v-else class="list-disc ps-4 text-error"><li v-for="e in row.errors" :key="e">{{ e }}</li></ul>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                        <PrimaryButton v-if="preview.can_commit" type="button" @click="commit">{{ t('import.commit') }}</PrimaryButton>
                        <SecondaryLink :href="route('tenant.units.import', { building: building_id })">{{ t('import.try_again') }}</SecondaryLink>
                    </div>
                </template>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
