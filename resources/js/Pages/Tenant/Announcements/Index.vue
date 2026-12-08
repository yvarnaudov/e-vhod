<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Pager from '@/Components/Pager.vue';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { fdate } from '@/money';
import { t } from '@/i18n';

const props = defineProps({ announcements: Object, filters: Object, buildings: Array, can: Object });

const building = ref(props.filters.building ?? '');
const apply = () => router.get(route('tenant.announcements.index'), building.value ? { building: building.value } : {}, { preserveState: true });
const tone = { published: 'success', scheduled: 'neutral', expired: 'muted' };
</script>

<template>
    <Head :title="t('announcements.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ t('announcements.title') }}
                <template v-if="can.manage" #actions><PrimaryLink :href="route('tenant.announcements.create')">{{ t('announcements.add') }}</PrimaryLink></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
            <SelectInput v-if="buildings.length > 1" v-model="building" :aria-label="t('announcements.building')" class="sm:!w-auto" @change="apply"><option value="">{{ t('announcements.building') }}: {{ t('announcements.all') }}</option><option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option></SelectInput>

            <p v-if="!announcements.data.length" class="rounded-lg bg-paper-2 p-6 text-center text-sm text-ink-2 shadow-panel">{{ t('common.empty') }}</p>
            <ul class="space-y-3">
                <li v-for="a in announcements.data" :key="a.id">
                    <Link :href="route('tenant.announcements.show', { announcement: a.id })" class="block rounded-lg bg-paper-2 p-4 shadow-panel transition-colors duration-(--dur-micro) hover:bg-paper active:bg-paper-3 sm:p-5" :class="{ 'border-s-4 border-accent': a.pinned }">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <h2 class="ann-title font-semibold text-ink">{{ a.title }}</h2>
                            <span class="flex flex-wrap gap-1"><StatusChip v-if="a.pinned" tone="accent">{{ t('portal.pinned') }}</StatusChip><StatusChip :tone="tone[a.state] ?? 'neutral'">{{ a.state_label }}</StatusChip></span>
                        </div>
                        <p class="mt-1 text-sm text-ink-2">{{ a.excerpt }}</p>
                        <p class="mt-2 flex flex-wrap gap-x-3 gap-y-0.5 text-[0.8125rem] text-muted">
                            <span>{{ a.building ?? t('announcements.all_buildings') }}</span><span v-if="a.entrance">{{ t('announcements.entrance') }} {{ a.entrance }}</span>
                            <span class="figure">{{ fdate(a.publish_at) ?? fdate(a.created_at) }}</span><span v-if="a.emailed_at">{{ t('announcements.emailed_at', { at: fdate(a.emailed_at) }) }}</span>
                        </p>
                    </Link>
                </li>
            </ul>

            <Pager :paginator="announcements" />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.ann-title { min-width: 0; overflow-wrap: break-word; }
</style>
