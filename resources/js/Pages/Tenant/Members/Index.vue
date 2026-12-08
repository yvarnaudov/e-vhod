<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import BuildingScopePicker from '@/Components/BuildingScopePicker.vue';
import DrawerForm from '@/Components/DrawerForm.vue';
import FormField from '@/Components/FormField.vue';
import InputError from '@/Components/InputError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ can_create_person: Boolean, members: Array, invitations: Array, roles: Array, buildings: Array });

const me = usePage().props.auth.user;

const form = useForm({ email: '', role_id: props.roles[0]?.id ?? '', restricted: false, building_ids: [] });

const invite = () => form.post(route('tenant.members.invite'), { preserveScroll: true, onSuccess: () => form.reset('email', 'restricted', 'building_ids') });

const buildingNames = (ids) => props.buildings.filter((b) => ids.includes(b.id)).map((b) => b.name).join(', ');

// One member, opened by a click on their name: role, status, the buildings they may work in, the person they are, and removing them.
// The list itself only shows; everything is changed here and saved at once (DrawerForm).
const open = ref(null);
const edit = useForm({ role_id: '', status: 'active', restricted: false, building_ids: [] });
const show = (member) => {
    const values = { role_id: member.role_id, status: member.status, restricted: member.restricted, building_ids: [...member.building_ids] };
    edit.defaults(values);
    edit.reset();
    edit.clearErrors();
    open.value = member;
};
const close = () => (open.value = null);
const save = () =>
    edit.transform((d) => ({ ...d, building_ids: d.restricted ? d.building_ids : [] }))
        .put(route('tenant.members.update', { membership: open.value.id }), { preserveScroll: true, preserveState: true, onSuccess: close });

const remove = (member) => {
    ask(t('members.confirm_remove'), { danger: true, confirmLabel: t('members.remove') }).then((ok) => ok && router.delete(route('tenant.members.destroy', { membership: member.id }), { preserveScroll: true, onSuccess: close }));
};

const createPerson = (member) => router.post(route('tenant.members.person', { membership: member.id }), {}, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => (open.value = props.members.find((m) => m.id === member.id) ?? null), // the panel shows the person just made
});

const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';

const errors = () => usePage().props.errors;
</script>

