<script setup>
import DateInput from '@/Components/DateInput.vue';
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AgendaEditor from '@/Components/Assemblies/AgendaEditor.vue';
import AttendancePanel from '@/Components/Assemblies/AttendancePanel.vue';
import MeetingLink from '@/Components/Assemblies/MeetingLink.vue';
import NonAttendancePanel from '@/Components/Assemblies/NonAttendancePanel.vue';
import OnlineParticipantsPanel from '@/Components/Assemblies/OnlineParticipantsPanel.vue';
import VotingPanel from '@/Components/Assemblies/VotingPanel.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { live } from '@/live';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({
    assembly: Object, quorum: Object, items: Array, units: Array, votes: [Object, Array], notice: Object, decision_types: Array, choices: Array,
    schedules: Array, persons: Array, today: String, can: Object, documents: Array, can_documents: Object, proxy_options: Object, declarations: Array, declaration_forms: Array,
});

const a = live(props, 'assembly');
const errors = () => usePage().props.errors;
const status = computed(() => a.status);

// The posting is written with its date AND hour (чл. 13, ал. 1). Shorter than 7 days, or on a holiday, is only for an urgent case, with a reason.
const localNow = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
const invite = useForm({ posted_at: localNow(), urgent: false, urgent_reason: '' });
const shortNotice = computed(() => {
    const meeting = Date.parse(String(a.scheduled_at ?? '').slice(0, 10));
    const posted = Date.parse(String(invite.posted_at).slice(0, 10));

    return !Number.isNaN(meeting) && !Number.isNaN(posted) && (meeting - posted) / 86400000 < a.notice_days;
});
const needsUrgent = computed(() => shortNotice.value || !!a.rest_day);
const doInvite = () => invite.transform((d) => ({ posted_at: d.posted_at, urgent_reason: needsUrgent.value && d.urgent ? d.urgent_reason : '' })).post(route('tenant.assemblies.invite', { assembly: a.id }), { preserveScroll: true });

const post = (name, body = {}) => router.post(route(name, { assembly: a.id }), body, { preserveScroll: true });
const close = () => ask(t('assemblies.close_confirm'), { confirmLabel: t('assemblies.close') }).then((ok) => ok && post('tenant.assemblies.close'));
const remove = () => ask(t('assemblies.delete_confirm'), { danger: true }).then((ok) => ok && router.delete(route('tenant.assemblies.destroy', { assembly: a.id })));

const cancelling = ref(false);
const reason = ref('');
const cancel = () => post('tenant.assemblies.cancel', { reason: reason.value });

// While the meeting is on, owners check in and vote from the portal: follow it (the panels keep whatever is being typed here).
let timer;
onMounted(() => {
    timer = setInterval(() => status.value === 'held' && !document.hidden && router.reload({ only: ['assembly', 'quorum', 'items', 'units', 'votes'], preserveScroll: true }), 10000);
});
onUnmounted(() => clearInterval(timer));

const presentUnits = computed(() => props.units.filter((u) => u.present));
const doc = (kind) => route('tenant.assemblies.documents', { assembly: a.id, kind });
const tone = { draft: 'muted', invited: 'accent', held: 'warn', closed: 'success', cancelled: 'error' };
const voted = computed(() => props.items.filter((i) => i.voted));

// After the meeting (ЗУЕС чл. 16, ал. 6–9): the protocol within 7 days, the notice at the entrance in the same term, then the terms for contesting.
const notice = useForm({ posted_at: new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16), place: t('assemblies.protocol_place_default'), witness: '' });
const saveNotice = () => notice.put(route('tenant.assemblies.protocol-notice', { assembly: a.id }), { preserveScroll: true });
const overdue = computed(() => a.protocol_due_on && a.status === 'closed' && !a.protocol_notice && props.today > a.protocol_due_on);

const dateField = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10 sm:w-auto';
</script>

