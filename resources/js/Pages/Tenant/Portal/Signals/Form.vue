<script setup>
import FileInput from '@/Components/FileInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FormActions from '@/Components/FormActions.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ units: Array, buildings: Array, categories: Array, open_signals: { type: Array, default: () => [] } });

const form = useForm({
    building_id: props.buildings.length === 1 ? props.buildings[0].id : '',
    unit_id: '', category: 'other', title: '', description: '', location: '', photos: [],
});
useLeaveGuard(form);

// Already reported and still open in the chosen building (all of them until one is chosen): perhaps the thing is already known.
const openHere = computed(() => props.open_signals.filter((x) => !form.building_id || x.building_id === form.building_id));
const unitsInBuilding = computed(() => props.units.filter((u) => u.building_id === form.building_id));
const submit = () => form.transform((d) => ({ ...d, unit_id: d.unit_id || null })).post(route('tenant.portal.signals.store'), { forceFormData: true });

const text = 'block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
</script>

<template>
    <Head :title="t('portal.signal_form')" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="route('tenant.portal.signals.index')" :back-label="t('portal.signals_title')">{{ t('portal.signal_form') }}</PageHeader></template>

        <form novalidate class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8" @submit.prevent="submit">
            <Panel v-if="openHere.length" :title="t('portal.signal_already')">
                <p class="-mt-1 mb-2 text-sm text-ink-2">{{ t('portal.signal_already_hint') }}</p>
                <ul class="divide-y divide-rule">
                    <li v-for="x in openHere" :key="x.id" class="flex items-center justify-between gap-3 py-2.5">
                        <div class="min-w-0">
                            <Link :href="route('tenant.portal.signals.show', { signal: x.id })" class="font-medium text-link break-words hover:underline">{{ x.title }}</Link>
                            <p class="text-[0.8125rem] text-muted"><span>{{ x.category_label }}</span> · <span class="figure">{{ x.at }}</span></p>
                        </div>
                        <StatusChip tone="warn">{{ x.status_label }}</StatusChip>
                    </li>
                </ul>
            </Panel>

            <Panel>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField v-if="buildings.length > 1" for="s-building" :label="t('portal.signal_building')" :error="form.errors.building_id">
                        <SelectInput id="s-building" v-model="form.building_id" required @change="form.unit_id = ''">
                            <option value="" disabled>{{ t('common.choose') }}</option>
                            <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </SelectInput>
                    </FormField>
                    <FormField for="s-unit" :label="t('portal.signal_unit')" :error="form.errors.unit_id">
                        <SelectInput id="s-unit" v-model="form.unit_id">
                            <option value="">{{ t('portal.signal_common') }}</option>
                            <option v-for="u in unitsInBuilding" :key="u.id" :value="u.id">{{ u.label }}</option>
                        </SelectInput>
                    </FormField>
                    <FormField for="s-category" :label="t('portal.signal_category')" :error="form.errors.category" :class="buildings.length > 1 ? 'sm:col-span-2' : ''">
                        <SelectInput id="s-category" v-model="form.category"><option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option></SelectInput>
                    </FormField>
                    <FormField for="s-title" :label="t('portal.signal_title')" :error="form.errors.title" class="sm:col-span-2">
                        <input id="s-title" v-model="form.title" required maxlength="255" :class="text" />
                    </FormField>
                    <FormField for="s-description" :label="t('portal.signal_description')" :error="form.errors.description" class="sm:col-span-2">
                        <textarea id="s-description" v-model="form.description" rows="4" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                    </FormField>
                    <FormField for="s-location" :label="t('portal.signal_location')" class="sm:col-span-2">
                        <input id="s-location" v-model="form.location" maxlength="255" :class="text" />
                    </FormField>
                    <FormField for="s-photos" :label="t('portal.signal_photos')" :error="form.errors.photos || form.errors['photos.0']" class="sm:col-span-2">
                        <FileInput id="s-photos" accept="image/jpeg,image/png" multiple :model-value="form.photos" @update:model-value="(files) => (form.photos = files.slice(0, 3))" />
                    </FormField>
                </div>
            </Panel>

            <FormActions>
                <SecondaryLink :href="route('tenant.portal.signals.index')">{{ t('common.cancel') }}</SecondaryLink>
                <PrimaryButton :disabled="form.processing">{{ t('portal.signal_send') }}</PrimaryButton>
            </FormActions>
        </form>
    </AuthenticatedLayout>
</template>
