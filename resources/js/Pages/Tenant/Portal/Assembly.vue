<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import MeetingLink from '@/Components/Assemblies/MeetingLink.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ assembly: Object, enabled: Boolean, quorum: Object, units: Array, items: Array, choices: Array });

const errors = () => usePage().props.errors;
const live = computed(() => props.assembly.status === 'held' && props.enabled && !props.assembly.meeting_ended);
const absent = computed(() => props.units.filter((u) => !u.present));
const tone = { invited: 'accent', held: 'warn', closed: 'success' };
const resultTone = { informational: 'muted', adopted: 'success', rejected: 'error', no_decision: 'neutral' };
const pct = (v) => `${Number(v ?? 0).toFixed(2)} %`;
const label = (value) => props.choices.find((c) => c.value === value)?.label ?? '';

// A voter's own present objects, split by what they may still change: no vote yet, or voted by them (open), and voted by somebody else (locked).
const present = computed(() => props.units.filter((u) => u.present));
const open = (item) => present.value.filter((u) => !(item.excluded_unit_ids ?? []).includes(u.id) && (!item.my_votes[u.id] || item.my_votes[u.id].mine));
const excluded = (item) => present.value.filter((u) => (item.excluded_unit_ids ?? []).includes(u.id));
const locked = (item) => present.value.filter((u) => !(item.excluded_unit_ids ?? []).includes(u.id) && item.my_votes[u.id] && !item.my_votes[u.id].mine);
// What the open objects say now: one choice when they all agree, nothing when they do not (yet).
const chosen = (item) => {
    const picks = new Set(open(item).map((u) => item.my_votes[u.id]?.choice ?? ''));

    return picks.size === 1 ? [...picks][0] : '';
};

const attend = (ids) => router.post(route('tenant.portal.assemblies.attend', { assembly: props.assembly.id }), { unit_ids: ids }, { preserveScroll: true });
const vote = (item, choice) => router.put(route('tenant.portal.assemblies.vote', { assembly: props.assembly.id, item: item.id }), { votes: Object.fromEntries(open(item).map((u) => [u.id, choice])) }, { preserveScroll: true });

// The meeting is run by somebody else: while it has not started, or is on, the page follows it (starts, quorum, closing).
let timer;
onMounted(() => {
    if (props.assembly.status === 'closed') return;
    timer = setInterval(() => !document.hidden && router.reload({ only: ['assembly', 'quorum', 'units', 'items'], preserveScroll: true }), 10000);
});
onUnmounted(() => clearInterval(timer));

// The chosen answer is tinted: "for" green, "abstain" neutral, "against" in the accent colour.
const choiceClass = (active, value) => ['inline-flex min-h-11 flex-1 items-center justify-center rounded-md border px-3 text-sm font-medium transition-colors duration-(--dur-micro) sm:min-h-10 sm:flex-none', active ? ({ for: 'border-success-ink bg-success-tint text-success-ink', abstain: 'border-ink-2 bg-paper-3 text-ink' }[value] ?? 'border-accent bg-accent-tint text-ink') : 'border-control bg-paper-2 text-ink-2 hover:bg-paper-3'];
</script>

