<script setup>
import InputError from '@/Components/InputError.vue';
import MeetingLink from '@/Components/Assemblies/MeetingLink.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

// Who joined by the video conference, and whether their identity was established (ЗУЕС чл. 16, ал. 1: the conference must guarantee it, and the
// protocol records the participation). An owner who checks in from the portal, or a unit the manager marks «online» in the attendance, lands here.
const props = defineProps({ assembly: Object, units: Array, editable: Boolean });

const online = computed(() => props.units.filter((u) => u.present && u.via === 'online'));
const server = (u) => ({ verified: !!u.identity_verified, note: u.identity_note ?? '' });

// Rows nobody here touched follow the server (owners keep joining while the page is open); rows being edited keep what was typed.
const state = ref({});
let base = {};
watch(online, (rows) => {
    const next = {};
    for (const u of rows) {
        const local = state.value[u.id];
        next[u.id] = local && JSON.stringify(local) !== base[u.id] ? local : server(u);
    }
    base = Object.fromEntries(rows.map((u) => [u.id, JSON.stringify(server(u))]));
    state.value = next;
}, { immediate: true, deep: true });

const processing = ref(false);
const errors = () => usePage().props.errors;
const unverified = computed(() => online.value.filter((u) => !u.identity_verified).length);
const verifiedCount = computed(() => online.value.length - unverified.value);
const dirty = computed(() => online.value.some((u) => JSON.stringify(state.value[u.id]) !== base[u.id]));

const verifyAll = () => online.value.forEach((u) => { state.value[u.id].verified = true; });
const save = () => {
    processing.value = true;
    router.put(
        route('tenant.assemblies.online-participants', { assembly: props.assembly.id }),
        { entries: online.value.map((u) => ({ unit_id: u.id, verified: state.value[u.id].verified, note: state.value[u.id].note || null })) },
        { preserveScroll: true, onFinish: () => (processing.value = false) },
    );
};

const who = (u) => u.attendee_name || u.owners.map((o) => o.name).join(', ');
</script>

<template>
    <Panel :title="t('assemblies.online_title')">
        <template v-if="online.length" #actions>
            <p class="figure text-sm" :class="unverified ? 'text-warn-ink' : 'text-success-ink'">{{ t('assemblies.online_count', { n: online.length, m: verifiedCount }) }}</p>
        </template>

        <div v-if="assembly.meeting_url" class="mb-4"><MeetingLink :url="assembly.meeting_url" :note="assembly.meeting_note" /></div>
        <p v-else-if="editable" class="mb-4 rounded-md bg-paper-3 px-3 py-2 text-sm text-ink-2">{{ t('assemblies.video_missing') }}</p>

        <p v-if="!online.length" class="text-sm text-ink-2">{{ t('assemblies.online_none') }}</p>

        <template v-else>
            <p v-if="unverified && editable" class="mb-3 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">{{ t('assemblies.online_unverified', { n: unverified }) }}</p>

            <ul class="divide-y divide-rule border-t border-rule">
                <li v-for="u in online" :key="u.id" class="grid gap-2 py-3 sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)] sm:items-start sm:gap-4" :class="{ 'bg-success-tint': state[u.id]?.verified && !editable }">
                    <div class="min-w-0">
                        <p class="font-medium text-ink">{{ u.label }}</p>
                        <p v-if="who(u)" class="text-sm text-ink-2">{{ who(u) }}</p>
                        <p v-if="u.arrived_at" class="figure text-[0.8125rem] text-muted">{{ t('assemblies.joined_at') }} {{ fdate(u.arrived_at) }}</p>
                    </div>
                    <div class="min-w-0 space-y-2" v-if="state[u.id]">
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:min-h-8"><input v-model="state[u.id].verified" type="checkbox" :disabled="!editable" class="size-5 rounded" />{{ t('assemblies.identity_ok') }}</label>
                        <input v-if="editable && state[u.id].verified" v-model="state[u.id].note" type="text" maxlength="255" :placeholder="t('assemblies.identity_note_ph')" :aria-label="t('assemblies.identity_note')" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10" />
                        <p v-else-if="state[u.id].note" class="text-sm text-ink-2">{{ state[u.id].note }}</p>
                        <p v-if="u.identity_verified" class="text-[0.8125rem] text-muted">{{ t('assemblies.identity_by', { name: u.identity_verified_by ?? '—', at: fdate(u.identity_verified_at) }) }}</p>
                    </div>
                </li>
            </ul>

            <div v-if="editable" class="mt-3 flex flex-col gap-3 border-t border-rule pt-3 sm:flex-row sm:items-center">
                <PrimaryButton type="button" :disabled="processing || !dirty" @click="save">{{ t('assemblies.online_save') }}</PrimaryButton>
                <SecondaryButton v-if="unverified" type="button" @click="verifyAll">{{ t('assemblies.verify_all') }}</SecondaryButton>
                <InputError :message="errors().identity || errors().assembly" />
            </div>
        </template>

        <p class="mt-4 text-[0.8125rem] text-muted">{{ t('assemblies.video_law') }}</p>
    </Panel>
</template>
