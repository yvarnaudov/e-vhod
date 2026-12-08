<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import BuildingModal from '@/Components/Buildings/BuildingModal.vue';
import { EDIT_BUILDING_EVENT } from '@/Components/Buildings/editBuilding';
import { t } from '@/i18n';

// The sidebar's building chooser: staff always work in one building. The panel lists them (searchable once there are many),
// each option carries its own edit button (part of the same row), and "add" sits at the bottom. Adding and editing happen in a modal, on the page the member is on.
const page = usePage();
const buildings = computed(() => page.props.buildingSwitcher?.options ?? []);
const activeId = computed(() => page.props.buildingSwitcher?.active ?? '');
const active = computed(() => buildings.value.find((b) => b.id === activeId.value) ?? null);
const can = computed(() => page.props.buildingSwitcher?.can ?? { manage: false, add: false });
const limitMessage = computed(() => page.props.buildingSwitcher?.limit_message ?? null);
const searchable = computed(() => buildings.value.length > 5);

const root = ref(null);
const trigger = ref(null);
const search = ref('');
const open = ref(false);
const editing = ref(null);
const modal = ref(false);

const shown = computed(() => {
    const q = search.value.trim().toLowerCase();

    return q ? buildings.value.filter((b) => `${b.name} ${b.address ?? ''}`.toLowerCase().includes(q)) : buildings.value;
});

const items = () => [...root.value.querySelectorAll('[data-building-item]:not([disabled])')];

const openPanel = async () => {
    open.value = true;
    search.value = '';
    await nextTick();
    (root.value.querySelector('[data-building-search]') ?? root.value.querySelector('[aria-current="true"]') ?? items()[0])?.focus();
};

const closePanel = (returnFocus = true) => {
    if (!open.value) return;
    open.value = false;
    if (returnFocus) trigger.value?.focus();
};

// A list stays where it is; a page about one record may belong to another building, so it goes to the dashboard.
const choose = (id) => {
    closePanel(false);
    if (id === activeId.value) return;

    const aboutOneRecord = Object.keys(route().params ?? {}).some((key) => !['tenant', 'type'].includes(key));
    router.post(route('tenant.active-building'), { building_id: id, to: aboutOneRecord ? 'dashboard' : 'here' }, { preserveState: false });
};

const modalTab = ref('basic');
const openModal = (building, tab = 'basic') => {
    editing.value = building;
    modalTab.value = tab;
    closePanel(false);
    modal.value = true;
};

const onKeydown = (event) => {
    if (event.key === 'Escape') {
        event.stopPropagation();
        closePanel();
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const list = items();
        const at = list.indexOf(document.activeElement);
        list[(at + (event.key === 'ArrowDown' ? 1 : -1) + list.length) % list.length]?.focus();
    }
};

const onOutside = (event) => open.value && !root.value?.contains(event.target) && closePanel(false);
// Another part of the page asks for the active building's modal on one of its tabs (editActiveBuilding, in editBuilding.js).
const onEditRequest = (event) => active.value && can.value.manage && openModal(active.value, event.detail?.tab ?? 'basic');
onMounted(() => {
    document.addEventListener('pointerdown', onOutside);
    window.addEventListener(EDIT_BUILDING_EVENT, onEditRequest);
});
onUnmounted(() => {
    document.removeEventListener('pointerdown', onOutside);
    window.removeEventListener(EDIT_BUILDING_EVENT, onEditRequest);
});

// Centred on the row (which is taller than the button) and in the body-text colour, so it reads as a button.
const iconButton = 'me-1 inline-flex size-10 shrink-0 items-center justify-center self-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper hover:text-accent';
</script>

<template>
    <div v-if="active || can.add" ref="root" class="relative shrink-0 px-3 py-3" @keydown="onKeydown">
        <button
            v-if="active"
            ref="trigger"
            type="button"
            class="flex min-h-11 w-full items-center gap-2 rounded-(--radius-field) border border-rule bg-paper-2 py-2 ps-4 pe-3 text-start transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-paper-3"
            :aria-label="`${t('nav.building')}: ${active.name}`"
            aria-haspopup="true"
            :aria-expanded="open"
            aria-controls="building-panel"
            @click="open ? closePanel() : openPanel()"
        >
            <span class="min-w-0 flex-1">
                <span class="block truncate text-[0.9375rem] font-semibold text-ink">{{ active.name }}</span>
                <span v-if="active.address" class="block truncate text-[0.8125rem] text-muted">{{ active.address }}</span>
            </span>
            <svg class="size-4 shrink-0 text-ink-2" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg>
        </button>

        <!-- An organization with no building yet: the one thing to do is add it. -->
        <button v-else type="button" class="flex min-h-11 w-full items-center justify-center rounded-md bg-primary px-3 text-sm font-medium text-on-primary transition-colors duration-(--dur-micro) hover:bg-primary-hover" @click="openModal(null)">{{ t('buildings.add') }}</button>

        <div
            v-if="open"
            id="building-panel"
            class="nav-scroll absolute inset-x-3 top-full z-10 mt-1 max-h-[70vh] overflow-y-auto rounded-(--radius-field) border border-rule bg-paper-2 shadow-lg"
        >
            <div v-if="searchable" class="border-b border-rule p-2">
                <input
                    v-model="search"
                    data-building-search
                    type="search"
                    :placeholder="t('nav.find_building')"
                    :aria-label="t('nav.find_building')"
                    class="h-10 w-full rounded-md text-sm placeholder:text-muted"
                />
            </div>

            <ul class="space-y-1 p-1">
                <li
                    v-for="b in shown"
                    :key="b.id"
                    class="flex items-stretch rounded-md transition-colors duration-(--dur-micro) hover:bg-paper-3 has-[:active]:bg-accent-tint-2"
                    :class="b.id === activeId ? 'bg-accent-tint-2' : ''"
                >
                    <button
                        type="button"
                        data-building-item
                        class="relative flex min-h-11 min-w-0 flex-1 items-center gap-2 rounded-md px-3 py-1.5 text-start"
                        :aria-current="b.id === activeId ? 'true' : undefined"
                        @click="choose(b.id)"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-semibold text-ink">{{ b.name }}</span>
                            <span v-if="b.address" class="block truncate text-[0.8125rem] text-muted">{{ b.address }}</span>
                        </span>
                    </button>
                    <button v-if="can.manage" type="button" data-building-item :class="iconButton" :aria-label="`${t('nav.edit_building')}: ${b.name}`" @click="openModal(b)">
                        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 4H6a2 2 0 00-2 2v12a2 2 0 002 2h12a2 2 0 002-2v-5M18.5 2.5a2.1 2.1 0 013 3L12 15l-4 1 1-4z" /></svg>
                    </button>
                </li>
                <li v-if="!shown.length" class="px-3 py-3 text-sm text-muted">{{ t('nav.no_building_found') }}</li>
            </ul>

            <div v-if="can.add || limitMessage" class="border-t border-rule p-1">
                <button v-if="can.add" type="button" data-building-item class="flex min-h-11 w-full items-center gap-2 rounded-md px-3 text-sm font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-accent-tint-2" @click="openModal(null)">
                    <svg class="size-4 shrink-0 text-muted" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M10 4v12M4 10h12" /></svg>
                    {{ t('buildings.add') }}
                </button>
                <p v-else class="px-3 py-2 text-[0.8125rem] text-muted">{{ limitMessage }}</p>
            </div>
        </div>

        <BuildingModal :show="modal" :building="editing" :tab="modalTab" @close="modal = false" />
    </div>
</template>