<template>
    <Head :title="`${assembly.type_label}, ${assembly.building}`" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.portal.home')" :back-label="t('portal.title')">
                <span>{{ assembly.type_label }}, {{ assembly.building }}</span>
                <StatusChip :tone="tone[assembly.status] ?? 'neutral'">{{ assembly.status_label }}</StatusChip>
                <template #meta><span class="figure">{{ assembly.at }}</span><span v-if="assembly.location">{{ assembly.location }}</span></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="!enabled" class="rounded-lg bg-warn-tint p-4 text-sm text-warn-ink">{{ t('portal_assembly.off') }}</p>
            <p v-else-if="assembly.status === 'invited'" class="rounded-lg bg-paper-3 p-4 text-sm text-ink-2">{{ t('portal_assembly.not_started') }}</p>
            <p v-else-if="assembly.status === 'closed'" class="rounded-lg bg-success-tint p-4 text-sm text-success-ink">{{ t('portal_assembly.closed') }}</p>

            <Panel v-if="assembly.meeting_url && assembly.status !== 'closed'" :title="t('assemblies.video')">
                <MeetingLink :url="assembly.meeting_url" :note="assembly.meeting_note" />
                <p class="mt-3 text-[0.8125rem] text-muted">{{ t('portal_assembly.video_hint') }}</p>
            </Panel>

            <p v-if="assembly.non_attendance_until" class="rounded-lg bg-paper-3 p-4 text-sm text-ink-2">{{ t('portal_assembly.non_attendance', { until: assembly.non_attendance_until }) }}</p>

            <p v-if="quorum" class="figure text-sm" :class="quorum.reached ? 'text-success-ink' : 'text-ink-2'">{{ t('portal_assembly.quorum', { pct: quorum.present_pct }) }}<template v-if="quorum.required_pct"> ({{ t('assemblies.quorum_needed', { pct: quorum.required_pct }) }})</template></p>

            <!-- Presence: marking your own units present is what lets you vote for them. -->
            <Panel v-if="live" :title="t('portal_assembly.my_units')">
                <ul class="-my-2 divide-y divide-rule">
                    <li v-for="u in units" :key="u.id" class="flex flex-wrap items-center justify-between gap-3 py-2">
                        <span class="font-medium text-ink">{{ u.label }}<span v-if="u.co_owned" class="ms-2 text-[0.8125rem] font-normal text-warn-ink">{{ t('portal_assembly.co_owned') }}</span></span>
                        <StatusChip v-if="u.present" tone="success">{{ u.by_me || u.via === 'online' ? t('portal_assembly.present') : t('portal_assembly.present_other') }}</StatusChip>
                        <PrimaryButton v-else type="button" @click="attend([u.id])">{{ t('portal_assembly.mark_present') }}</PrimaryButton>
                    </li>
                </ul>
                <PrimaryButton v-if="absent.length > 1" type="button" class="mt-3 w-full sm:w-auto" @click="attend(absent.map((u) => u.id))">{{ t('portal_assembly.mark_all') }}</PrimaryButton>
                <InputError class="mt-2" :message="errors().attendance || errors().unit_ids" />
            </Panel>

            <p v-if="live" class="text-sm text-ink-2">{{ t('portal_assembly.live_hint') }}</p>

            <section v-for="i in items" :key="i.id" class="rounded-lg bg-paper-2 p-4 shadow-panel sm:p-5">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h2 class="home-title font-semibold text-ink"><span class="figure">{{ i.position }}.</span> {{ i.title }}</h2>
                        <p class="text-[0.8125rem] text-muted">{{ i.decision_label }}</p>
                    </div>
                    <StatusChip v-if="i.result" :tone="resultTone[i.result] ?? 'neutral'">{{ i.result_label }}</StatusChip>
                </div>
                <p v-if="i.description" class="mt-2 whitespace-pre-line text-sm text-ink-2">{{ i.description }}</p>
                <p v-if="i.proposal_text" class="mt-2 whitespace-pre-line rounded-md bg-paper-3 p-3 text-sm text-ink">{{ i.proposal_text }}</p>
                <p v-if="i.for_pct !== null && i.result && i.voted" class="figure mt-2 flex flex-wrap gap-x-4 gap-y-0.5 text-sm text-ink-2"><span>{{ t('assemblies.for') }} {{ pct(i.for_pct) }}</span><span>{{ t('assemblies.against') }} {{ pct(i.against_pct) }}</span><span>{{ t('assemblies.abstain') }} {{ pct(i.abstain_pct) }}</span></p>

                <p v-if="!i.voted && live" class="mt-2 text-sm text-ink-2">{{ t('assemblies.informational') }}</p>

                <!-- Voting: ONE choice per point, for all of my present objects (the weight is the sum of their идеални части). -->
                <div v-else-if="live" class="mt-3 space-y-2">
                    <p v-if="i.also_by_objects" class="text-[0.8125rem] text-muted">{{ t('portal_assembly.also_by_objects') }}</p>
                    <p v-if="!present.length" class="text-sm text-ink-2">{{ t('portal_assembly.must_attend') }}</p>
                    <template v-else>
                        <div class="flex flex-wrap gap-2" role="group" :aria-label="i.title">
                            <button v-for="c in choices" :key="c.value" type="button" :class="choiceClass(chosen(i) === c.value, c.value)" :aria-pressed="chosen(i) === c.value" :disabled="!open(i).length" @click="vote(i, c.value)">{{ c.label }}</button>
                        </div>
                        <p class="text-sm text-ink-2">{{ t('portal_assembly.voting_for', { units: open(i).map((u) => u.label).join(', ') || '—' }) }}</p>
                        <p v-if="locked(i).length" class="text-sm text-ink-2">{{ t('portal_assembly.locked_units', { units: locked(i).map((u) => `${u.label} (${label(i.my_votes[u.id].choice)})`).join(', ') }) }}. {{ t('portal_assembly.locked') }}</p>
                        <p v-if="excluded(i).length" class="text-sm text-warn-ink">{{ t('portal_assembly.excluded_units', { units: excluded(i).map((u) => u.label).join(', ') }) }}</p>
                        <p v-if="absent.length" class="text-sm text-ink-2">{{ t('portal_assembly.not_present_units', { units: absent.map((u) => u.label).join(', ') }) }}</p>
                    </template>
                </div>
            </section>
            <InputError :message="errors().votes" />
        </div>
    </AuthenticatedLayout>
</template>