<template>
    <Head :title="`${assembly.type_label}, ${assembly.building}`" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.assemblies.index')" :back-label="t('assemblies.title')">
                <span>{{ assembly.type_label }}<template v-if="assembly.is_repeat"> ({{ t('assemblies.repeat') }})</template>, {{ assembly.building }}</span>
                <StatusChip :tone="tone[status] ?? 'neutral'">{{ assembly.status_label }}</StatusChip>
                <template #meta><span class="figure">{{ fdate(assembly.scheduled_at) }}</span><span>{{ assembly.location }}</span><span v-if="assembly.called_by">{{ t('assemblies.called_by') }}: {{ assembly.called_by }}</span></template>
                <template v-if="can.manage && assembly.editable" #actions>
                    <SecondaryLink :href="route('tenant.assemblies.edit', { assembly: a.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction v-if="status === 'draft'" tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <InputError :message="errors().assembly" />

            <p v-if="status === 'cancelled'" class="rounded-lg bg-error-tint p-4 text-sm text-error">{{ t('assemblies.cancelled', { reason: assembly.cancel_reason }) }}</p>
            <p v-if="assembly.parent_id" class="text-sm"><Link :href="route('tenant.assemblies.show', { assembly: assembly.parent_id })" class="inline-flex min-h-11 items-center font-medium text-link hover:underline sm:min-h-8">{{ t('assemblies.repeat_of') }}</Link></p>

            <p v-if="assembly.dominant_owner" class="rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">{{ t('assemblies.dominant_owner', { name: assembly.dominant_owner.name, pct: String(assembly.dominant_owner.pct).replace('.', ','), quorum: assembly.quorum_required_pct }) }} <span class="text-ink-2">{{ t('assemblies.dominant_owner_repeat') }}</span></p>

            <!-- Before the meeting: the video conference owners will be shown (invitation, e-mail, portal) -->
            <Panel v-if="assembly.meeting_url && ['draft', 'invited'].includes(status)" :title="t('assemblies.video')">
                <MeetingLink :url="assembly.meeting_url" :note="assembly.meeting_note" />
                <p class="mt-3 text-[0.8125rem] text-muted">{{ t('assemblies.video_law') }}</p>
            </Panel>

            <!-- Draft: agenda + invitation -->
            <template v-if="assembly.editable && can.manage">
                <AgendaEditor :assembly-id="a.id" :items="items" :decision-types="decision_types" :schedules="schedules" :persons="persons" />

                <Panel :title="t('assemblies.invite')">
                    <p v-if="assembly.board_email_missing" class="mb-3 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink">{{ t('assemblies.board_email_missing') }}</p>
                    <p v-if="assembly.invitation_posted_at" class="mb-3 flex flex-wrap gap-x-4 gap-y-1 text-sm text-ink-2">
                        <span>{{ t('assemblies.posted_on') }}: <span class="figure">{{ fdate(assembly.invitation_posted_at) }}</span></span>
                        <span v-if="notice.ok === false" class="font-medium text-warn-ink">{{ t('assemblies.short_notice', { days: notice.days }) }}</span>
                        <span v-if="assembly.invitation_sent_at">{{ t('assemblies.emails_sent_at', { at: fdate(assembly.invitation_sent_at) }) }}</span>
                    </p>
                    <p v-if="assembly.rest_day" class="mb-3 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">{{ t('assemblies.rest_day_warning', { name: assembly.rest_day }) }}</p>
                    <p v-if="assembly.urgent_reason" class="mb-3 text-sm text-ink-2">{{ t('assemblies.urgent_recorded', { reason: assembly.urgent_reason }) }}</p>
                    <form class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end" @submit.prevent="doInvite">
                        <div><label for="inv-posted" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.posted_at') }}</label><DateInput id="inv-posted" v-model="invite.posted_at" type="datetime-local" required :class="dateField" /></div>
                        <label v-if="needsUrgent" class="flex min-h-11 items-center gap-3 text-sm text-ink-2"><input v-model="invite.urgent" type="checkbox" class="size-5 rounded" />{{ t('assemblies.urgent_case', { days: assembly.notice_days }) }}</label>
                        <div v-if="needsUrgent && invite.urgent" class="sm:min-w-80 sm:flex-1"><label for="inv-urgent" class="mb-1 block text-sm text-ink-2">{{ t('assemblies.urgent_reason') }}</label><input id="inv-urgent" v-model="invite.urgent_reason" required class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10" /></div>
                        <PrimaryButton :disabled="invite.processing">{{ t('assemblies.mark_invited') }}</PrimaryButton>
                    </form>
                    <p v-if="needsUrgent && !invite.urgent" class="mt-2 text-sm text-warn-ink">{{ shortNotice ? t('assemblies.short_notice', { days: assembly.notice_days }) : '' }}</p>
                    <InputError class="mt-2" :message="invite.errors.posted_at || invite.errors.urgent_reason" />

                    <div v-if="status === 'invited'" class="mt-4 flex flex-col gap-3 border-t border-rule pt-4 sm:flex-row sm:items-center">
                        <SecondaryButton type="button" @click="post('tenant.assemblies.send-invitations')">{{ t('assemblies.send_emails') }}</SecondaryButton>
                        <PrimaryButton type="button" @click="post('tenant.assemblies.start')">{{ t('assemblies.start') }}</PrimaryButton>
                    </div>
                </Panel>
            </template>

            <!-- Agenda read-only for everybody else, and after the meeting started -->
            <Panel v-else :title="t('assemblies.agenda')">
                <ol class="list-decimal space-y-2 ps-5 text-sm text-ink"><li v-for="i in items" :key="i.id"><span class="font-medium">{{ i.title }}</span><span v-if="i.description" class="block text-ink-2">{{ i.description }}</span></li></ol>
            </Panel>

            <!-- Meeting in progress -->
            <template v-if="status === 'held'">
                <AttendancePanel :assembly="assembly" :units="units" :editable="can.vote" :proxy-options="proxy_options" />

                <OnlineParticipantsPanel v-if="assembly.meeting_url || units.some((u) => u.present && u.via === 'online')" :assembly="assembly" :units="units" :editable="can.vote && !assembly.meeting_ended" />

                <Panel :title="t('assemblies.votes')">
                    <div class="space-y-3">
                        <VotingPanel v-for="i in items" :key="i.id" :assembly-id="a.id" :item="i" :units="presentUnits" :votes="votes[i.id] ?? {}" :choices="choices" :editable="can.vote" />
                    </div>
                </Panel>

                <NonAttendancePanel :assembly="assembly" :items="items" :units="units" :declarations="declarations" :choices="choices" :forms="declaration_forms" :can-manage="can.manage" :today="today" />

                <div v-if="can.manage" class="flex flex-col gap-2 sm:items-end">
                    <PrimaryButton type="button" class="w-full sm:w-auto" :disabled="assembly.accepts_declarations" @click="close">{{ t('assemblies.close') }}</PrimaryButton>
                    <p v-if="assembly.accepts_declarations" class="text-[0.8125rem] text-warn-ink">{{ t('assemblies.close_waits', { until: fdate(assembly.non_attendance_ends_on) }) }}</p>
                </div>
            </template>

            <!-- Result -->
            <template v-if="status === 'closed'">
                <Panel :title="t('assemblies.quorum')">
                    <template #actions><StatusChip :tone="assembly.quorum_reached ? 'success' : 'error'">{{ t(assembly.quorum_reached ? 'assemblies.quorum_yes' : 'assemblies.quorum_no') }}</StatusChip></template>
                    <p class="flex flex-wrap items-baseline gap-x-2 text-sm" :class="assembly.quorum_reached ? 'text-success-ink' : 'text-error'">
                        <span class="figure font-medium">{{ t('assemblies.present') }}: {{ quorum.present_units }}, {{ quorum.present_pct }} %</span>
                        <span class="text-ink-2">({{ quorum.required_pct === 0 ? t('assemblies.quorum_none') : t('assemblies.quorum_needed', { pct: quorum.required_pct }) }})</span>
                    </p>
                    <p v-if="!assembly.quorum_reached" class="mt-1 text-sm text-error">{{ t('assemblies.closed_no_quorum') }}</p>
                    <div v-if="can.manage && assembly.quorum_reached === false" class="mt-3">
                        <SecondaryLink v-if="assembly.repeat_id" :href="route('tenant.assemblies.show', { assembly: assembly.repeat_id })">{{ t('assemblies.repeat_session') }}</SecondaryLink>
                        <PrimaryButton v-else type="button" class="w-full sm:w-auto" @click="post('tenant.assemblies.repeat')">{{ t('assemblies.repeat_create') }}</PrimaryButton>
                    </div>
                </Panel>

                <Panel :title="t('assemblies.result')">
                    <div class="space-y-3">
                        <VotingPanel v-for="i in voted.length ? items : []" :key="i.id" :assembly-id="a.id" :item="i" :units="[]" :votes="{}" :choices="choices" :editable="false" />
                    </div>
                    <p v-if="!voted.length" class="text-sm text-ink-2">{{ t('common.empty') }}</p>
                </Panel>

                <AttendancePanel :assembly="assembly" :units="units" :editable="false" :proxy-options="proxy_options" />

                <OnlineParticipantsPanel v-if="units.some((u) => u.present && u.via === 'online')" :assembly="{ ...assembly, meeting_url: null }" :units="units" :editable="false" />
            </template>

            <Panel v-if="can_documents.view" :title="t('documents.for_this')">
                <template v-if="can_documents.manage" #actions><SecondaryLink :href="route('tenant.documents.create', { target_type: 'assembly', target_id: a.id })">{{ t('documents.add') }}</SecondaryLink></template>
                <p v-if="!documents.length" class="text-sm text-ink-2">{{ t('common.empty') }}</p>
                <ul class="-my-2 divide-y divide-rule text-sm">
                    <li v-for="d in documents" :key="d.id" class="py-3">
                        <a :href="route('tenant.documents.download', { document: d.id })" class="break-words font-medium text-link hover:underline">{{ d.name }}</a>
                        <p class="mt-0.5 flex flex-wrap gap-x-3 text-[0.8125rem] text-muted"><span>{{ d.category_label }}</span><span class="figure">{{ d.size }}</span><span class="figure">{{ fdate(d.created_at) }}</span></p>
                    </li>
                </ul>
            </Panel>

            <!-- The protocol and the notice that it is ready (чл. 16, ал. 6–9) -->
            <Panel v-if="a.protocol_due_on" :title="t('assemblies.protocol_title')">
                <p class="text-sm text-ink-2">{{ t('assemblies.protocol_due', { date: fdate(a.protocol_due_on) }) }}</p>
                <p v-if="overdue" class="mt-2 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">{{ t('assemblies.protocol_overdue', { date: fdate(a.protocol_due_on) }) }}</p>

                <template v-if="status === 'closed'">
                    <div v-if="a.protocol_notice" class="mt-3 space-y-1 text-sm">
                        <p class="text-success-ink">{{ t('assemblies.notice_posted', { at: fdate(a.protocol_notice.posted_at), place: a.protocol_notice.place, witness: a.protocol_notice.witness }) }}</p>
                        <p v-if="a.protocol_notice.late" class="text-warn-ink">{{ t('assemblies.notice_late', { date: fdate(a.protocol_due_on) }) }}</p>
                        <ul class="mt-2 list-disc ps-5 text-ink-2">
                            <li>{{ t('assemblies.contest_until', { date: fdate(a.protocol_notice.contest_until), absent: fdate(a.protocol_notice.contest_until_absent) }) }}</li>
                            <li>{{ t('assemblies.court_until', { date: fdate(a.protocol_notice.court_until) }) }}</li>
                        </ul>
                    </div>
                    <form v-if="can.manage" class="mt-4 grid gap-3 border-t border-rule pt-4 sm:grid-cols-6" @submit.prevent="saveNotice">
                        <h3 class="text-sm font-semibold text-ink sm:col-span-6">{{ t(a.protocol_notice ? 'assemblies.notice_edit' : 'assemblies.notice_record') }}</h3>
                        <FormField for="pn-at" :label="t('assemblies.notice_at')" :error="notice.errors.posted_at" class="sm:col-span-2"><DateInput id="pn-at" v-model="notice.posted_at" type="datetime-local" required :class="dateField" /></FormField>
                        <FormField for="pn-place" :label="t('assemblies.notice_place')" :error="notice.errors.place" class="sm:col-span-2"><input id="pn-place" v-model="notice.place" required class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10" /></FormField>
                        <FormField for="pn-witness" :label="t('assemblies.notice_witness')" :error="notice.errors.witness" class="sm:col-span-2"><input id="pn-witness" v-model="notice.witness" required class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10" /></FormField>
                        <div class="sm:col-span-6"><PrimaryButton :disabled="notice.processing" class="w-full sm:w-auto">{{ t('common.save') }}</PrimaryButton></div>
                    </form>
                </template>
            </Panel>

            <!-- The printable documents, and cancelling -->
            <Panel :title="t('assemblies.documents')">
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <SecondaryLink v-if="status !== 'cancelled'" plain :href="doc('invitation')">{{ t('assemblies.doc_invitation') }}</SecondaryLink>
                    <SecondaryLink v-if="['invited', 'held', 'closed'].includes(status)" plain :href="doc('attendance')">{{ t('assemblies.doc_attendance') }}</SecondaryLink>
                    <SecondaryLink v-if="status === 'closed'" plain :href="doc('protocol')">{{ t('assemblies.doc_protocol') }}</SecondaryLink>
                    <SecondaryLink v-if="status === 'closed'" plain :href="doc('protocol') + '?copy=1'">{{ t('assemblies.doc_protocol_copy') }}</SecondaryLink>
                    <SecondaryLink v-if="status === 'closed'" plain :href="doc('notice')">{{ t('assemblies.doc_notice') }}</SecondaryLink>
                    <RowAction v-if="can.manage && ['draft', 'invited', 'held'].includes(status) && !cancelling" tone="error" class="justify-center sm:ms-auto" @click="cancelling = true">{{ t('assemblies.cancel') }}</RowAction>
                </div>
                <form v-if="can.manage && cancelling" class="mt-4 space-y-3 border-t border-rule pt-4" @submit.prevent="cancel">
                    <FormField for="as-cancel" :label="t('assemblies.cancel_reason')"><input id="as-cancel" v-model="reason" required class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10" /></FormField>
                    <div class="flex flex-col gap-3 sm:flex-row"><PrimaryButton class="w-full sm:w-auto">{{ t('assemblies.cancel') }}</PrimaryButton><SecondaryButton type="button" @click="cancelling = false">{{ t('common.cancel') }}</SecondaryButton></div>
                </form>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
