<script setup>
import PrimaryButton from '@/Components/PrimaryButton.vue';
import InputError from '@/Components/InputError.vue';
import Panel from '@/Components/Panel.vue';
import ProxyFields from '@/Components/Assemblies/ProxyFields.vue';
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useMinWidth } from '@/media';
import { t } from '@/i18n';

const props = defineProps({ assembly: Object, units: Array, editable: Boolean, proxyOptions: Object });

const rows = ref(props.units.map((u) => ({ ...u })));

// Owners can mark themselves present from the portal while this page is open: rows nobody here has touched follow the server,
// rows being edited here keep what was typed (so saving never takes back somebody else's check-in).
let base = Object.fromEntries(props.units.map((u) => [u.id, JSON.stringify(u)]));
watch(() => props.units, (units) => {
    rows.value = units.map((u) => {
        const local = rows.value.find((r) => r.id === u.id);

        return local && JSON.stringify(local) !== base[u.id] ? local : { ...u };
    });
    base = Object.fromEntries(units.map((u) => [u.id, JSON.stringify(u)]));
}, { deep: true });
const processing = ref(false);
const errors = () => usePage().props.errors;

const presentParts = computed(() => rows.value.filter((r) => r.present).reduce((sum, r) => sum + Number(r.ideal_parts), 0));
const presentPct = computed(() => (props.assembly.total_parts > 0 ? (presentParts.value / props.assembly.total_parts) * 100 : 0));
const needed = props.assembly.quorum_required_pct;
const reached = computed(() => needed === 0 || presentPct.value > needed);

const save = () => {
    processing.value = true;
    router.put(
        route('tenant.assemblies.attendance', { assembly: props.assembly.id }),
        {
            entries: rows.value.filter((r) => r.present).map((r) => ({
                unit_id: r.id, attendee_person_id: r.attendee_person_id || null, proxy_name: r.proxy_name || null, proxy_kind: r.proxy_kind || null, proxy_form: r.proxy_form || null,
                proxy_certification: r.proxy_certification || null, proxy_document: r.proxy_document || null, via: r.via === 'online' ? 'online' : 'in_person',
            })),
        },
        { preserveScroll: true, onFinish: () => (processing.value = false) },
    );
};

// Mobile first: a card per unit on a phone, the table from md (one of them in the page, never both).
const wide = useMinWidth(48);
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const small = 'h-9 rounded-md border-control bg-paper-2 py-1 text-xs text-ink placeholder:text-muted';
</script>

