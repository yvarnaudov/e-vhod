<script setup>
import DateInput from '@/Components/DateInput.vue';
import { computed, reactive } from 'vue';
import { Link } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import { t } from '@/i18n';

// The way to the register of the етажна собственост (ЗУЕС чл. 47е), in the order it is walked: the data the municipality needs, the meeting that
// elects the board, handing the documents in, and what the municipality answers; БУЛСТАТ is another register and has its own block. Each step
// says whether it is done; the long explanations are folded behind a «?». The fields are part of the modal's draft.
const props = defineProps({ form: { type: Object, required: true }, details: { type: Object, default: null }, failed: Boolean, building: { type: Object, required: true } });
defineEmits(['retry']);

const r = computed(() => props.form.registry);
const error = (key) => props.form.errors[`registry.${key}`];
const filled = (v) => v !== null && v !== undefined && String(v).trim() !== '';

const dataDone = computed(() => props.details?.registry.missing.length === 0);
const meetingDone = computed(() => !!props.details?.registry.election);
const submitDone = computed(() => filled(r.value?.registry_submitted_on));
const answerDone = computed(() => filled(r.value?.registry_code) && filled(r.value?.registered_on));
const missing = computed(() => (props.details?.registry.missing ?? []).map((key) => t(`buildings.registry_missing.${key}`)).join(', '));

// The explanations behind a «?»: opened one by one.
const help = reactive({});
const toggle = (key) => (help[key] = !help[key]);

// Handing it in electronically: the signed package goes to the municipality through ССЕВ. The subject and the text of the message are
// written from the building here, to be copied into ССЕВ; a change after the entry has its own wording.
const SSEV_URL = 'https://edelivery.egov.bg/';
const change = computed(() => props.details?.registry.state === 'changed');
const place = computed(() => [props.building.address, props.building.city].filter(filled).join(', '));
const ssevSubject = computed(() => t(change.value ? 'buildings.ssev_subject_change' : 'buildings.ssev_subject', { address: place.value }));
const ssevBody = computed(() =>
    t(change.value ? 'buildings.ssev_body_change' : 'buildings.ssev_body', {
        address: place.value,
        date: props.details?.registry.election?.date ?? '…',
        email: filled(r.value?.board_email) ? r.value.board_email : '…',
    }),
);
const recipient = computed(() => (filled(props.building.city) ? t('buildings.ssev_recipient_city', { city: props.building.city }) : t('buildings.ssev_recipient_any')));
const copied = reactive({});
async function copy(key, text) {
    try {
        await navigator.clipboard.writeText(text);
        copied[key] = true;
        setTimeout(() => (copied[key] = false), 2000);
    } catch {
        copied[key] = false;
    }
}

const field = 'mt-1 block h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink sm:h-10';
const label = 'block text-sm font-medium text-ink';
const section = 'border-t border-rule py-4 first:border-t-0 first:pt-0';
const heading = 'text-sm font-semibold text-ink';
const hint = 'mt-1 text-[0.8125rem] text-ink-2';
const action = 'inline-flex min-h-11 items-center justify-center rounded-md border border-rule-2 bg-paper px-4 text-sm font-medium text-ink hover:bg-paper-3 sm:min-h-10';
const primaryAction = 'inline-flex min-h-11 items-center justify-center rounded-md border border-transparent bg-primary px-4 text-sm font-semibold text-on-primary transition-colors duration-(--dur-micro) hover:bg-primary-hover active:bg-primary-hover sm:min-h-10';
const helpButton = 'inline-flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-semibold text-ink-2 hover:bg-paper-3 hover:text-ink aria-expanded:bg-paper-3 aria-expanded:text-ink';
</script>

