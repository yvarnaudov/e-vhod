<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Results from '@/Components/Surveys/Results.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, router } from '@inertiajs/vue3';
import { live } from '@/live';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ survey: Object, participation: Object, results: Array, by_unit: Array, can: Object });
const s = live(props, 'survey');

const tone = { draft: 'neutral', open: 'success', closed: 'muted' };
const post = (name, message) => ask(message, { danger: false }).then((ok) => ok && router.post(route(name, { survey: s.id }), {}, { preserveScroll: true }));
const publish = () => post('tenant.surveys.publish', t('surveys.publish_confirm'));
const close = () => post('tenant.surveys.close', t('surveys.close_confirm'));
const remind = () => router.post(route('tenant.surveys.remind', { survey: s.id }), {}, { preserveScroll: true });
const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.surveys.destroy', { survey: s.id })));

// What one unit chose, in words: option ids become labels, a list of them is joined.
const labelOf = (q, v) => (Array.isArray(v) ? v : [v]).map((id) => q.options.find((o) => o.id === id)?.label ?? id).join(', ');
</script>

<template>
    <Head :title="s.title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.surveys.index')" :back-label="t('surveys.title')">
                {{ s.title }}
                <StatusChip :tone="tone[s.state] ?? 'neutral'">{{ s.state_label }}</StatusChip>
                <template #meta>
                    <span>{{ s.building }}</span>
                    <span>{{ s.anonymous ? t('surveys.anonymous_chip') : t('surveys.named_chip') }}</span>
                    <span v-if="s.closes_at && s.state !== 'closed'" class="figure">{{ t('surveys.closes', { date: fdate(s.closes_at) }) }}</span>
                </template>
                <template v-if="can.manage" #actions>
                    <SecondaryLink v-if="s.state === 'draft'" :href="route('tenant.surveys.edit', { survey: s.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="s.state === 'draft'" class="rounded-lg bg-warn-tint px-5 py-3 text-sm text-warn-ink" role="status">{{ t('surveys.draft_note') }}</p>
            <p v-if="s.description" class="whitespace-pre-line break-words rounded-lg bg-paper-2 p-4 text-ink shadow-panel sm:p-6">{{ s.description }}</p>

            <Panel v-if="can.manage && s.state !== 'closed'">
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <PrimaryButton v-if="s.state === 'draft'" type="button" @click="publish">{{ t('surveys.publish') }}</PrimaryButton>
                    <template v-if="s.state === 'open'">
                        <SecondaryButton type="button" @click="remind">{{ t('surveys.remind') }}</SecondaryButton>
                        <SecondaryButton type="button" @click="close">{{ t('surveys.close') }}</SecondaryButton>
                        <span class="text-[0.8125rem] text-muted">{{ t('surveys.remind_hint') }}<template v-if="s.reminded_at"> {{ t('surveys.reminder_sent', { at: fdate(s.reminded_at) }) }}</template></span>
                    </template>
                </div>
            </Panel>

            <Panel v-if="s.state !== 'draft'" :title="t('surveys.participation')">
                <p class="figure text-base font-semibold text-ink">{{ t('surveys.participation_count', { answered: participation.answered, units: participation.units }) }}</p>
                <p v-if="s.anonymous" class="mt-1 text-sm text-ink-2">{{ t('surveys.anonymous_note') }}</p>
                <div class="mt-3 grid gap-4 sm:grid-cols-2">
                    <div v-if="participation.pending.length"><h3 class="text-sm font-medium text-ink">{{ t('surveys.pending_units') }} ({{ participation.pending.length }})</h3><p class="mt-1 text-sm text-ink-2">{{ participation.pending.join(', ') }}</p></div>
                    <div v-if="participation.answered_units.length"><h3 class="text-sm font-medium text-ink">{{ t('surveys.answered_units') }} ({{ participation.answered_units.length }})</h3><p class="mt-1 text-sm text-ink-2">{{ participation.answered_units.join(', ') }}</p></div>
                </div>
            </Panel>

            <Panel v-if="s.state !== 'draft'" :title="t('surveys.result')">
                <p v-if="!participation.answered" class="text-sm text-ink-2">{{ t('surveys.no_answers') }}</p>
                <Results v-else :results="results" />
            </Panel>

            <Panel v-if="by_unit.length" :title="t('surveys.by_unit')">
                <div class="overflow-x-auto">
                    <table class="w-full text-start text-sm">
                        <thead class="text-ink-2"><tr><th scope="col" class="px-3 py-2 text-start font-medium">{{ t('surveys.unit') }}</th><th v-for="q in s.questions" :key="q.id" scope="col" class="px-3 py-2 text-start font-medium">{{ q.text }}</th></tr></thead>
                        <tbody class="divide-y divide-rule">
                            <tr v-for="(row, i) in by_unit" :key="i">
                                <td class="whitespace-nowrap px-3 py-2 font-medium text-ink">{{ row.unit }}</td>
                                <td v-for="q in s.questions" :key="q.id" class="px-3 py-2 text-ink-2">{{ row.answers[q.id] !== undefined ? (q.type === 'text' ? row.answers[q.id] : labelOf(q, row.answers[q.id])) : '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Panel>

            <Panel v-if="s.state === 'draft'" :title="t('surveys.questions')">
                <ol class="space-y-4">
                    <li v-for="(q, i) in s.questions" :key="q.id">
                        <p class="font-medium text-ink">{{ i + 1 }}. {{ q.text }} <span class="text-[0.8125rem] font-normal text-muted">· {{ q.type_label }}<template v-if="q.required"> · {{ t('surveys.required') }}</template></span></p>
                        <ul v-if="q.options.length" class="ms-5 mt-1 list-disc text-sm text-ink-2"><li v-for="o in q.options" :key="o.id">{{ o.label }}</li></ul>
                    </li>
                </ol>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
