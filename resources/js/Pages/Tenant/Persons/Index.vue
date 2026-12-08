<script setup>
import { ask } from '@/confirm';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import PageHeader from '@/Components/PageHeader.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ persons: Object, filters: Object, can: Object, invitable: { type: Number, default: 0 } });

const canManage = usePage().props.auth.can.includes('persons.manage');
const link = 'underline decoration-control underline-offset-4 transition-colors duration-(--dur-micro) hover:text-link hover:decoration-link';
const q = ref(props.filters.q ?? '');

const search = () => router.get(route('tenant.persons.index'), q.value ? { q: q.value } : {}, { preserveState: true });
const remove = (p) => ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(route('tenant.persons.destroy', { person: p.id })));

// Bulk invite: tick persons on this page, or invite everybody in the organization who can be invited.
const selected = ref([]);
const isSelectable = (p) => props.can.invite && p.can_invite && !p.portal;
const selectable = computed(() => props.persons.data.filter(isSelectable));
const allTicked = computed(() => selectable.value.length > 0 && selectable.value.every((p) => selected.value.includes(p.id)));
const toggleAll = () => (selected.value = allTicked.value ? [] : selectable.value.map((p) => p.id));
watch(() => props.persons.data, () => (selected.value = []));
const sending = ref(false);
// An invite waiting for the confirmation modal: one person ({ person }) or many ({ data, count }).
const pending = ref(null);
const invite = (person) => (pending.value = { person });
const bulk = (data, count) => (pending.value = { data, count });
const send = () => {
    const { person, data } = pending.value;
    const url = person ? route('tenant.persons.invite-portal', { person: person.id }) : route('tenant.persons.invite-portal-bulk');
    router.post(url, person ? {} : data, {
        preserveScroll: true,
        onStart: () => (sending.value = true),
        onFinish: () => {
            sending.value = false;
            pending.value = null;
        },
        onSuccess: () => (selected.value = []),
    });
};
const inviteSelected = () => bulk({ ids: selected.value }, selected.value.length);
const inviteAll = () => bulk({ all: true }, props.invitable);

// An anonymised person has no form any more: deleting it is the one action left on its row.
const anyAnonymised = computed(() => props.persons.data.some((p) => p.anonymised));
const showPortal = () => props.can.invite || props.persons.data.some((p) => p.portal);
</script>