<template>
    <div>
        <div v-if="failed" class="rounded-md bg-paper-3 px-3 py-4 text-sm text-ink-2">
            {{ t('buildings.loading_failed') }}
            <button type="button" class="ms-1 font-medium text-link hover:underline" @click="$emit('retry')">{{ t('common.retry') }}</button>
        </div>

        <div v-else-if="r === null || !details" class="h-24 animate-pulse rounded-md bg-paper-3 motion-reduce:animate-none" aria-hidden="true"></div>

        <template v-else>
            <div class="flex items-center gap-1">
                <h3 class="text-base font-semibold text-ink">{{ t('buildings.registry_title') }}</h3>
                <button type="button" :class="helpButton" :aria-expanded="!!help.intro" aria-controls="rg-help-intro" :aria-label="t('buildings.registry_help_how')" @click="toggle('intro')">?</button>
            </div>
            <p v-if="help.intro" id="rg-help-intro" :class="hint">{{ t('buildings.registry_intro') }}</p>
            <p v-if="details.registry.state === 'changed'" class="mt-3 rounded-md bg-warn-tint px-3 py-2 text-sm font-medium text-warn-ink" role="status">
                {{ t('buildings.registry_state_changed') }}
                <template v-if="details.registry.deadline_kind === 'change'"> {{ t(details.registry.deadline_late ? 'buildings.registry_change_deadline_late' : 'buildings.registry_change_deadline', { date: details.registry.deadline }) }}</template>
            </p>

            <div class="mt-4">
                <!-- The data the municipality asks for. -->
                <section :class="section">
                    <div class="flex items-start justify-between gap-3">
                        <h4 :class="heading">{{ t('buildings.registry_data_title') }}</h4>
                        <span class="flex shrink-0 items-center gap-1 text-[0.8125rem]" :class="dataDone ? 'text-success-ink' : 'text-muted'">
                            <svg v-if="dataDone" class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="8" /><path d="M6.5 10.5l2.5 2.5 4.5-5" /></svg>
                            <svg v-else class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><circle cx="10" cy="10" r="8" /></svg>
                            <span class="sr-only">{{ t(dataDone ? 'buildings.registry_done' : 'buildings.registry_not_done') }}</span>
                        </span>
                    </div>
                    <p v-if="!dataDone" class="mt-1 text-[0.8125rem] text-warn-ink">{{ t('buildings.registry_missing_inline', { list: missing }) }}</p>

                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <div class="flex items-center gap-1">
                                <label for="rg-cadastre" :class="label">{{ t('buildings.cadastre_id') }}</label>
                                <button type="button" :class="helpButton" :aria-expanded="!!help.cadastre" aria-controls="rg-help-cadastre" :aria-label="t('buildings.registry_help_field', { name: t('buildings.cadastre_id') })" @click="toggle('cadastre')">?</button>
                            </div>
                            <input id="rg-cadastre" v-model="r.cadastre_id" :class="[field, 'figure !mt-0']" />
                            <p v-if="help.cadastre" id="rg-help-cadastre" :class="hint">{{ t('buildings.cadastre_id_hint') }}</p>
                            <InputError class="mt-1" :message="error('cadastre_id')" />
                        </div>
                        <div>
                            <div class="flex items-center gap-1">
                                <label for="rg-email" :class="label">{{ t('buildings.board_email') }}</label>
                                <button type="button" :class="helpButton" :aria-expanded="!!help.email" aria-controls="rg-help-email" :aria-label="t('buildings.registry_help_field', { name: t('buildings.board_email') })" @click="toggle('email')">?</button>
                            </div>
                            <input id="rg-email" v-model="r.board_email" type="email" :class="[field, '!mt-0']" />
                            <p v-if="help.email" id="rg-help-email" :class="hint">{{ t('buildings.board_email_hint') }}</p>
                            <InputError class="mt-1" :message="error('board_email')" />
                        </div>
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:col-span-2"><input v-model="r.professional_manager" type="checkbox" class="size-5 rounded" />{{ t('buildings.professional_manager') }}</label>
                        <template v-if="r.professional_manager">
                            <div>
                                <label for="rg-cfrom" :class="label">{{ t('buildings.contract_from') }}</label>
                                <DateInput id="rg-cfrom" v-model="r.manager_contract_from" :class="field" />
                                <InputError class="mt-1" :message="error('manager_contract_from')" />
                            </div>
                            <div>
                                <label for="rg-cto" :class="label">{{ t('buildings.contract_to') }}</label>
                                <DateInput id="rg-cto" v-model="r.manager_contract_to" :class="field" />
                                <p v-if="details.registry.manager_contract_ends_on && details.registry.manager_contract_ends_on !== details.registry.manager_contract_to" :class="[hint, '!text-warn-ink']">{{ t('buildings.contract_shortened', { date: details.registry.manager_contract_ends_on }) }}</p>
                                <InputError class="mt-1" :message="error('manager_contract_to')" />
                            </div>
                            <p :class="[hint, 'sm:col-span-2 !mt-0']">{{ t('buildings.contract_hint') }}</p>
                        </template>
                    </div>
                </section>

                <!-- 1. The meeting that elects the board. -->
                <section :class="section">
                    <div class="flex items-start justify-between gap-3">
                        <h4 :class="heading">{{ t('buildings.registry_step_meeting') }}</h4>
                        <span class="flex shrink-0 items-center gap-1 text-[0.8125rem]" :class="meetingDone ? 'text-success-ink' : 'text-muted'">
                            <svg v-if="meetingDone" class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="8" /><path d="M6.5 10.5l2.5 2.5 4.5-5" /></svg>
                            <svg v-else class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><circle cx="10" cy="10" r="8" /></svg>
                            <span class="sr-only">{{ t(meetingDone ? 'buildings.registry_done' : 'buildings.registry_not_done') }}</span>
                        </span>
                    </div>
                    <p :class="hint">{{ t('buildings.registry_step_meeting_hint') }}</p>
                    <p v-if="details.registry.election" class="mt-2 text-sm text-ink">
                        {{ t('buildings.registry_meeting_done', { date: details.registry.election.date }) }}
                        <Link :href="route('tenant.assemblies.show', { assembly: details.registry.election.id })" class="ms-1 font-medium text-link hover:underline">{{ t('buildings.registry_open_meeting') }}</Link>
                    </p>
                    <p v-else-if="details.registry.planned" class="mt-2 text-sm text-ink">
                        {{ t('buildings.registry_meeting_planned', { date: details.registry.planned.date, status: details.registry.planned.status_label }) }}
                        <Link :href="route('tenant.assemblies.show', { assembly: details.registry.planned.id })" class="ms-1 font-medium text-link hover:underline">{{ t('buildings.registry_open_meeting') }}</Link>
                    </p>
                    <Link v-else-if="details.registry.can_assemblies" :href="route('tenant.assemblies.create', { building: building.id, template: 'board_election' })" :class="[action, 'mt-2']">{{ t('buildings.registry_call_meeting') }}</Link>
                </section>

                <!-- 2. Handing the documents in. -->
                <section :class="section">
                    <div class="flex items-start justify-between gap-3">
                        <h4 :class="heading">{{ t('buildings.registry_step_package') }}</h4>
                        <span class="flex shrink-0 items-center gap-1 text-[0.8125rem]" :class="submitDone ? 'text-success-ink' : 'text-muted'">
                            <svg v-if="submitDone" class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="8" /><path d="M6.5 10.5l2.5 2.5 4.5-5" /></svg>
                            <svg v-else class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><circle cx="10" cy="10" r="8" /></svg>
                            <span class="sr-only">{{ t(submitDone ? 'buildings.registry_done' : 'buildings.registry_not_done') }}</span>
                        </span>
                    </div>
                    <p :class="hint">{{ t('buildings.registry_step_package_hint') }}</p>
                    <p v-if="details.registry.deadline && details.registry.deadline_kind !== 'change'" class="mt-1 text-[0.8125rem] font-medium" :class="details.registry.deadline_late ? 'text-error' : 'text-ink'">{{ t(details.registry.deadline_late ? 'buildings.registry_deadline_late' : 'buildings.registry_deadline', { date: details.registry.deadline }) }}</p>
                    <!-- Handing it in electronically (ССЕВ), step by step; folded so the paper way stays as short as it was. -->
                    <button type="button" class="mt-2 inline-flex min-h-11 items-center text-sm font-medium text-link hover:underline sm:min-h-8" :aria-expanded="!!help.ssev" aria-controls="rg-ssev" @click="toggle('ssev')">
                        {{ t('buildings.ssev_toggle') }}
                    </button>
                    <div v-if="help.ssev" id="rg-ssev" class="mt-2 rounded-md bg-paper-3 px-4 py-3 text-sm text-ink">
                        <ol class="list-decimal space-y-2 ps-5">
                            <li>{{ t('buildings.ssev_step_package') }}</li>
                            <li>{{ t('buildings.ssev_step_sign') }}</li>
                            <li>
                                {{ t('buildings.ssev_step_login') }}
                                <a :href="SSEV_URL" target="_blank" rel="noopener" class="font-medium text-link hover:underline">edelivery.egov.bg</a>
                            </li>
                            <li>{{ t('buildings.ssev_step_message', { recipient }) }}</li>
                            <li>
                                {{ t('buildings.ssev_step_text') }}
                                <div class="mt-2 space-y-2">
                                    <div>
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-[0.8125rem] font-medium text-ink-2">{{ t('buildings.ssev_subject_label') }}</span>
                                            <button type="button" :class="[action, '!min-h-8 !px-3 text-[0.8125rem]']" @click="copy('subject', ssevSubject)">{{ copied.subject ? t('buildings.ssev_copied') : t('buildings.ssev_copy') }}</button>
                                        </div>
                                        <p class="mt-1 rounded border border-rule bg-paper px-3 py-2">{{ ssevSubject }}</p>
                                    </div>
                                    <div>
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-[0.8125rem] font-medium text-ink-2">{{ t('buildings.ssev_body_label') }}</span>
                                            <button type="button" :class="[action, '!min-h-8 !px-3 text-[0.8125rem]']" @click="copy('body', ssevBody)">{{ copied.body ? t('buildings.ssev_copied') : t('buildings.ssev_copy') }}</button>
                                        </div>
                                        <p class="mt-1 whitespace-pre-line rounded border border-rule bg-paper px-3 py-2">{{ ssevBody }}</p>
                                    </div>
                                </div>
                                <span class="sr-only" aria-live="polite">{{ copied.subject || copied.body ? t('buildings.ssev_copied') : '' }}</span>
                            </li>
                            <li>{{ t('buildings.ssev_step_number') }}</li>
                        </ol>
                        <p :class="[hint, 'mt-3']">{{ t('buildings.ssev_note') }}</p>
                    </div>
                    <div class="mt-3 grid gap-3 sm:grid-cols-[auto_minmax(0,1fr)_minmax(0,1fr)] sm:items-end">
                        <!-- Printed from what is saved, not from the draft. -->
                        <a :href="route('tenant.buildings.registry.package', { building: building.id })" target="_blank" rel="noopener" :class="primaryAction">{{ t('buildings.registry_package') }}</a>
                        <div>
                            <label for="rg-sub-on" :class="label">{{ t('buildings.registry_submitted_on') }}</label>
                            <DateInput id="rg-sub-on" v-model="r.registry_submitted_on" :class="field" />
                            <InputError class="mt-1" :message="error('registry_submitted_on')" />
                        </div>
                        <div>
                            <label for="rg-sub-no" :class="label">{{ t('buildings.registry_submitted_no') }}</label>
                            <input id="rg-sub-no" v-model="r.registry_submitted_no" maxlength="50" :class="field" />
                            <InputError class="mt-1" :message="error('registry_submitted_no')" />
                        </div>
                    </div>
                </section>

                <!-- 3. What the municipality gave back. -->
                <section :class="section">
                    <div class="flex items-start justify-between gap-3">
                        <h4 :class="heading">{{ t('buildings.registry_step_answer') }}</h4>
                        <span class="flex shrink-0 items-center gap-1 text-[0.8125rem]" :class="answerDone ? 'text-success-ink' : 'text-muted'">
                            <svg v-if="answerDone" class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10" cy="10" r="8" /><path d="M6.5 10.5l2.5 2.5 4.5-5" /></svg>
                            <svg v-else class="size-5" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true"><circle cx="10" cy="10" r="8" /></svg>
                            <span class="sr-only">{{ t(answerDone ? 'buildings.registry_done' : 'buildings.registry_not_done') }}</span>
                        </span>
                    </div>
                    <p :class="hint">{{ t('buildings.registry_step_answer_hint') }}</p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="rg-code" :class="label">{{ t('buildings.registry_code') }}</label>
                            <input id="rg-code" v-model="r.registry_code" :class="field" />
                            <InputError class="mt-1" :message="error('registry_code')" />
                        </div>
                        <div>
                            <label for="rg-on" :class="label">{{ t('buildings.registered_on') }}</label>
                            <DateInput id="rg-on" v-model="r.registered_on" :class="field" />
                            <InputError class="mt-1" :message="error('registered_on')" />
                        </div>
                    </div>
                </section>

                <!-- Another register, another authority. -->
                <section :class="section">
                    <h4 :class="heading">{{ t('buildings.registry_bulstat_title') }}</h4>
                    <div class="mt-3 max-w-md">
                        <div class="flex items-center gap-1">
                            <label for="rg-bulstat" :class="label">{{ t('buildings.bulstat') }}</label>
                            <button type="button" :class="helpButton" :aria-expanded="!!help.bulstat" aria-controls="rg-help-bulstat" :aria-label="t('buildings.registry_help_field', { name: t('buildings.bulstat') })" @click="toggle('bulstat')">?</button>
                        </div>
                        <input id="rg-bulstat" v-model="r.bulstat" inputmode="numeric" maxlength="13" autocomplete="off" :class="[field, 'figure !mt-0']" />
                        <p v-if="help.bulstat" id="rg-help-bulstat" :class="hint">{{ t('buildings.bulstat_hint') }}</p>
                        <InputError class="mt-1" :message="error('bulstat')" />
                    </div>
                </section>
            </div>
        </template>
    </div>
</template>
