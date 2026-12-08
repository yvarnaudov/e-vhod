<script setup>
import DateInput from '@/Components/DateInput.vue';
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { money, fdate, fperiod, num } from '@/money';
import { t } from '@/i18n';

const props = defineProps({
    unit: Object, statement: Object, resident_count: Number, ownerships: Array, shares_ok: Boolean, occupancies: Array,
    persons: Array, members: { type: Array, default: () => [] }, kinds: Array, can: Object, animals: Array, absences: Array, species: Array, declaration_filed_on: String,
});

const blankPerson = () => ({ name: '', phone: '', email: '' });

const ownerForm = useForm({
    person_id: '', new_person: blankPerson(), share_numerator: 1, share_denominator: 1,
    valid_from: '', valid_to: '', document_ref: '', is_primary_contact: false,
});
const residentForm = useForm({ person_id: '', new_person: blankPerson(), kind: props.kinds[0].value, valid_from: '', valid_to: '', fee_exempt_until: '' });

const animalForm = useForm({ species: props.species[0].value, name: '', vet_passport_number: '', taken_out: true, registered_on: '' });
const absenceForm = useForm({ from_on: '', to_on: '', note: '' });
const declarationForm = useForm({ filed_on: props.declaration_filed_on ?? '' });

const addAnimal = () => animalForm.post(route('tenant.animals.store', { unit: props.unit.id }), { preserveScroll: true, onSuccess: () => animalForm.reset() });
const addAbsence = () => absenceForm.post(route('tenant.absences.store', { unit: props.unit.id }), { preserveScroll: true, onSuccess: () => absenceForm.reset() });
const saveDeclaration = () => declarationForm.put(route('tenant.units.declaration', { unit: props.unit.id }), { preserveScroll: true });
const removeAnimal = (a) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.animals.destroy', { animal: a.id }), { preserveScroll: true }));
const removeAbsence = (a) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.absences.destroy', { absence: a.id }), { preserveScroll: true }));

const debtForm = useForm({ requested_by: '' });
const issueStatement = () => debtForm.post(route('tenant.units.debt-statements.issue', { unit: props.unit.id }), { preserveScroll: true, onSuccess: () => debtForm.reset() });

// A member of the organization without a person record is picked from the same list; the server makes the person from the account.
const MEMBER = 'user:';
const asMember = (data) => (data.person_id?.startsWith(MEMBER) ? { ...data, person_id: '', user_id: data.person_id.slice(MEMBER.length) } : data);
ownerForm.transform(asMember);
residentForm.transform(asMember);

const addOwner = () => ownerForm.post(route('tenant.ownerships.store', { unit: props.unit.id }), { preserveScroll: true, onSuccess: () => ownerForm.reset() });
const addResident = () => residentForm.post(route('tenant.occupancies.store', { unit: props.unit.id }), { preserveScroll: true, onSuccess: () => residentForm.reset() });

const removeOwner = (o) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.ownerships.destroy', { ownership: o.id }), { preserveScroll: true }));
const removeResident = (o) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.occupancies.destroy', { occupancy: o.id }), { preserveScroll: true }));

const remove = () => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.units.destroy', { unit: props.unit.id })));

const title = `${props.unit.type?.name ?? ''} ${props.unit.number}`;