<template>
    <Head :title="t('persons.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('persons.title') }}
                <template v-if="canManage" #actions><PrimaryLink :href="route('tenant.persons.create')">{{ t('persons.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="mx-auto max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <form @submit.prevent="search">
                <input v-model="q" type="search" :placeholder="t('persons.search')" :aria-label="t('persons.search')" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10 sm:max-w-sm" />
            </form>

            <div v-if="can.invite && (invitable > 0 || selectable.length)" class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg bg-paper-2 px-4 py-3 shadow-panel">
                <label v-if="selectable.length" class="flex min-h-11 items-center gap-3 text-sm text-ink"><input type="checkbox" class="size-5 rounded" :checked="allTicked" @change="toggleAll" />{{ t('persons.select_all') }}</label>
                <SecondaryButton v-if="selected.length" type="button" :disabled="sending" @click="inviteSelected">{{ t('persons.invite_selected', { count: selected.length }) }}</SecondaryButton>
                <SecondaryButton v-if="invitable > 0" type="button" :disabled="sending" @click="inviteAll">{{ t('persons.invite_all', { count: invitable }) }}</SecondaryButton>
            </div>

            <!-- Phone: one card per person. -->
            <ul class="divide-y divide-rule overflow-hidden rounded-lg bg-paper-2 shadow-panel xl:hidden">
                <li v-if="!persons.data.length" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</li>
                <li v-for="p in persons.data" :key="p.id" class="px-4 py-3">
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <input v-if="isSelectable(p)" v-model="selected" type="checkbox" :value="p.id" class="size-5 rounded" :aria-label="t('persons.select', { name: p.name })" />
                        <Link v-if="canManage && !p.anonymised" :href="route('tenant.persons.edit', { person: p.id })" :class="[link, 'font-medium text-ink']">{{ p.name }}</Link>
                        <span v-else class="font-medium text-ink">{{ p.name }}</span>
                        <StatusChip v-if="p.anonymised" tone="muted">{{ t('persons.anonymised') }}</StatusChip>
                    </div>
                    <p v-if="p.phone" class="mt-0.5 text-sm text-ink-2">{{ p.phone }}</p>
                    <p v-if="p.email" class="break-words text-sm text-ink-2">{{ p.email }}</p>
                    <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-ink-2">
                        <span>{{ t('persons.units') }} <span class="figure text-ink">{{ p.ownerships_count }}</span></span>
                        <StatusChip v-if="p.portal === 'active'" tone="success">{{ t('persons.portal_active') }}</StatusChip>
                        <StatusChip v-else-if="p.portal === 'invited'" tone="warn">{{ t('persons.portal_invited') }}</StatusChip>
                    </div>
                    <div v-if="(can.invite && p.can_invite && !p.portal) || (canManage && p.anonymised)" class="mt-1 -ms-3 flex flex-wrap">
                        <RowAction v-if="can.invite && p.can_invite && !p.portal" @click="invite(p)">{{ t('persons.invite_portal') }}</RowAction>
                        <RowAction v-if="canManage && p.anonymised" tone="neutral" @click="remove(p)">{{ t('common.delete') }}</RowAction>
                    </div>
                </li>
            </ul>

            <!-- From xl: the table. -->
            <div class="hidden overflow-x-auto rounded-lg bg-paper-2 shadow-panel xl:block">
                <table class="min-w-full divide-y divide-rule text-sm">
                    <thead class="bg-paper-3 text-left text-ink-2">
                        <tr>
                            <th v-if="can.invite" scope="col" class="w-10 px-4 py-3"><input v-if="selectable.length" type="checkbox" class="size-5 rounded" :checked="allTicked" :aria-label="t('persons.select_all')" @change="toggleAll" /></th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('persons.name') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('persons.phone') }}</th>
                            <th scope="col" class="px-4 py-3 font-medium">{{ t('persons.email') }}</th>
                            <th scope="col" class="px-4 py-3 text-right font-medium">{{ t('persons.units') }}</th>
                            <th v-if="showPortal()" scope="col" class="px-4 py-3 font-medium">{{ t('persons.portal') }}</th>
                            <th v-if="canManage && anyAnonymised" scope="col" class="px-4 py-3 text-right font-medium"><span class="sr-only">{{ t('common.actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-rule">
                        <tr v-if="!persons.data.length"><td colspan="7" class="px-4 py-8 text-center text-ink-2">{{ t('common.empty') }}</td></tr>
                        <tr v-for="p in persons.data" :key="p.id" class="transition-colors duration-(--dur-micro) hover:bg-paper">
                            <td v-if="can.invite" class="px-4 py-2.5"><input v-if="isSelectable(p)" v-model="selected" type="checkbox" :value="p.id" class="size-5 rounded" :aria-label="t('persons.select', { name: p.name })" /></td>
                            <td class="whitespace-nowrap px-4 py-2.5 font-medium text-ink"><Link v-if="canManage && !p.anonymised" :href="route('tenant.persons.edit', { person: p.id })" :class="link">{{ p.name }}</Link><template v-else>{{ p.name }}</template><StatusChip v-if="p.anonymised" tone="muted" class="ms-2">{{ t('persons.anonymised') }}</StatusChip></td>
                            <td class="whitespace-nowrap px-4 py-2.5 text-ink-2">{{ p.phone }}</td>
                            <td class="max-w-[14rem] truncate px-4 py-2.5 text-ink-2" :title="p.email">{{ p.email }}</td>
                            <td class="figure px-4 py-2.5 text-right text-ink">{{ p.ownerships_count }}</td>
                            <td v-if="showPortal()" class="whitespace-nowrap px-4 py-2.5">
                                <StatusChip v-if="p.portal === 'active'" tone="success">{{ t('persons.portal_active') }}</StatusChip>
                                <StatusChip v-else-if="p.portal === 'invited'" tone="warn">{{ t('persons.portal_invited') }}</StatusChip>
                                <RowAction v-else-if="can.invite && p.can_invite" class="-ms-3 whitespace-nowrap" @click="invite(p)">{{ t('persons.invite_portal') }}</RowAction>
                            </td>
                            <td v-if="canManage && anyAnonymised" class="px-2 py-1 text-right"><RowAction v-if="p.anonymised" tone="neutral" @click="remove(p)">{{ t('common.delete') }}</RowAction></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pager :paginator="persons" />

            <Modal :show="pending !== null" max-width="md" :label="t('persons.invite_bulk_title')" @close="!sending && (pending = null)">
                <div v-if="pending" class="p-5 sm:p-6">
                    <h2 class="text-lg font-semibold text-ink">{{ t('persons.invite_bulk_title') }}</h2>
                    <p v-if="pending.person" class="mt-2 break-words text-sm text-ink">{{ t('persons.invite_portal_confirm', { email: pending.person.email }) }}</p>
                    <template v-else>
                        <p class="mt-2 text-sm text-ink">{{ t('persons.invite_bulk_confirm', { count: pending.count }) }}</p>
                        <p class="mt-2 text-sm text-ink-2">{{ t('persons.invite_bulk_hint') }}</p>
                    </template>
                    <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <SecondaryButton type="button" :disabled="sending" @click="pending = null">{{ t('common.cancel') }}</SecondaryButton>
                        <PrimaryButton type="button" :disabled="sending" @click="send">{{ pending.person ? t('persons.invite_portal') : t('persons.invite_bulk_send') }}</PrimaryButton>
                    </div>
                </div>
            </Modal>
        </div>
    </AuthenticatedLayout>
</template>