<template>
    <Head :title="t('members.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('members.title') }}</PageHeader></template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <InputError v-if="errors().membership && !open" :message="errors().membership" />

            <!-- Phone: one card per member. -->
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel xl:hidden">
                <li v-for="member in members" :key="member.id" class="px-4 py-3">
                    <button type="button" :class="[link, 'text-start font-medium text-ink']" @click="show(member)">{{ member.name }}</button>
                    <p class="break-all text-sm text-ink-2">{{ member.email }}</p>
                    <p v-if="member.person" class="text-sm text-ink-2">{{ t('members.person') }}: <span class="text-ink">{{ member.person }}</span></p>
                    <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-ink-2">
                        <span class="text-ink">{{ member.role }}</span>
                        <span>{{ member.restricted ? buildingNames(member.building_ids) : t('members.scope_all') }}</span>
                        <StatusChip :tone="member.status === 'active' ? 'success' : 'muted'">{{ member.status_label }}</StatusChip>
                        <StatusChip :tone="member.two_factor ? 'success' : 'muted'">{{ member.two_factor ? t('members.two_factor_card_on') : t('members.two_factor_card_off') }}</StatusChip>
                    </div>
                </li>
            </ul>

            <!-- From xl: the table. -->
            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel xl:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('members.name') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('members.email') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('members.role') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('members.scope') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('members.status') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('members.two_factor') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-for="member in members" :key="member.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td class="px-4 py-2.5">
                                <button type="button" :class="[link, 'text-start font-medium text-ink']" @click="show(member)">{{ member.name }}</button>
                                <p v-if="member.person" class="text-xs text-ink-2">{{ t('members.person') }}: {{ member.person }}</p>
                            </td>
                            <td class="px-4 py-2.5 text-ink-2">{{ member.email }}</td>
                            <td class="px-4 py-2.5 text-ink">{{ member.role }}</td>
                            <td class="px-4 py-2.5 text-ink-2">{{ member.restricted ? buildingNames(member.building_ids) : t('members.scope_all') }}</td>
                            <td class="px-4 py-2.5"><StatusChip :tone="member.status === 'active' ? 'success' : 'muted'">{{ member.status_label }}</StatusChip></td>
                            <td class="px-4 py-2.5"><StatusChip :tone="member.two_factor ? 'success' : 'muted'">{{ member.two_factor ? t('members.two_factor_on') : t('members.two_factor_off') }}</StatusChip></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <DrawerForm :show="open !== null" :title="open?.name ?? ''" :dirty="edit.isDirty" :processing="edit.processing" @close="close" @submit="save">
                <template v-if="open">
                    <p class="break-all text-sm text-ink-2">{{ open.email }}</p>
                    <p v-if="errors().membership" class="mt-3 rounded-md bg-error-tint px-3 py-2 text-sm text-error" role="alert">{{ errors().membership }}</p>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <FormField for="m-role" :label="t('members.role')" :error="edit.errors.role_id"><SelectInput id="m-role" v-model="edit.role_id"><option v-for="role in roles" :key="role.id" :value="role.id">{{ role.name }}</option></SelectInput></FormField>
                        <FormField for="m-status" :label="t('members.status')" :error="edit.errors.status"><SelectInput id="m-status" v-model="edit.status"><option value="active">{{ t('members.active') }}</option><option value="disabled">{{ t('members.disabled') }}</option></SelectInput></FormField>
                    </div>
                    <div class="mt-5">
                        <p class="text-sm font-medium text-ink">{{ t('members.scope') }}</p>
                        <div class="mt-1"><BuildingScopePicker v-model="edit" :buildings="buildings" name="scope-edit" /></div>
                        <InputError class="mt-2" :message="edit.errors.building_ids" />
                    </div>
                    <div class="mt-5 border-t border-rule pt-4">
                        <p class="text-sm font-medium text-ink">{{ t('members.person') }}</p>
                        <p v-if="open.person" class="mt-1 text-sm text-ink">{{ open.person }}</p>
                        <template v-else>
                            <p class="mt-1 text-sm text-ink-2">{{ t('members.no_person') }}</p>
                            <SecondaryButton v-if="can_create_person" class="mt-2" @click="createPerson(open)">{{ t('members.create_person') }}</SecondaryButton>
                        </template>
                    </div>
                    <div v-if="open.email !== me.email" class="mt-5 border-t border-rule pt-4">
                        <p class="text-sm font-medium text-ink">{{ t('common.more_actions') }}</p>
                        <SecondaryButton danger class="mt-2" @click="remove(open)">{{ t('members.remove_from') }}</SecondaryButton>
                    </div>
                </template>
            </DrawerForm>

            <Panel v-if="invitations.length" :title="t('members.pending')" flush>
                <ul class="divide-y divide-rule border-t border-rule text-sm">
                    <li v-for="invitation in invitations" :key="invitation.id" class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-center sm:gap-4 sm:px-6">
                        <span class="min-w-0 flex-1 break-all font-medium text-ink">{{ invitation.email }}</span>
                        <span class="text-ink-2">{{ invitation.role }}</span>
                        <span class="text-ink-2">{{ invitation.restricted ? buildingNames(invitation.building_ids) : t('members.scope_all') }}</span>
                        <StatusChip v-if="invitation.expired" tone="error">{{ t('members.expired') }}</StatusChip>
                        <span v-else class="text-[0.8125rem] text-muted">{{ t('members.expires') }} <span class="figure">{{ fdate(invitation.expires_at) }}</span></span>
                        <span class="-ms-3 flex sm:ms-0">
                            <RowAction @click="router.post(route('tenant.invitations.resend', { invitation: invitation.id }), {}, { preserveScroll: true })">{{ t('members.resend') }}</RowAction>
                            <RowAction tone="neutral" @click="router.delete(route('tenant.invitations.revoke', { invitation: invitation.id }), { preserveScroll: true })">{{ t('members.revoke') }}</RowAction>
                        </span>
                    </li>
                </ul>
            </Panel>

            <Panel :title="t('members.invite')">
                <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="invite">
                    <FormField for="email" :label="t('members.email')" :error="form.errors.email"><TextInput id="email" type="email" class="block w-full" v-model="form.email" required /></FormField>
                    <FormField for="role_id" :label="t('members.role')" :error="form.errors.role_id"><SelectInput id="role_id" v-model="form.role_id"><option v-for="role in roles" :key="role.id" :value="role.id">{{ role.name }}</option></SelectInput></FormField>
                    <div class="sm:col-span-2">
                        <p class="text-sm font-medium text-ink">{{ t('members.scope') }}</p>
                        <div class="mt-1"><BuildingScopePicker v-model="form" :buildings="buildings" name="scope-invite" /></div>
                        <InputError class="mt-2" :message="form.errors.building_ids" />
                    </div>
                    <div class="sm:col-span-2"><PrimaryButton :disabled="form.processing" class="w-full sm:w-auto">{{ t('members.invite_button') }}</PrimaryButton></div>
                </form>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