// Mobile first: the base styles are the phone layout, `sm:` and `md:` widen it.
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const statusTone = { open: 'neutral', partial: 'warn', paid: 'success', void: 'muted' };
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
const summary = 'flex min-h-11 cursor-pointer items-center gap-2 rounded-md px-3 text-sm font-medium text-link hover:bg-paper-3';
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :back-href="route('tenant.units.index')" :back-label="t('units.title')">
                {{ title }}
                <template #meta>
                    <span>{{ unit.building?.name }}</span>
                    <span v-if="unit.entrance">{{ t('units.entrance') }} {{ unit.entrance.name }}</span>
                    <span v-if="unit.floor !== null">{{ t('units.floor') }} {{ unit.floor }}</span>
                </template>
                <template v-if="can.manage" #actions>
                    <SecondaryLink :href="route('tenant.units.edit', { unit: unit.id })">{{ t('common.edit') }}</SecondaryLink>
                    <RowAction tone="error" @click="remove">{{ t('common.delete') }}</RowAction>
                </template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-4 lg:grid-cols-4">
                    <DescriptionItem :label="t('units.area')"><span class="figure text-lg font-semibold">{{ num(unit.area) ?? '—' }}</span></DescriptionItem>
                    <DescriptionItem :label="t('units.ideal_parts')"><span class="figure text-lg font-semibold">{{ num(unit.ideal_parts) }}</span></DescriptionItem>
                    <DescriptionItem :label="t('units.resident_count')"><span class="figure text-lg font-semibold">{{ resident_count }}</span></DescriptionItem>
                    <DescriptionItem :label="t('units.cadastre_id')"><span class="figure text-lg font-semibold">{{ unit.cadastre_id ?? '—' }}</span></DescriptionItem>
                </dl>
            </Panel>

            <Panel v-if="statement.can_view" :title="t('charges.statement')" flush>
                <template v-if="statement.can_record" #actions><SecondaryLink :href="route('tenant.payments.create', { unit: unit.id })">{{ t('payments.add') }}</SecondaryLink></template>

                <dl class="grid grid-cols-2 gap-x-4 gap-y-3 border-b border-rule px-4 pb-4 sm:flex sm:flex-wrap sm:gap-x-8 sm:px-6">
                    <DescriptionItem :label="t('charges.owed')"><span class="figure text-lg font-semibold" :class="statement.due === '0.00' ? 'text-success-ink' : 'text-ink'">{{ money(statement.due, statement.currency) }}</span></DescriptionItem>
                    <DescriptionItem v-if="statement.credit !== '0.00'" :label="t('charges.credit')"><span class="figure text-lg font-semibold text-success-ink">{{ money(statement.credit, statement.currency) }}</span></DescriptionItem>
                    <DescriptionItem v-if="statement.overdue !== '0.00'" :label="t('charges.overdue_total')"><span class="figure text-lg font-semibold text-error">{{ money(statement.overdue, statement.currency) }}</span></DescriptionItem>
                </dl>

                <p v-if="!statement.rows.length" class="px-4 py-6 text-center text-sm text-ink-2 sm:px-6">{{ t('common.empty') }}</p>
                <template v-else>
                    <!-- Phone: one card per charge. -->
                    <ul class="divide-y divide-rule md:hidden">
                        <li v-for="c in statement.rows" :key="c.id" class="px-4 py-3" :class="{ 'opacity-60': c.status === 'void' }">
                            <!-- What and when on the left; the amount with its status under it on the right. -->
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <span class="text-sm text-ink">{{ c.description }}</span>
                                    <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                                        <span class="figure text-ink-2">{{ fperiod(c.period) }}</span>
                                        <span class="figure" :class="c.overdue ? 'text-error' : 'text-ink-2'">{{ fdate(c.due_date) }}</span>
                                    </div>
                                </div>
                                <div class="flex shrink-0 flex-col items-end gap-1">
                                    <span class="figure font-semibold">{{ money(c.amount, statement.currency) }}</span>
                                    <StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip>
                                </div>
                            </div>
                        </li>
                    </ul>
                    <!-- From md: the table. -->
                    <div class="hidden overflow-x-auto md:block">
                        <table class="min-w-full divide-y divide-rule text-sm">
                            <tbody class="divide-y divide-rule">
                                <tr v-for="c in statement.rows" :key="c.id" :class="{ 'opacity-60': c.status === 'void' }">
                                    <td class="figure whitespace-nowrap px-6 py-2.5 text-ink-2">{{ fperiod(c.period) }}</td>
                                    <td class="px-4 py-2.5 text-ink">{{ c.description }}</td>
                                    <td class="figure whitespace-nowrap px-4 py-2.5 text-right font-medium">{{ money(c.amount, statement.currency) }}</td>
                                    <td class="figure whitespace-nowrap px-4 py-2.5" :class="c.overdue ? 'text-error' : 'text-ink-2'">{{ fdate(c.due_date) }}</td>
                                    <td class="px-6 py-2.5"><StatusChip :tone="statusTone[c.status] ?? 'neutral'">{{ c.status_label }}</StatusChip></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <div v-if="statement.payments.length" class="border-t border-rule px-4 py-4 sm:px-6">
                    <h3 class="panel-sub text-sm font-medium text-ink">{{ t('payments.title') }}</h3>
                    <ul class="mt-2 space-y-2 text-sm">
                        <li v-for="p in statement.payments" :key="p.id" class="flex flex-wrap items-center gap-x-4 gap-y-0.5" :class="{ 'line-through opacity-60': p.void }">
                            <Link :href="route('tenant.payments.show', { payment: p.id })" :class="['figure font-medium text-ink', link]">{{ p.receipt_number }}</Link>
                            <span class="figure text-ink-2">{{ fdate(p.received_on) }}</span>
                            <span class="figure font-medium">{{ money(p.amount, statement.currency) }}</span>
                            <span class="text-ink-2">{{ p.method_label }}</span>
                        </li>
                    </ul>
                </div>

                <!-- Debt papers: the document for the presence or absence of debts (чл. 23, ал. 1, т. 12) and a draft application for an order for execution (чл. 38, ал. 2). -->
                <div class="border-t border-rule px-4 py-4 sm:px-6">
                    <h3 class="panel-sub text-sm font-medium text-ink">{{ t('debts.title') }}</h3>
                    <p class="mt-1 text-[0.8125rem] text-ink-2">{{ t('debts.hint') }}</p>
                    <form class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="issueStatement">
                        <FormField for="debt-requested" :label="t('debts.requested_by')" class="sm:w-80"><input id="debt-requested" v-model="debtForm.requested_by" :class="field" /></FormField>
                        <PrimaryButton :disabled="debtForm.processing" class="w-full sm:w-auto">{{ t('debts.issue') }}</PrimaryButton>
                        <SecondaryLink v-if="statement.can_application" plain class="w-full text-center sm:w-auto" :href="route('tenant.units.execution-application', { unit: unit.id })">{{ t('debts.application') }}</SecondaryLink>
                    </form>
                    <ul v-if="statement.issued.length" class="mt-3 space-y-1 text-sm">
                        <li v-for="d in statement.issued" :key="d.id" class="flex flex-wrap items-center gap-x-4 gap-y-0.5">
                            <a :href="route('tenant.debt-statements.download', { statement: d.id })" class="figure font-medium text-link hover:underline">№ {{ d.number }}</a>
                            <span class="figure text-ink-2">{{ fdate(d.issued_on) }}</span>
                            <span :class="d.has_debts ? 'text-warn-ink' : 'text-success-ink'">{{ d.has_debts ? t('debts.with_debts') : t('debts.without_debts') }}</span>
                            <span v-if="d.requested_by" class="text-ink-2">{{ d.requested_by }}</span>
                        </li>
                    </ul>
                </div>
            </Panel>

            <Panel :title="t('units.owners')" flush>
                <p v-if="!shares_ok" class="mx-4 mb-3 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink sm:mx-6">{{ t('units.shares_warning') }}</p>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="o in ownerships" :key="o.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-6" :class="{ 'opacity-60': !o.active }">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1"><span class="font-medium text-ink">{{ o.person.name }}</span><StatusChip v-if="o.is_primary_contact" tone="accent">{{ t('units.primary_contact') }}</StatusChip></div>
                            <p v-if="o.person.phone || o.person.email" class="mt-0.5 break-words text-sm text-ink-2">{{ o.person.phone }} {{ o.person.email }}</p>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-0.5 text-sm text-ink-2">
                            <span class="figure font-medium text-ink">{{ o.share_numerator }}/{{ o.share_denominator }}</span>
                            <span class="figure">{{ t('units.valid_from') }} {{ o.valid_from }}</span>
                            <span v-if="o.valid_to" class="figure">{{ t('units.valid_to') }} {{ o.valid_to }}</span>
                            <span v-if="o.fee_exempt_until" class="figure">{{ t('units.fee_exempt_until') }} {{ o.fee_exempt_until }}</span>
                        </div>
                        <RowAction v-if="can.manage" tone="neutral" class="-ms-3 self-start sm:ms-0 sm:self-auto" @click="removeOwner(o)">{{ t('units.remove') }}</RowAction>
                    </li>
                </ul>

                <details v-if="can.manage" class="border-t border-rule px-1 py-1 sm:px-3" :open="ownerForm.hasErrors">
                    <summary :class="summary">{{ t('units.add_owner') }}</summary>
                    <form class="grid gap-3 px-3 pb-4 pt-2 sm:grid-cols-6 sm:px-3" @submit.prevent="addOwner">
                        <SelectInput v-model="ownerForm.person_id" :aria-label="t('units.select_person')" class="sm:col-span-3">
                            <option value="">{{ t('units.select_person') }}</option>
                            <option v-for="p in persons" :key="p.id" :value="p.id">{{ p.name }}</option>
                            <optgroup v-if="members.length" :label="t('units.members_without_person')">
                                <option v-for="m in members" :key="m.user_id" :value="MEMBER + m.user_id">{{ m.name }} · {{ m.email }}</option>
                            </optgroup>
                        </SelectInput>
                        <input v-model="ownerForm.new_person.name" :placeholder="t('units.new_person')" :aria-label="t('units.new_person')" :class="[field, 'sm:col-span-3']" />
                        <input v-model="ownerForm.new_person.phone" :placeholder="t('units.phone')" :aria-label="t('units.phone')" :class="[field, 'sm:col-span-3']" />
                        <input v-model="ownerForm.new_person.email" type="email" :placeholder="t('units.email')" :aria-label="t('units.email')" :class="[field, 'sm:col-span-3']" />
                        <FormField :label="t('units.share')" class="sm:col-span-2">
                            <div class="flex items-center gap-2">
                                <input v-model="ownerForm.share_numerator" type="number" min="1" inputmode="numeric" :aria-label="t('units.share')" :class="field" />
                                <span aria-hidden="true">/</span>
                                <input v-model="ownerForm.share_denominator" type="number" min="1" inputmode="numeric" :aria-label="t('units.share')" :class="field" />
                            </div>
                        </FormField>
                        <FormField for="o-from" :label="t('units.valid_from')" class="sm:col-span-2"><DateInput id="o-from" v-model="ownerForm.valid_from" :class="field" /></FormField>
                        <FormField for="o-to" :label="t('units.valid_to')" class="sm:col-span-2"><DateInput id="o-to" v-model="ownerForm.valid_to" :class="field" /></FormField>
                        <input v-model="ownerForm.document_ref" :placeholder="t('units.document_ref')" :aria-label="t('units.document_ref')" :class="[field, 'sm:col-span-4']" />
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:col-span-2"><input v-model="ownerForm.is_primary_contact" type="checkbox" class="size-5 rounded" />{{ t('units.primary_contact') }}</label>
                        <div class="sm:col-span-6"><InputError :message="ownerForm.errors.person_id || ownerForm.errors.user_id || ownerForm.errors['new_person.name'] || ownerForm.errors.share_denominator || ownerForm.errors.valid_to" /></div>
                        <div class="sm:col-span-6"><PrimaryButton :disabled="ownerForm.processing" class="w-full sm:w-auto">{{ t('units.add_owner') }}</PrimaryButton></div>
                    </form>
                </details>
            </Panel>

            <Panel :title="t('units.residents')" flush>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="o in occupancies" :key="o.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-6">
                        <span class="min-w-0 flex-1 font-medium text-ink">{{ o.person.name }}</span>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-0.5 text-sm text-ink-2">
                            <span>{{ o.kind_label }}</span>
                            <span class="figure">{{ t('units.valid_from') }} {{ o.valid_from }}</span>
                            <span v-if="o.valid_to" class="figure">{{ t('units.valid_to') }} {{ o.valid_to }}</span>
                        </div>
                        <RowAction v-if="can.manage" tone="neutral" class="-ms-3 self-start sm:ms-0 sm:self-auto" @click="removeResident(o)">{{ t('units.remove') }}</RowAction>
                    </li>
                </ul>

                <details v-if="can.manage" class="border-t border-rule px-1 py-1 sm:px-3" :open="residentForm.hasErrors">
                    <summary :class="summary">{{ t('units.add_resident') }}</summary>
                    <form class="grid gap-3 px-3 pb-4 pt-2 sm:grid-cols-6 sm:px-3" @submit.prevent="addResident">
                        <SelectInput v-model="residentForm.person_id" :aria-label="t('units.select_person')" class="sm:col-span-3">
                            <option value="">{{ t('units.select_person') }}</option>
                            <option v-for="p in persons" :key="p.id" :value="p.id">{{ p.name }}</option>
                            <optgroup v-if="members.length" :label="t('units.members_without_person')">
                                <option v-for="m in members" :key="m.user_id" :value="MEMBER + m.user_id">{{ m.name }} · {{ m.email }}</option>
                            </optgroup>
                        </SelectInput>
                        <input v-model="residentForm.new_person.name" :placeholder="t('units.new_person')" :aria-label="t('units.new_person')" :class="[field, 'sm:col-span-3']" />
                        <SelectInput v-model="residentForm.kind" :aria-label="t('units.add_resident')" class="sm:col-span-3"><option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option></SelectInput>
                        <FormField for="r-exempt" :label="t('units.fee_exempt_until')" :hint="t('units.fee_exempt_hint')" class="sm:col-span-3"><DateInput id="r-exempt" v-model="residentForm.fee_exempt_until" :class="field" /></FormField>
                        <div class="sm:col-span-6"><InputError :message="residentForm.errors.person_id || residentForm.errors.user_id || residentForm.errors['new_person.name'] || residentForm.errors.fee_exempt_until" /></div>
                        <div class="sm:col-span-6"><PrimaryButton :disabled="residentForm.processing" class="w-full sm:w-auto">{{ t('units.add_resident') }}</PrimaryButton></div>
                    </form>
                </details>
            </Panel>

            <!-- The book of the етажна собственост (ЗУЕС чл. 7): animals, the time the unit is not used, and the declaration. -->
            <Panel :title="t('units.animals')" flush>
                <p class="px-4 pb-3 text-sm text-ink-2 sm:px-6">{{ t('units.animals_hint') }}</p>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="a in animals" :key="a.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-6">
                        <span class="min-w-0 flex-1 font-medium text-ink">{{ a.species_label }}<span v-if="a.name"> · {{ a.name }}</span></span>
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-0.5 text-sm text-ink-2">
                            <span v-if="a.vet_passport_number" class="figure">{{ t('units.passport') }} {{ a.vet_passport_number }}</span>
                            <span v-if="a.registered_on" class="figure">{{ t('units.registered_on') }} {{ fdate(a.registered_on) }}</span>
                            <span v-if="!a.taken_out">{{ t('units.not_taken_out') }}</span>
                        </div>
                        <RowAction v-if="can.manage" tone="neutral" class="-ms-3 self-start sm:ms-0 sm:self-auto" @click="removeAnimal(a)">{{ t('units.remove') }}</RowAction>
                    </li>
                </ul>
                <details v-if="can.manage" class="border-t border-rule px-1 py-1 sm:px-3" :open="animalForm.hasErrors">
                    <summary :class="summary">{{ t('units.add_animal') }}</summary>
                    <form class="grid gap-3 px-3 pb-4 pt-2 sm:grid-cols-6 sm:px-3" @submit.prevent="addAnimal">
                        <SelectInput v-model="animalForm.species" :aria-label="t('units.species')" class="sm:col-span-2"><option v-for="s in species" :key="s.value" :value="s.value">{{ s.label }}</option></SelectInput>
                        <input v-model="animalForm.name" :placeholder="t('units.animal_name')" :aria-label="t('units.animal_name')" :class="[field, 'sm:col-span-2']" />
                        <input v-model="animalForm.vet_passport_number" :placeholder="t('units.passport')" :aria-label="t('units.passport')" :required="animalForm.species === 'dog'" :class="[field, 'sm:col-span-2']" />
                        <FormField for="a-registered" :label="t('units.registered_on')" class="sm:col-span-2"><DateInput id="a-registered" v-model="animalForm.registered_on" :class="field" /></FormField>
                        <label class="flex min-h-11 items-center gap-3 text-sm text-ink sm:col-span-4"><input v-model="animalForm.taken_out" type="checkbox" class="size-5 rounded" />{{ t('units.taken_out') }}</label>
                        <div class="sm:col-span-6"><InputError :message="animalForm.errors.species || animalForm.errors.vet_passport_number || animalForm.errors.registered_on" /></div>
                        <div class="sm:col-span-6"><PrimaryButton :disabled="animalForm.processing" class="w-full sm:w-auto">{{ t('units.add_animal') }}</PrimaryButton></div>
                    </form>
                </details>
            </Panel>

            <Panel :title="t('units.absences')" flush>
                <p class="px-4 pb-3 text-sm text-ink-2 sm:px-6">{{ t('units.absences_hint') }}</p>
                <ul class="divide-y divide-rule border-t border-rule">
                    <li v-for="a in absences" :key="a.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-6">
                        <span class="figure min-w-0 flex-1 font-medium text-ink">{{ fdate(a.from_on) }} — {{ a.to_on ? fdate(a.to_on) : '…' }}<span v-if="a.note" class="font-normal text-ink-2"> · {{ a.note }}</span></span>
                        <RowAction v-if="can.manage" tone="neutral" class="-ms-3 self-start sm:ms-0 sm:self-auto" @click="removeAbsence(a)">{{ t('units.remove') }}</RowAction>
                    </li>
                </ul>
                <details v-if="can.manage" class="border-t border-rule px-1 py-1 sm:px-3" :open="absenceForm.hasErrors">
                    <summary :class="summary">{{ t('units.add_absence') }}</summary>
                    <form class="grid gap-3 px-3 pb-4 pt-2 sm:grid-cols-6 sm:px-3" @submit.prevent="addAbsence">
                        <FormField for="ab-from" :label="t('units.valid_from')" class="sm:col-span-2"><DateInput id="ab-from" v-model="absenceForm.from_on" required :class="field" /></FormField>
                        <FormField for="ab-to" :label="t('units.valid_to')" class="sm:col-span-2"><DateInput id="ab-to" v-model="absenceForm.to_on" :class="field" /></FormField>
                        <FormField for="ab-note" :label="t('units.absence_note')" class="sm:col-span-2"><input id="ab-note" v-model="absenceForm.note" :class="field" /></FormField>
                        <div class="sm:col-span-6"><InputError :message="absenceForm.errors.from_on || absenceForm.errors.to_on" /></div>
                        <div class="sm:col-span-6"><PrimaryButton :disabled="absenceForm.processing" class="w-full sm:w-auto">{{ t('units.add_absence') }}</PrimaryButton></div>
                    </form>
                </details>
            </Panel>

            <Panel :title="t('units.declaration')">
                <p class="text-sm text-ink-2">{{ t('units.declaration_hint') }}</p>
                <p class="mt-2 text-sm" :class="declaration_filed_on ? 'text-success-ink' : 'text-warn-ink'">{{ declaration_filed_on ? `${t('units.declaration_filed')} ${fdate(declaration_filed_on)}` : t('units.declaration_missing') }}</p>
                <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <SecondaryLink external :href="route('tenant.units.declaration.show', { unit: unit.id })">{{ t('units.declaration_print') }}</SecondaryLink>
                    <form v-if="can.manage" class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="saveDeclaration">
                        <FormField for="decl-filed" :label="t('units.declaration_filed')"><DateInput id="decl-filed" v-model="declarationForm.filed_on" :class="field" /></FormField>
                        <PrimaryButton :disabled="declarationForm.processing">{{ t('units.declaration_save') }}</PrimaryButton>
                    </form>
                </div>
                <InputError class="mt-1" :message="declarationForm.errors.filed_on" />
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.panel-sub { min-width: 0; overflow-wrap: break-word; }
</style>
