<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import DrawerForm from '@/Components/DrawerForm.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import EntrancesPanel from '@/Components/Buildings/EntrancesPanel.vue';
import OfficersPanel from '@/Components/Buildings/OfficersPanel.vue';
import RegistryPanel from '@/Components/Buildings/RegistryPanel.vue';
import UnitTypesPanel from '@/Components/Buildings/UnitTypesPanel.vue';
import { clone, removedIds } from '@/drafts';
import { t } from '@/i18n';

// Adds or edits one building without leaving the page the member is on: a panel on the right half of the screen (all of it on a phone).
// `building` is the one being edited, null = a new one. `tab` is the one it opens on (another page can send the member straight to,
// say, the registry); 'basic' when that tab is not there.
//
// Every tab edits one draft and one "Save" in the footer writes all of it at once (DrawerForm; BuildingEditor on the server). A section
// is sent only once it has been loaded, so what was never shown is never touched; of a list, the rows taken away are named.
const props = defineProps({ show: Boolean, building: { type: Object, default: null }, tab: { type: String, default: 'basic' } });
const emit = defineEmits(['close']);

const blank = { name: '', address: '', city: '', postal_code: '', notes: '' };
const SECTIONS = ['registry', 'entrances', 'officers', 'unit_types'];
const valuesOf = (b) => Object.fromEntries(Object.keys(blank).map((key) => [key, b?.[key] ?? blank[key]]));

const form = useForm({ ...blank, ...Object.fromEntries(SECTIONS.map((s) => [s, null])) });
const tab = ref('basic');
const page = usePage();
const hasTypesTab = computed(() => page.props.buildingSwitcher?.can?.unit_types ?? false);
// Entrances, officers and the registry belong to one building, so they appear only when an existing one is edited.
const hasStructureTabs = computed(() => !!props.building && (page.props.buildingSwitcher?.can?.manage ?? false));
const tabs = computed(() => [
    { key: 'basic', label: t('buildings.tab_basic') },
    ...(hasStructureTabs.value ? [{ key: 'entrances', label: t('buildings.tab_entrances') }, { key: 'officers', label: t('buildings.tab_officers') }] : []),
    ...(hasTypesTab.value ? [{ key: 'types', label: t('buildings.tab_unit_types') }] : []),
    ...(hasStructureTabs.value ? [{ key: 'registry', label: t('buildings.tab_registry') }] : []), // the last: it is the rarest and the longest
]);

// The server names an error by where it is (`entrances.2.name`), so each tab knows whether it holds one.
const tabOf = (key) => ({ registry: 'registry', entrances: 'entrances', officers: 'officers', unit_types: 'types' })[key.split('.')[0]] ?? 'basic';
const tabsWithErrors = computed(() => new Set(Object.keys(form.errors).map(tabOf)));

// Left and right arrows move between the tabs, as on any tab strip.
const onTabKey = (event) => {
    const at = tabs.value.findIndex((x) => x.key === tab.value);
    const next = { ArrowRight: at + 1, ArrowLeft: at - 1 }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    tab.value = tabs.value[(next + tabs.value.length) % tabs.value.length].key;
    nextTick(() => document.getElementById(`b-tab-${tab.value}`)?.focus());
};
const first = ref(null);
const title = computed(() => (props.building ? t('buildings.edit') : t('buildings.add')));

// A section's loaded value is both what the tab shows and what "unchanged" means for it.
const loaded = {};
const setSection = (key, value) => {
    loaded[key] = clone(value);
    form.defaults(key, clone(value));
    form[key] = clone(value);
};

// What the entrances, officers and registry tabs show for one building, fetched when the modal opens and again after a save.
const details = ref(null);
const detailsFailed = ref(false);
const loadDetails = async () => {
    if (!hasStructureTabs.value) return;
    detailsFailed.value = false;
    try {
        const response = await fetch(route('tenant.buildings.details', { building: props.building.id }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!response.ok) throw new Error(String(response.status));
        const data = await response.json();
        details.value = data;
        const r = data.registry;
        setSection('registry', {
            cadastre_id: r.cadastre_id ?? '', bulstat: r.bulstat ?? '', board_email: r.board_email ?? '', registry_code: r.registry_code ?? '', registered_on: r.registered_on ?? '', registry_submitted_on: r.registry_submitted_on ?? '', registry_submitted_no: r.registry_submitted_no ?? '',
            professional_manager: r.professional_manager, manager_contract_from: r.manager_contract_from ?? '', manager_contract_to: r.manager_contract_to ?? '',
        });
        setSection('entrances', data.entrances.map((e) => ({ id: e.id, name: e.name, floors_count: e.floors_count ?? '', has_elevator: e.has_elevator, units_count: e.units_count })));
        setSection('officers', data.officers.map((o) => ({ id: o.id, person_name: o.person.name, position: o.position, valid_from: o.valid_from ?? '', valid_to: o.valid_to ?? '' })));
    } catch {
        detailsFailed.value = details.value === null;
    }
};

// The kinds of unit belong to the organization; the `unitTypes` prop is only fetched when asked for (it is optional on every page).
const typesFailed = ref(false);
const loadTypes = () => {
    if (!hasTypesTab.value) return;
    typesFailed.value = false;
    router.reload({
        only: ['unitTypes'],
        onSuccess: () => setSection('unit_types', (page.props.unitTypes ?? []).map((x) => ({ id: x.id, name: x.name, used: x.used, in_schedules: x.in_schedules }))),
        onError: () => (typesFailed.value = form.unit_types === null),
        onFinish: () => (typesFailed.value = form.unit_types === null),
    });
};

// Every opening starts from the building's own values (or empty), with no errors and no draft left over from the last one.
watch(() => props.show, (open) => {
    if (!open) return;
    details.value = null;
    form.defaults({ ...valuesOf(props.building), ...Object.fromEntries(SECTIONS.map((s) => [s, null])) }).reset();
    form.clearErrors();
    tab.value = tabs.value.some((x) => x.key === props.tab) ? props.tab : 'basic';
    loadDetails();
    loadTypes();
    nextTick(() => first.value?.focus?.());
});

// A page about one record may belong to another building, so a new (now active) building sends the member to the dashboard.
const aboutOneRecord = () => Object.keys(route().params ?? {}).some((key) => !['tenant', 'type'].includes(key));

// Only what was loaded goes to the server; the display-only parts of a row (how many units an entrance has…) are dropped there.
const LISTS = ['entrances', 'officers', 'unit_types'];
const payload = (data) => ({
    ...Object.fromEntries(Object.entries(data).filter(([key, value]) => !(SECTIONS.includes(key) && value === null))),
    removed: Object.fromEntries(LISTS.filter((key) => data[key] !== null).map((key) => [key, removedIds(loaded[key], data[key])])),
});

// After a save the tab with an error comes forward, unless the one open already has one.
const showErrors = () => {
    if (tabsWithErrors.value.has(tab.value)) return;
    tab.value = tabs.value.find((x) => tabsWithErrors.value.has(x.key))?.key ?? tab.value;
};

const submit = () => {
    if (props.building) {
        form.transform(payload).put(route('tenant.buildings.update', { building: props.building.id }), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => emit('close'),
            onError: () => nextTick(showErrors),
        });
    } else {
        form.transform((d) => ({ ...payload(d), to: aboutOneRecord() ? 'dashboard' : 'here' })).post(route('tenant.buildings.store'), { preserveScroll: true, preserveState: 'errors', onSuccess: () => emit('close'), onError: () => nextTick(showErrors) });
    }
};