<template>
    <Panel :title="t('assemblies.attendance')" flush>
        <template #actions>
            <p class="flex flex-wrap items-baseline gap-x-2 text-sm">
                <span class="figure font-medium" :class="reached ? 'text-success-ink' : 'text-error'">{{ t('assemblies.quorum') }}: {{ presentPct.toFixed(2) }} %</span>
                <span class="text-ink-2">({{ needed === 0 ? t('assemblies.quorum_none') : t('assemblies.quorum_needed', { pct: needed }) }})</span>
            </p>
        </template>
        <div class="mx-4 h-2 overflow-hidden rounded-full bg-paper-3 sm:mx-6" aria-hidden="true"><div class="h-full origin-left rounded-full" :class="reached ? 'bg-success-ink' : 'bg-warn-ink'" :style="{ transform: `scaleX(${Math.min(100, presentPct) / 100})` }" /></div>

        <p v-if="rows.some((r) => r.co_owned)" class="mx-4 mt-3 rounded-md bg-warn-tint px-3 py-2 text-sm text-warn-ink sm:mx-6" role="status">{{ t('assemblies.co_owned_hint') }}</p>

        <!-- Phone: one card per unit. -->
        <ul v-if="!wide" class="mt-3 divide-y divide-rule border-t border-rule">
            <li v-for="(r, i) in rows" :key="r.id" class="px-4 py-2" :class="{ 'bg-success-tint': r.present }">
                <label class="flex min-h-11 items-center gap-3">
                    <input v-model="r.present" type="checkbox" :disabled="!editable" class="size-5 shrink-0 rounded" />
                    <span class="min-w-0 flex-1 font-medium text-ink">{{ r.label }}<span v-if="r.co_owned" class="ms-2 text-[0.8125rem] font-normal text-warn-ink" :title="t('assemblies.co_owned_hint')">{{ t('assemblies.co_owned') }}</span><span v-if="r.present && r.via === 'online'" class="ms-2 text-[0.8125rem] font-normal text-muted">{{ t('assemblies.online') }}</span></span>
                    <span class="figure text-sm text-ink-2">{{ Number(r.ideal_parts).toFixed(4) }}</span>
                </label>
                <p v-if="r.owners.length && !(r.present && editable)" class="ps-8 text-sm text-ink-2">{{ r.owners.map((o) => o.name).join(', ') }}</p>
                <div v-if="r.present && editable" class="mt-1 grid gap-2 pb-2 ps-8">
                    <select v-if="r.owners.length" v-model="r.attendee_person_id" :aria-label="t('assemblies.owners')" :class="field"><option value="">{{ t('assemblies.choose') }}</option><option v-for="o in r.owners" :key="o.id" :value="o.id">{{ o.name }}</option></select>
                    <ProxyFields :row="r" :index="i" :options="proxyOptions" />
                    <label class="flex min-h-11 items-center gap-3 text-sm text-ink"><input :checked="r.via === 'online'" type="checkbox" class="size-5 rounded" @change="r.via = $event.target.checked ? 'online' : 'in_person'" />{{ t('assemblies.attendance_online') }}</label>
                </div>
                <p v-else-if="r.present && r.proxy_name" class="ps-8 text-sm text-ink-2">{{ t('assemblies.proxy') }}: {{ r.proxy_name }}</p>
            </li>
        </ul>

        <!-- From md: the table. -->
        <div v-else class="mt-3 overflow-x-auto border-t border-rule">
            <table class="min-w-full divide-y divide-rule text-sm">
                <thead class="bg-paper-3 text-left text-ink-2"><tr>
                    <th scope="col" class="px-4 py-2.5 font-medium sm:ps-6">{{ t('assemblies.attendee') }}</th><th scope="col" class="px-4 py-2.5 font-medium">{{ t('assemblies.unit') }}</th><th scope="col" class="px-4 py-2.5 text-right font-medium">{{ t('assemblies.ideal_parts') }}</th>
                    <th scope="col" class="px-4 py-2.5 font-medium">{{ t('assemblies.owners') }}</th><th scope="col" class="px-4 py-2.5 font-medium">{{ t('assemblies.proxy') }}</th><th scope="col" class="px-4 py-2.5 font-medium sm:pe-6">{{ t('assemblies.attendance_online') }}</th>
                </tr></thead>
                <tbody class="divide-y divide-rule">
                    <tr v-for="(r, i) in rows" :key="r.id" :class="{ 'bg-success-tint': r.present }">
                        <td class="px-4 py-1.5 sm:ps-6"><input v-model="r.present" type="checkbox" :disabled="!editable" :aria-label="r.label" class="size-5 rounded" /></td>
                        <td class="px-4 py-1.5 font-medium text-ink">{{ r.label }}<span v-if="r.co_owned" class="ms-2 text-[0.8125rem] font-normal text-warn-ink" :title="t('assemblies.co_owned_hint')">{{ t('assemblies.co_owned') }}</span><span v-if="r.present && r.via === 'online'" class="ms-2 text-[0.8125rem] font-normal text-muted">{{ t('assemblies.online') }}</span></td>
                        <td class="figure whitespace-nowrap px-4 py-1.5 text-right text-ink-2">{{ Number(r.ideal_parts).toFixed(4) }}</td>
                        <td class="px-4 py-1.5">
                            <select v-if="r.present && editable && r.owners.length" v-model="r.attendee_person_id" :aria-label="t('assemblies.owners')" :class="small"><option value="">{{ t('assemblies.choose') }}</option><option v-for="o in r.owners" :key="o.id" :value="o.id">{{ o.name }}</option></select>
                            <span v-else class="text-ink-2">{{ r.owners.map((o) => o.name).join(', ') }}</span>
                        </td>
                        <td class="px-4 py-1.5">
                            <ProxyFields v-if="r.present && editable" :row="r" :index="i" :options="proxyOptions" compact />
                            <span v-else class="text-ink-2">{{ r.proxy_name }}</span>
                        </td>
                        <td class="px-4 py-1.5 sm:pe-6"><input v-if="r.present" :checked="r.via === 'online'" type="checkbox" :disabled="!editable" :aria-label="t('assemblies.attendance_online')" class="size-5 rounded" @change="r.via = $event.target.checked ? 'online' : 'in_person'" /></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="editable" class="flex flex-col gap-3 border-t border-rule px-4 py-3 sm:flex-row sm:items-center sm:px-6">
            <PrimaryButton type="button" :disabled="processing" @click="save">{{ t('assemblies.attendance_save') }}</PrimaryButton>
            <InputError :message="errors().attendance || errors().assembly || errors()['entries.0.unit_id']" />
        </div>
    </Panel>
</template>
