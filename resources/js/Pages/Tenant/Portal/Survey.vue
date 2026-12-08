<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import Results from '@/Components/Surveys/Results.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ survey: Object, units: Array, results: Array, results_note: String });

const todo = computed(() => props.units.filter((u) => !u.answered));
const form = useForm({
    unit_ids: todo.value.map((u) => u.id),
    answers: Object.fromEntries(props.survey.questions.map((q) => [q.id, q.type === 'multiple' ? [] : ''])),
});

const submit = () => form.post(route('tenant.portal.surveys.submit', { survey: props.survey.id }), { preserveScroll: true, onSuccess: () => form.reset('answers') });
const canAnswer = computed(() => props.survey.open && todo.value.length > 0);
</script>

<template>
    <Head :title="survey.title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.portal.surveys.index')" :back-label="t('portal.surveys')">
                {{ survey.title }}
                <StatusChip v-if="!survey.open" tone="muted">{{ survey.state_label }}</StatusChip>
                <template #meta><span>{{ survey.building }}</span><span v-if="survey.closes_at && survey.open" class="figure">{{ t('portal.survey_closes', { date: fdate(survey.closes_at) }) }}</span></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <p v-if="survey.description" class="whitespace-pre-line break-words rounded-lg bg-paper-2 p-4 text-ink shadow-panel sm:p-6">{{ survey.description }}</p>
            <p class="text-sm text-ink-2">{{ survey.anonymous ? t('portal.survey_anonymous') : t('portal.survey_named') }}</p>

            <p v-if="!survey.open" class="rounded-lg bg-paper-3 px-5 py-3 text-sm text-ink" role="status">{{ t('portal.survey_closed') }}</p>
            <p v-else-if="!todo.length" class="rounded-lg bg-success-tint px-5 py-3 text-sm text-success-ink" role="status">{{ t('portal.survey_all_done') }}</p>

            <form v-if="canAnswer" novalidate class="space-y-4 sm:space-y-6" @submit.prevent="submit">
                <Panel v-if="units.length > 1" :title="t('portal.survey_for_units')">
                    <label v-for="u in units" :key="u.id" class="flex min-h-11 items-center gap-3 text-sm text-ink">
                        <input v-model="form.unit_ids" type="checkbox" :value="u.id" :disabled="u.answered" class="size-5 rounded" />
                        <span :class="{ 'text-muted': u.answered }">{{ u.label }}<template v-if="u.answered"> · {{ t('portal.survey_unit_done') }}</template></span>
                    </label>
                    <InputError :message="form.errors.unit_ids" />
                </Panel>

                <Panel v-for="(q, i) in survey.questions" :key="q.id">
                    <fieldset>
                        <legend class="font-medium text-ink">{{ i + 1 }}. {{ q.text }} <span v-if="q.required" class="text-[0.8125rem] font-normal text-muted">· {{ t('portal.survey_required') }}</span></legend>
                        <p v-if="q.type === 'multiple'" class="text-[0.8125rem] text-muted">{{ t('portal.survey_multi_hint') }}</p>

                        <div v-if="q.type === 'single'" class="mt-2">
                            <label v-for="o in q.options" :key="o.id" class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.answers[q.id]" type="radio" :name="`q-${q.id}`" :value="o.id" class="size-5" />{{ o.label }}</label>
                        </div>
                        <div v-else-if="q.type === 'multiple'" class="mt-2">
                            <label v-for="o in q.options" :key="o.id" class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.answers[q.id]" type="checkbox" :value="o.id" class="size-5 rounded" />{{ o.label }}</label>
                        </div>
                        <textarea v-else v-model="form.answers[q.id]" rows="4" maxlength="2000" :placeholder="t('portal.survey_text_hint')" :aria-label="q.text" class="mt-2 block w-full rounded-md border-control bg-paper-2 text-sm text-ink" />
                        <InputError :message="form.errors[`answers.${q.id}`]" />
                    </fieldset>
                </Panel>

                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <PrimaryButton :disabled="form.processing">{{ t('portal.survey_submit') }}</PrimaryButton>
                    <span class="text-[0.8125rem] text-muted">{{ t('portal.survey_final') }}</span>
                </div>
            </form>

            <Panel v-if="results" :title="t('portal.survey_result')"><Results :results="results" /></Panel>
            <p v-else-if="results_note" class="text-sm text-ink-2">{{ results_note }}</p>
        </div>
    </AuthenticatedLayout>
</template>