const field = 'mt-1 block w-full';
</script>

<template>
    <DrawerForm :show="show" :title="title" :dirty="form.isDirty" :processing="form.processing" @close="emit('close')" @submit="submit">
        <template v-if="tabs.length > 1" #tabs>
            <div role="tablist" class="-mb-px flex gap-1 overflow-x-auto" @keydown="onTabKey">
                <button
                    v-for="x in tabs"
                    :id="`b-tab-${x.key}`"
                    :key="x.key"
                    type="button"
                    role="tab"
                    :aria-selected="tab === x.key"
                    :aria-controls="`b-panel-${x.key}`"
                    :tabindex="tab === x.key ? 0 : -1"
                    class="inline-flex min-h-11 shrink-0 items-center gap-1.5 border-b-2 px-3 text-sm font-medium whitespace-nowrap transition-colors duration-(--dur-micro)"
                    :class="tab === x.key ? 'border-accent text-ink' : 'border-transparent text-ink-2 hover:text-ink'"
                    @click="tab = x.key"
                >
                    {{ x.label }}
                    <span v-if="tabsWithErrors.has(x.key)" class="size-2 rounded-full bg-error" role="img" :aria-label="t('buildings.tab_has_errors')"></span>
                </button>
            </div>
        </template>

        <div id="b-panel-basic" v-show="tab === 'basic'" class="grid content-start gap-4 sm:grid-cols-6" :role="tabs.length > 1 ? 'tabpanel' : undefined" :aria-labelledby="tabs.length > 1 ? 'b-tab-basic' : undefined">
            <div class="sm:col-span-6">
                <InputLabel for="b-name" :value="t('buildings.name')" />
                <TextInput id="b-name" ref="first" :class="field" v-model="form.name" required />
                <InputError class="mt-1" :message="form.errors.name" />
            </div>
            <div class="sm:col-span-6">
                <InputLabel for="b-address" :value="t('buildings.address')" />
                <TextInput id="b-address" :class="field" v-model="form.address" required />
                <InputError class="mt-1" :message="form.errors.address" />
            </div>
            <div class="sm:col-span-3">
                <InputLabel for="b-city" :value="t('buildings.city')" />
                <TextInput id="b-city" :class="field" v-model="form.city" />
                <InputError class="mt-1" :message="form.errors.city" />
            </div>
            <div class="sm:col-span-3">
                <InputLabel for="b-postal" :value="t('buildings.postal_code')" />
                <TextInput id="b-postal" :class="field" v-model="form.postal_code" />
                <InputError class="mt-1" :message="form.errors.postal_code" />
            </div>
            <div class="sm:col-span-6">
                <InputLabel for="b-notes" :value="t('buildings.notes')" />
                <textarea id="b-notes" rows="3" v-model="form.notes" class="mt-1 block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                <InputError class="mt-1" :message="form.errors.notes" />
            </div>
        </div>

        <div v-if="tab === 'entrances' && building" id="b-panel-entrances" role="tabpanel" aria-labelledby="b-tab-entrances">
            <EntrancesPanel :form="form" :failed="detailsFailed" @retry="loadDetails" />
        </div>

        <div v-if="tab === 'officers' && building" id="b-panel-officers" role="tabpanel" aria-labelledby="b-tab-officers">
            <OfficersPanel :form="form" :details="details" :failed="detailsFailed" @retry="loadDetails" />
        </div>

        <div v-if="tab === 'registry' && building" id="b-panel-registry" role="tabpanel" aria-labelledby="b-tab-registry">
            <RegistryPanel :form="form" :details="details" :failed="detailsFailed" :building="building" @retry="loadDetails" />
        </div>

        <div v-if="tab === 'types'" id="b-panel-types" role="tabpanel" aria-labelledby="b-tab-types">
            <UnitTypesPanel :form="form" :failed="typesFailed" @retry="loadTypes" />
        </div>
    </DrawerForm>
</template>

