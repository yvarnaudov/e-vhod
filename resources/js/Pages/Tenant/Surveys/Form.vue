<script setup>
import DateInput from '@/Components/DateInput.vue';
import { useLeaveGuard } from '@/leaveGuard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormActions from '@/Components/FormActions.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { t } from '@/i18n';

const props = defineProps({ survey: Object, buildings: Array, show_results: Array });

const blank = () => ({ text: '', type: 'single', required: true, options: ['', ''] });

const form = useForm({
    building_id: props.survey?.building_id ?? props.buildings[0]?.id ?? '',
    title: props.survey?.title ?? '',
    description: props.survey?.description ?? '',
    anonymous: props.survey?.anonymous ?? false,
    show_results: props.survey?.show_results ?? 'after_close',
    closes_at: props.survey?.closes_at ?? '',
    questions: props.survey?.questions?.map((q) => ({ ...q, options: q.options.length ? [...q.options] : ['', ''] })) ?? [blank()],
});
useLeaveGuard(form);

const title = props.survey ? t('surveys.edit') : t('surveys.add');
const hasOptions = (q) => q.type !== 'text';
const error = (i, key) => form.errors[`questions.${i}.${key}`];
const move = (i, by) => {
    const j = i + by;
    if (j < 0 || j >= form.questions.length) return;
    [form.questions[i], form.questions[j]] = [form.questions[j], form.questions[i]];
};

const submit = () => {
    form.transform((d) => ({
        ...d,
        description: d.description || null,
        closes_at: d.closes_at || null,
        questions: d.questions.map((q) => ({ ...q, options: hasOptions(q) ? q.options.map((o) => o.trim()).filter(Boolean) : [] })),
    }));

    return props.survey ? form.put(route('tenant.surveys.update', { survey: props.survey.id })) : form.post(route('tenant.surveys.store'));
};
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header><PageHeader :back-href="survey ? route('tenant.surveys.show', { survey: survey.id }) : route('tenant.surveys.index')" :back-label="survey ? survey.title : t('surveys.title')">{{ title }}</PageHeader></template>

        <div class="max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <form novalidate class="space-y-4 sm:space-y-6" @submit.prevent="submit">
                <Panel>
                    <p class="-mt-1 mb-4 text-sm text-ink-2">{{ t('surveys.draft_hint') }}</p>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField for="title" :label="t('surveys.heading')" :error="form.errors.title" class="sm:col-span-2"><TextInput id="title" class="block w-full" v-model="form.title" required /></FormField>
                        <FormField for="description" :label="t('surveys.description')" :error="form.errors.description" class="sm:col-span-2"><textarea id="description" rows="3" v-model="form.description" class="block w-full rounded-md border-control bg-paper-2 text-sm text-ink" /></FormField>
                        <FormField for="closes_at" :label="t('surveys.closes_at')" :error="form.errors.closes_at"><DateInput id="closes_at" type="datetime-local" class="block w-full" v-model="form.closes_at" /></FormField>
                        <FormField for="show_results" :label="t('surveys.show_results')" :error="form.errors.show_results">
                            <SelectInput id="show_results" v-model="form.show_results"><option v-for="o in show_results" :key="o.value" :value="o.value">{{ o.label }}</option></SelectInput>
                        </FormField>
                        <div class="sm:col-span-2">
                            <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input v-model="form.anonymous" type="checkbox" class="size-5 rounded" />{{ t('surveys.anonymous') }}</label>
                            <p class="text-[0.8125rem] text-muted">{{ form.anonymous ? t('surveys.anonymous_hint') : t('surveys.named') }}</p>
                        </div>
                    </div>
                </Panel>

                <Panel v-for="(q, i) in form.questions" :key="i" :title="t('surveys.question', { n: i + 1 })">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <FormField :for="`q-${i}-text`" :label="t('surveys.question_text')" :error="error(i, 'text')" class="sm:col-span-2"><TextInput :id="`q-${i}-text`" class="block w-full" v-model="q.text" required /></FormField>
                        <FormField :for="`q-${i}-type`" :label="t('surveys.question_type')" :error="error(i, 'type')">
                            <SelectInput :id="`q-${i}-type`" v-model="q.type"><option value="single">{{ t('surveys.types.single') }}</option><option value="multiple">{{ t('surveys.types.multiple') }}</option><option value="text">{{ t('surveys.types.text') }}</option></SelectInput>
                        </FormField>
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:self-end"><input v-model="q.required" type="checkbox" class="size-5 rounded" />{{ t('surveys.required') }}</label>

                        <div v-if="hasOptions(q)" class="sm:col-span-2">
                            <p class="mb-1 block text-sm text-ink-2">{{ t('surveys.options') }}</p>
                            <div v-for="(_, k) in q.options" :key="k" class="mb-2 flex items-center gap-2">
                                <TextInput class="block w-full" v-model="q.options[k]" :aria-label="t('surveys.option', { n: k + 1 })" :placeholder="t('surveys.option', { n: k + 1 })" />
                                <SecondaryButton v-if="q.options.length > 2" type="button" @click="q.options.splice(k, 1)">{{ t('surveys.remove') }}</SecondaryButton>
                            </div>
                            <InputError :message="error(i, 'options')" />
                            <SecondaryButton type="button" @click="q.options.push('')">{{ t('surveys.add_option') }}</SecondaryButton>
                        </div>
                        <p v-else class="text-sm text-ink-2 sm:col-span-2">{{ t('surveys.text_hint') }}</p>
                    </div>
                    <div class="mt-4 flex flex-wrap gap-2 border-t border-rule pt-3">
                        <SecondaryButton type="button" :disabled="i === 0" @click="move(i, -1)">{{ t('surveys.move_up') }}</SecondaryButton>
                        <SecondaryButton type="button" :disabled="i === form.questions.length - 1" @click="move(i, 1)">{{ t('surveys.move_down') }}</SecondaryButton>
                        <SecondaryButton v-if="form.questions.length > 1" type="button" @click="form.questions.splice(i, 1)">{{ t('surveys.remove') }}</SecondaryButton>
                    </div>
                </Panel>

                <InputError :message="form.errors.questions" />
                <SecondaryButton type="button" @click="form.questions.push(blank())">{{ t('surveys.add_question') }}</SecondaryButton>

                <FormActions>
                    <SecondaryLink :href="route('tenant.surveys.index')">{{ t('common.cancel') }}</SecondaryLink>
                    <PrimaryButton :disabled="form.processing">{{ t('surveys.save_draft') }}</PrimaryButton>
                </FormActions>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
