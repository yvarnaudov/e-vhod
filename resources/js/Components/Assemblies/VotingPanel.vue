<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputError from '@/Components/InputError.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { router, usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ assemblyId: String, item: Object, units: Array, votes: Object, choices: Array, editable: Boolean });

const state = ref(Object.fromEntries(props.units.map((u) => [u.id, props.votes?.[u.id] ?? ''])));
const processing = ref(false);
const errors = () => usePage().props.errors;

const save = () => {
    processing.value = true;
    (props.item.excluded_unit_ids ?? []).forEach((id) => delete state.value[id]); // the person a removal is about does not vote
    router.put(
        route('tenant.assemblies.votes', { assembly: props.assemblyId, item: props.item.id }),
        { votes: Object.fromEntries(Object.entries(state.value).map(([unit, choice]) => [unit, choice || null])) },
        { preserveScroll: true, onFinish: () => (processing.value = false) },
    );
};

// Units can become present while this panel is already on screen (the attendance is saved on the same page, owners check in from the portal),
// and owners vote from the portal: give each new unit its saved vote (or none), and let fields nobody here has touched follow the server.
let base = { ...props.votes };
watch(() => [props.units, props.votes], () => {
    props.units.forEach((u) => {
        if (!(u.id in state.value) || state.value[u.id] === (base[u.id] ?? '')) state.value[u.id] = props.votes?.[u.id] ?? '';
    });
    base = { ...props.votes };
}, { deep: true });

// Quick actions for the common "everybody present agrees" case.
const setAll = (choice) => props.units.forEach((u) => (state.value[u.id] = choice));
const tone = { informational: 'muted', adopted: 'success', rejected: 'error', pending: 'warn', no_decision: 'neutral' };
const pct = (v) => `${Number(v ?? 0).toFixed(2)} %`;
</script>

<template>
    <div class="rounded-md border border-rule p-3 sm:p-4">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="vote-title font-semibold text-ink"><span class="figure">{{ item.position }}.</span> {{ item.title }}</p>
                <p class="text-[0.8125rem] text-muted">{{ item.decision_label }}</p>
                <p v-if="item.proposal_text" class="mt-1 text-sm text-ink-2">{{ item.proposal_text }}</p>
            </div>
            <StatusChip :tone="tone[item.result ?? 'pending'] ?? 'neutral'" class="shrink-0">{{ item.result_label }}</StatusChip>
        </div>

        <p v-if="!item.voted" class="mt-2 text-sm text-ink-2">{{ t('assemblies.informational') }}</p>

        <template v-else>
            <p class="figure mt-2 flex flex-wrap gap-x-4 gap-y-0.5 text-sm text-ink-2"><span>{{ t('assemblies.for') }} {{ pct(item.for_pct) }}</span><span>{{ t('assemblies.against') }} {{ pct(item.against_pct) }}</span><span>{{ t('assemblies.abstain') }} {{ pct(item.abstain_pct) }}</span></p>
            <p v-if="item.also_by_objects && item.total_units" class="figure text-sm text-ink-2">{{ t('assemblies.by_objects', { for: item.for_units ?? 0, total: item.total_units }) }}</p>

            <p v-if="!units.length && editable" class="mt-2 text-sm text-ink-2">{{ t('assemblies.no_units_present') }}</p>
            <div v-else class="mt-3 grid gap-x-6 gap-y-2 sm:grid-cols-2">
                <div v-for="u in units" :key="u.id" class="flex items-center justify-between gap-3 text-sm">
                    <span class="min-w-0 text-ink">{{ u.label }} <span class="figure text-[0.8125rem] text-muted">{{ Number(u.ideal_parts).toFixed(2) }}</span></span>
                    <span v-if="(item.excluded_unit_ids ?? []).includes(u.id)" class="shrink-0 text-xs text-ink-2">{{ t('assemblies.excluded_voter') }}</span>
                    <select v-else v-model="state[u.id]" :disabled="!editable" :aria-label="u.label" class="h-11 w-36 shrink-0 rounded-md border-control bg-paper-2 text-sm text-ink disabled:bg-paper-3 disabled:text-muted sm:h-9 sm:text-xs">
                        <option value="">{{ t('assemblies.choose') }}</option><option v-for="c in choices" :key="c.value" :value="c.value">{{ c.label }}</option>
                    </select>
                </div>
            </div>

            <div v-if="editable && units.length" class="mt-3 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                <PrimaryButton type="button" :disabled="processing" @click="save">{{ t('assemblies.votes_save') }}</PrimaryButton>
                <SecondaryButton type="button" @click="setAll('for')">{{ t('assemblies.for') }} ✓ ×{{ units.length }}</SecondaryButton>
                <SecondaryButton type="button" @click="setAll('')">{{ t('assemblies.clear') }}</SecondaryButton>
                <InputError :message="errors().votes" />
            </div>
        </template>
    </div>
</template>

<style scoped>
.vote-title { min-width: 0; overflow-wrap: break-word; }
</style>
